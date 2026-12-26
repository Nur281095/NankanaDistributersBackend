<?php

use App\Enums\AdminRole;
use App\Enums\AdminStatus;
use App\Exceptions\BusinessException;
use App\Models\Admin;
use App\Models\CustomerAddress;
use App\Models\DeliveryZone;
use App\Models\Setting;
use App\Models\User;
use App\Services\CoverageRequestService;
use Database\Seeders\DeliveryZoneSeeder;
use Illuminate\Support\Facades\Auth;

it('seeds drafts without overwriting edited zones', function (): void {
    $this->seed(DeliveryZoneSeeder::class);
    DeliveryZone::query()->where('code', 'buchaki')->update(['name' => 'Custom']);
    $this->seed(DeliveryZoneSeeder::class);
    expect(DeliveryZone::query()->count())->toBe(7);
    expect(DeliveryZone::query()->where('code', 'buchaki')->value('name'))->toBe('Custom');
});

it('checks coverage and binds requests to an address revision', function (): void {
    $this->seed(DeliveryZoneSeeder::class);
    Setting::query()->where('key', 'delivery_coverage_ready')->update(['value' => '1']);
    DeliveryZone::query()->where('code', 'nankana-city')->update([
        'status' => 'active', 'reviewed_at' => now(), 'geometry_version' => 1,
        'geometry' => ['type' => 'MultiPolygon', 'coordinates' => [[[[73, 31], [73.1, 31], [73.1, 31.1], [73, 31.1], [73, 31]]]]],
    ]);
    $this->postJson('/api/v1/delivery-coverage/check', ['latitude' => 31.05, 'longitude' => 73.05, 'gps_accuracy_m' => 10])->assertOk()->assertJsonPath('data.status', 'within_coverage');
    $user = User::factory()->create();
    $address = CustomerAddress::query()->create(['user_id' => $user->id, 'name' => 'Shop', 'phone' => '03001234567', 'address' => 'Main Road', 'is_default' => true]);
    $headers = authApiHeaders($user);
    $this->putJson("/api/v1/addresses/{$address->id}/location", ['latitude' => 31.2, 'longitude' => 73.2, 'gps_accuracy_m' => 10], $headers)->assertOk()->assertJsonPath('data.coverage.status', 'outside_coverage')->assertJsonPath('data.location_revision', 1);
    $this->postJson("/api/v1/addresses/{$address->id}/coverage-requests", ['location_revision' => 1], $headers)->assertCreated()->assertJsonPath('data.status', 'pending');
    $this->postJson("/api/v1/addresses/{$address->id}/coverage-requests", ['location_revision' => 1], $headers)->assertOk();
    $this->patchJson("/api/v1/addresses/{$address->id}", ['address' => 'New Road'], $headers)->assertOk()->assertJsonPath('data.location.coverage.status', 'location_missing');
    $this->postJson("/api/v1/addresses/{$address->id}/coverage-requests", ['location_revision' => 1], $headers)->assertStatus(409);
});

function coverageZone(): void
{
    test()->seed(DeliveryZoneSeeder::class);
    Setting::query()->where('key', 'delivery_coverage_ready')->update(['value' => '1']);
    DeliveryZone::query()->where('code', 'nankana-city')->update([
        'status' => 'active', 'reviewed_at' => now(), 'geometry_version' => 1,
        'geometry' => ['type' => 'MultiPolygon', 'coordinates' => [
            [[[73, 31], [73.1, 31], [73.1, 31.1], [73, 31.1], [73, 31]], [[73.04, 31.04], [73.06, 31.04], [73.06, 31.06], [73.04, 31.06], [73.04, 31.04]]],
            [[[73.2, 31], [73.3, 31], [73.3, 31.1], [73.2, 31.1], [73.2, 31]]],
        ]],
    ]);
}

it('classifies points around coverage boundaries and holes', function (float $latitude, float $longitude, string $status): void {
    coverageZone();
    $this->postJson('/api/v1/delivery-coverage/check', ['latitude' => $latitude, 'longitude' => $longitude, 'gps_accuracy_m' => 10])
        ->assertOk()->assertJsonPath('data.status', $status);
})->with([
    'inside' => [31.02, 73.02, 'within_coverage'],
    'outside' => [31.2, 73.2, 'outside_coverage'],
    'second village' => [31.05, 73.25, 'within_coverage'],
    'inside hole' => [31.05, 73.05, 'outside_coverage'],
    'on exterior edge' => [31.05, 73.0, 'review_required'],
    'just inside' => [31.05, 73.0001, 'review_required'],
    'just outside' => [31.05, 72.9999, 'review_required'],
    'on hole edge' => [31.05, 73.04, 'review_required'],
]);

