<?php

use App\Enums\AdminRole;
use App\Enums\AdminStatus;
use App\Enums\ShopVerificationStatus;
use App\Filament\Resources\ShopVerificationResource;
use App\Filament\Resources\ShopVerificationResource\Pages\ListShopVerifications;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\Admin;
use App\Models\ShopVerification;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function verificationAdmin(AdminRole $role): Admin
{
    return Admin::query()->create([
        'name' => $role->value,
        'email' => $role->value.'@example.com',
        'password' => 'password',
        'role' => $role,
        'status' => AdminStatus::Active,
    ]);
}

function pendingVerification(): ShopVerification
{
    $user = User::factory()->create();
    $user->forceFill(['shop_verification_status' => ShopVerificationStatus::Pending])->save();

    return $user->shopVerifications()->create([
        'shop_name' => 'Noor & Sons',
        'photo_path' => "shop-verifications/{$user->id}/shop.png",
        'latitude' => 31.4504,
        'longitude' => 73.7065,
        'gps_accuracy_m' => 12,
        'captured_at' => now(),
    ]);
}

beforeEach(function (): void {
    Queue::fake();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('lets admins and managers review submissions', function (AdminRole $role): void {
    $verification = pendingVerification();
    $this->actingAs(verificationAdmin($role), 'admin');

    $this->get(ShopVerificationResource::getUrl(panel: 'admin'))
        ->assertOk()
        ->assertSee('Noor & Sons')
        ->assertSee(route('filament.admin.shop-verifications.photo', $verification))
        ->assertSee('https://www.google.com/maps/search/?api=1&query=31.4504%2C73.7065');
    expect(ShopVerificationResource::getNavigationBadge())->toBe('1');

    Livewire::test(ListShopVerifications::class)
        ->assertTableActionHidden('revoke', $verification)
        ->callTableAction('approve', $verification)
        ->assertHasNoTableActionErrors();

    expect($verification->refresh()->status)->toBe(ShopVerificationStatus::Approved)
        ->and($verification->user->shop_verification_status)->toBe(ShopVerificationStatus::Verified)
        ->and(ShopVerificationResource::getNavigationBadge())->toBeNull();

    Livewire::test(ListShopVerifications::class)
        ->assertTableActionHidden('approve', $verification)
        ->callTableAction('revoke', $verification, ['reason' => 'Shop moved'])
        ->assertHasNoTableActionErrors();

    expect($verification->refresh()->status)->toBe(ShopVerificationStatus::Revoked)
        ->and($verification->reason)->toBe('Shop moved');
})->with([AdminRole::Admin, AdminRole::Manager]);

it('requires a reason to reject', function (): void {
    $verification = pendingVerification();
    $this->actingAs(verificationAdmin(AdminRole::Admin), 'admin');

    Livewire::test(ListShopVerifications::class)
        ->callTableAction('reject', $verification, ['reason' => ''])
        ->assertHasTableActionErrors(['reason' => 'required']);
    expect($verification->refresh()->status)->toBe(ShopVerificationStatus::Pending);

    Livewire::test(ListShopVerifications::class)
        ->callTableAction('reject', $verification, ['reason' => 'Photo unclear'])
        ->assertHasNoTableActionErrors();
    expect($verification->refresh()->status)->toBe(ShopVerificationStatus::Rejected)
        ->and($verification->user->shop_verification_status)->toBe(ShopVerificationStatus::Rejected);
});

it('blocks other roles from the page and photo', function (AdminRole $role): void {
    $disk = Storage::fake('local');
    $verification = pendingVerification();
    $disk->put($verification->photo_path, 'photo');
    $this->actingAs(verificationAdmin($role), 'admin');

    $this->get(ShopVerificationResource::getUrl(panel: 'admin'))->assertForbidden();
    $this->get(route('filament.admin.shop-verifications.photo', $verification))->assertForbidden();
})->with([AdminRole::InventoryStaff, AdminRole::DeliveryStaff, AdminRole::SalesStaff]);

it('serves the shop photo privately', function (): void {
    $disk = Storage::fake('local');
    $verification = pendingVerification();
    $disk->put($verification->photo_path, 'photo');
    $url = route('filament.admin.shop-verifications.photo', $verification);

    $this->actingAs($verification->user, 'web')->get($url)->assertRedirect(route('filament.admin.auth.login'));

    $this->actingAs(verificationAdmin(AdminRole::Manager), 'admin');
    $response = $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    expect($response->streamedContent())->toBe('photo');

    $disk->delete($verification->photo_path);
    $this->get($url)->assertNotFound();
});

it('shows and filters shop verification status on customers', function (): void {
    $pending = pendingVerification()->user;
    $other = User::factory()->create();
    $this->actingAs(verificationAdmin(AdminRole::Admin), 'admin');

    Livewire::test(ListUsers::class)
        ->filterTable('shop_verification_status', 'pending')
        ->assertCanSeeTableRecords([$pending])
        ->assertCanNotSeeTableRecords([$other]);

    $this->get(UserResource::getUrl('view', ['record' => $pending], panel: 'admin'))
        ->assertOk()->assertSee('Shop verification')->assertSee('Pending');
});
