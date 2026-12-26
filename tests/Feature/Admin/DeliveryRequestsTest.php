<?php

use App\Enums\AdminRole;
use App\Enums\AdminStatus;
use App\Enums\ShopVerificationStatus;
use App\Filament\Resources\DeliveryCoverageRequestResource;
use App\Filament\Resources\DeliveryCoverageRequestResource\Pages\ListDeliveryCoverageRequests;
use App\Jobs\SendAppNotificationJob;
use App\Models\Admin;
use App\Models\AppNotification;
use App\Models\CustomerAddress;
use App\Models\DeliveryCoverageRequest;
use App\Models\DeliveryZone;
use App\Models\ShopVerification;
use App\Models\User;
use App\Services\CoverageRequestService;
use App\Services\ShopVerificationService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    // Active square zone: longitude 73 to 73.1, latitude 31 to 31.1.
    DeliveryZone::query()->create([
        'code' => 'square', 'name' => 'Square', 'status' => 'active', 'reviewed_at' => now(), 'geometry_version' => 1,
        'geometry' => ['type' => 'MultiPolygon', 'coordinates' => [[[[73, 31], [73.1, 31], [73.1, 31.1], [73, 31.1], [73, 31]]]]],
    ]);
    $this->admin = Admin::query()->create(['name' => 'Admin', 'email' => 'requests@example.com', 'password' => 'password', 'role' => AdminRole::Admin, 'status' => AdminStatus::Active]);
});

function requestAddress(User $user, ?array $pin = null): CustomerAddress
{
    $address = CustomerAddress::query()->create(['user_id' => $user->id, 'name' => 'Bilal', 'phone' => '03001112223', 'address' => 'Canal Road', 'is_default' => true]);
    if ($pin !== null) {
        $address->forceFill(['latitude' => $pin[0], 'longitude' => $pin[1], 'location_revision' => 1])->save();
    }

    return $address;
}

function outsideRequest(User $user): DeliveryCoverageRequest
{
    $address = requestAddress($user, [31.5, 73.5]);

    return app(CoverageRequestService::class)->submit($user, $address->id, 1, 'Bilal Store', 'Near the mill')[0];
}

function requestVerification(): ShopVerification
{
    $user = User::factory()->create();
    $user->forceFill(['shop_verification_status' => ShopVerificationStatus::Pending])->save();

    return $user->shopVerifications()->create([
        'shop_name' => 'Bilal Store', 'photo_path' => "shop-verifications/{$user->id}/shop.png",
        'latitude' => 31.05, 'longitude' => 73.05, 'gps_accuracy_m' => 12, 'captured_at' => now(),
    ]);
}

it('notifies admins once about a new request', function (): void {
    $user = User::factory()->create();
    $request = outsideRequest($user);
    app(CoverageRequestService::class)->submit($user, $request->customer_address_id, 1, null, null);

    expect(AppNotification::query()->where('admin_id', $this->admin->id)->where('reference_type', 'delivery_coverage_request')->count())->toBe(1);
    Queue::assertPushed(SendAppNotificationJob::class, 1);
});

it('notifies the user of each decision', function (): void {
    $user = User::factory()->create();
    $request = outsideRequest($user);
    $service = app(CoverageRequestService::class);
    $service->decide($this->admin, $request->id, 'approved');
    $service->decide($this->admin, $request->id, 'superseded', 'Route closed');

    expect(AppNotification::query()->where('user_id', $user->id)->orderBy('id')->pluck('message')->all())->toBe([
        'Your delivery area request was approved.',
        'Your delivery area approval was withdrawn: Route closed',
    ]);
});

it('lists request details with a pending badge and rejects only with a reason', function (): void {
    $user = User::factory()->create();
    $request = outsideRequest($user);
    $this->actingAs($this->admin, 'admin');

    expect(DeliveryCoverageRequestResource::getNavigationBadge())->toBe('1');

    Livewire::test(ListDeliveryCoverageRequests::class)
        ->assertCanSeeTableRecords([$request])
        ->assertSee('Bilal Store')->assertSee('03001112223')->assertSee('Canal Road')->assertSee('Near the mill')
        ->assertSee('Distance from boundary (m)')
        ->callTableAction('reject', $request, ['note' => ''])
        ->assertHasTableActionErrors(['note' => 'required']);

    Livewire::test(ListDeliveryCoverageRequests::class)
        ->callTableAction('reject', $request, ['note' => 'Too far'])
        ->assertHasNoTableActionErrors();

    expect($request->fresh()->status)->toBe('rejected')
        ->and(DeliveryCoverageRequestResource::getNavigationBadge())->toBeNull()
        ->and(AppNotification::query()->where('user_id', $user->id)->value('message'))->toBe('Your delivery area request was rejected: Too far');
});

it('returns the area status and admin note to the app', function (): void {
    $user = User::factory()->create();
    $address = requestAddress($user);
    $headers = authApiHeaders($user);
    $location = "/api/v1/addresses/{$address->id}/location";

    $this->putJson($location, ['latitude' => 31.5, 'longitude' => 73.5], $headers)->assertOk()
        ->assertJsonPath('data.area_status', 'outside')->assertJsonPath('data.admin_note', null);
    $id = $this->postJson("/api/v1/addresses/{$address->id}/coverage-requests", ['location_revision' => 1], $headers)->assertCreated()
        ->assertJsonPath('data.area_status', 'pending')->json('data.id');

    app(CoverageRequestService::class)->decide($this->admin, $id, 'rejected', 'Too far');

    $this->getJson('/api/v1/delivery-coverage/requests', $headers)->assertOk()
        ->assertJsonPath('data.data.0.area_status', 'rejected')->assertJsonPath('data.data.0.admin_note', 'Too far');
    $this->getJson($location, $headers)->assertOk()
        ->assertJsonPath('data.area_status', 'rejected')->assertJsonPath('data.admin_note', 'Too far');
});

it('copies the verified location to a default address without one', function (): void {
    $verification = requestVerification();
    $address = requestAddress($verification->user);

    app(ShopVerificationService::class)->decide($this->admin, $verification->id, 'approve');

    expect((float) $address->fresh()->latitude)->toBe(31.05)
        ->and((float) $address->fresh()->longitude)->toBe(73.05)
        ->and($address->fresh()->location_revision)->toBe(1);
});

it('keeps an existing address location on approval', function (): void {
    $verification = requestVerification();
    $address = requestAddress($verification->user, [31.5, 73.5]);

    app(ShopVerificationService::class)->decide($this->admin, $verification->id, 'approve');

    expect((float) $address->fresh()->latitude)->toBe(31.5)->and($address->fresh()->location_revision)->toBe(1);
});

it('backfills verified shops and changes nothing on a dry run', function (): void {
    $verification = requestVerification();
    app(ShopVerificationService::class)->decide($this->admin, $verification->id, 'approve');
    $address = requestAddress($verification->user);

    $this->artisan('delivery:backfill-shop-locations', ['--dry-run' => true])
        ->expectsOutputToContain('Would update 1 address(es).')->assertSuccessful();
    expect($address->fresh()->latitude)->toBeNull();

    $this->artisan('delivery:backfill-shop-locations')
        ->expectsOutputToContain('Updated 1 address(es).')->assertSuccessful();
    expect((float) $address->fresh()->latitude)->toBe(31.05);
});