it('handles gps accuracy and invalid coordinates', function (): void {
    coverageZone();
    foreach ([null, 100.01] as $accuracy) {
        $this->postJson('/api/v1/delivery-coverage/check', ['latitude' => 31.02, 'longitude' => 73.02, 'gps_accuracy_m' => $accuracy])->assertOk()->assertJsonPath('data.status', 'review_required');
    }
    $this->postJson('/api/v1/delivery-coverage/check', ['latitude' => 31.02, 'longitude' => 73.02, 'gps_accuracy_m' => 100])->assertOk()->assertJsonPath('data.status', 'within_coverage');
    $this->postJson('/api/v1/delivery-coverage/check', ['latitude' => 91, 'longitude' => 73, 'gps_accuracy_m' => 0])->assertUnprocessable()->assertJsonValidationErrors(['latitude', 'gps_accuracy_m']);
    $this->postJson('/api/v1/delivery-coverage/check', ['latitude' => 31])->assertUnprocessable()->assertJsonValidationErrors('longitude');
});

it('protects address locations and requests from other customers', function (): void {
    coverageZone();
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $address = CustomerAddress::query()->create(['user_id' => $owner->id, 'name' => 'Shop', 'phone' => '03001234567', 'address' => 'Main Road', 'is_default' => true]);
    $ownerHeaders = authApiHeaders($owner);
    $otherHeaders = authApiHeaders($other);
    $location = ['latitude' => 31.2, 'longitude' => 73.4, 'gps_accuracy_m' => 10];
    $this->putJson("/api/v1/addresses/{$address->id}/location", $location, $ownerHeaders)->assertOk();
    $id = $this->postJson("/api/v1/addresses/{$address->id}/coverage-requests", ['location_revision' => 1], $ownerHeaders)->assertCreated()->json('data.id');
    Auth::forgetGuards();
    $this->getJson("/api/v1/addresses/{$address->id}/location", $otherHeaders)->assertForbidden();
    $this->putJson("/api/v1/addresses/{$address->id}/location", $location, $otherHeaders)->assertForbidden();
    $this->postJson("/api/v1/addresses/{$address->id}/coverage-requests", ['location_revision' => 1], $otherHeaders)->assertForbidden();
    $this->getJson("/api/v1/delivery-coverage/requests/{$id}", $otherHeaders)->assertNotFound();
    $this->getJson('/api/v1/delivery-coverage/requests', $otherHeaders)->assertOk()->assertJsonCount(0, 'data.data');
    Auth::forgetGuards();
    $this->getJson("/api/v1/addresses/{$address->id}/location")->assertUnauthorized();
});

it('approves an exact location revision and revokes the exception with an audit reason', function (): void {
    coverageZone();
    $user = User::factory()->create();
    $address = CustomerAddress::query()->create(['user_id' => $user->id, 'name' => 'Shop', 'phone' => '03001234567', 'address' => 'Main Road', 'is_default' => true]);
    $headers = authApiHeaders($user);
    $this->putJson("/api/v1/addresses/{$address->id}/location", ['latitude' => 31.2, 'longitude' => 73.4, 'gps_accuracy_m' => 10], $headers)->assertOk();
    $id = $this->postJson("/api/v1/addresses/{$address->id}/coverage-requests", ['location_revision' => 1], $headers)->assertCreated()->json('data.id');
    $admin = Admin::query()->create(['name' => 'Manager', 'email' => 'reviewer@example.com', 'password' => 'password', 'role' => AdminRole::Manager, 'status' => AdminStatus::Active]);
    $service = app(CoverageRequestService::class);
    $approved = $service->decide($admin, $id, 'approved', 'Delivery accepted');
    expect($approved->reviewed_by_admin_id)->toBe($admin->id);
    $this->getJson("/api/v1/addresses/{$address->id}/location", $headers)->assertOk()->assertJsonPath('data.coverage.status', 'approved')->assertJsonPath('data.coverage.eligible', true);
    expect(fn () => $service->decide($admin, $id, 'rejected', 'Too late'))->toThrow(BusinessException::class);
    $service->decide($admin, $id, 'superseded', 'Service discontinued');
    $this->getJson("/api/v1/addresses/{$address->id}/location", $headers)->assertOk()->assertJsonPath('data.coverage.status', 'outside_coverage');
    $this->assertDatabaseHas('delivery_coverage_requests', ['id' => $id, 'status' => 'superseded', 'decision_note' => 'Delivery accepted', 'superseded_reason' => 'Service discontinued']);
});

it('rejects unauthorized decisions and stale location revisions', function (): void {
    coverageZone();
    $user = User::factory()->create();
    $address = CustomerAddress::query()->create(['user_id' => $user->id, 'name' => 'Shop', 'phone' => '03001234567', 'address' => 'Main Road', 'is_default' => true]);
    $headers = authApiHeaders($user);
    $this->putJson("/api/v1/addresses/{$address->id}/location", ['latitude' => 31.2, 'longitude' => 73.4, 'gps_accuracy_m' => 10], $headers)->assertOk();
    $id = $this->postJson("/api/v1/addresses/{$address->id}/coverage-requests", ['location_revision' => 1], $headers)->assertCreated()->json('data.id');
    $staff = Admin::query()->create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'password', 'role' => AdminRole::DeliveryStaff, 'status' => AdminStatus::Active]);
    $admin = Admin::query()->create(['name' => 'Admin', 'email' => 'admin2@example.com', 'password' => 'password', 'role' => AdminRole::Admin, 'status' => AdminStatus::Active]);
    $service = app(CoverageRequestService::class);
    expect(fn () => $service->decide($staff, $id, 'approved'))->toThrow(BusinessException::class);
    expect(fn () => $service->decide($admin, $id, 'rejected'))->toThrow(BusinessException::class);
    $this->putJson("/api/v1/addresses/{$address->id}/location", ['latitude' => 31.3, 'longitude' => 73.4, 'gps_accuracy_m' => 10], $headers)->assertOk()->assertJsonPath('data.location_revision', 2);
    expect(fn () => $service->decide($admin, $id, 'approved'))->toThrow(BusinessException::class);
    $this->assertDatabaseHas('delivery_coverage_requests', ['id' => $id, 'status' => 'superseded']);
    $this->postJson("/api/v1/addresses/{$address->id}/coverage-requests", ['location_revision' => 1], $headers)->assertStatus(409);
});

it('keeps an approved request tied to its original location when the pin changes', function (): void {
    coverageZone();
    $user = User::factory()->create();
    $address = CustomerAddress::query()->create(['user_id' => $user->id, 'name' => 'Shop', 'phone' => '03001234567', 'address' => 'Main Road', 'is_default' => true]);
    $headers = authApiHeaders($user);
    $this->putJson("/api/v1/addresses/{$address->id}/location", ['latitude' => 31.2, 'longitude' => 73.4, 'gps_accuracy_m' => 10], $headers)->assertOk();
    $id = $this->postJson("/api/v1/addresses/{$address->id}/coverage-requests", ['location_revision' => 1], $headers)->assertCreated()->json('data.id');
    $admin = Admin::query()->create(['name' => 'Admin', 'email' => 'approval@example.com', 'password' => 'password', 'role' => AdminRole::Admin, 'status' => AdminStatus::Active]);
    app(CoverageRequestService::class)->decide($admin, $id, 'approved');
    $this->putJson("/api/v1/addresses/{$address->id}/location", ['latitude' => 31.3, 'longitude' => 73.4, 'gps_accuracy_m' => 10], $headers)->assertOk()->assertJsonPath('data.location_revision', 2)->assertJsonPath('data.coverage.status', 'outside_coverage');
    $this->assertDatabaseHas('delivery_coverage_requests', ['id' => $id, 'status' => 'approved', 'location_revision' => 1]);
});

it('returns a rejection to the customer and retains its reason', function (): void {
    coverageZone();
    $user = User::factory()->create();
    $address = CustomerAddress::query()->create(['user_id' => $user->id, 'name' => 'Shop', 'phone' => '03001234567', 'address' => 'Main Road', 'is_default' => true]);
    $headers = authApiHeaders($user);
    $this->putJson("/api/v1/addresses/{$address->id}/location", ['latitude' => 31.2, 'longitude' => 73.4, 'gps_accuracy_m' => 10], $headers)->assertOk();
    $id = $this->postJson("/api/v1/addresses/{$address->id}/coverage-requests", ['location_revision' => 1], $headers)->assertCreated()->json('data.id');
    $admin = Admin::query()->create(['name' => 'Admin', 'email' => 'rejection@example.com', 'password' => 'password', 'role' => AdminRole::Admin, 'status' => AdminStatus::Active]);
    app(CoverageRequestService::class)->decide($admin, $id, 'rejected', 'Outside our routes');
    $this->getJson("/api/v1/addresses/{$address->id}/location", $headers)->assertOk()->assertJsonPath('data.coverage.status', 'rejected')->assertJsonPath('data.coverage.eligible', false);
    $this->getJson("/api/v1/delivery-coverage/requests/{$id}", $headers)->assertOk()->assertJsonPath('data.decision_note', 'Outside our routes');
});
