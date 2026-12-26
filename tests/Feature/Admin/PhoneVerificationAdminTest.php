<?php

use App\Enums\AdminRole;
use App\Enums\AdminStatus;
use App\Filament\Resources\SettingResource\Pages\EditSetting;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\Admin;
use App\Models\PhoneVerification;
use App\Models\Setting;
use App\Models\User;
use App\Services\SettingsService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(Admin::query()->create([
        'name' => 'Admin',
        'email' => 'admin@example.com',
        'password' => 'password',
        'role' => AdminRole::Admin,
        'status' => AdminStatus::Active,
    ]), 'admin');
});

function phoneVerifiedUser(string $method = 'whatsapp'): User
{
    $user = User::factory()->create();
    $user->forceFill(['phone_verified_at' => now(), 'phone_verified_method' => $method])->save();

    return $user;
}

it('marks a phone verified by admin', function (): void {
    $user = User::factory()->create();

    Livewire::test(ListUsers::class)
        ->assertTableActionHidden('removePhoneVerification', $user)
        ->callTableAction('markPhoneVerified', $user)
        ->assertHasNoTableActionErrors();

    expect($user->refresh()->phone_verified_at)->not->toBeNull()
        ->and($user->phone_verified_method)->toBe('admin');
});

it('removes phone verification', function (): void {
    $user = phoneVerifiedUser();

    Livewire::test(ListUsers::class)
        ->assertTableActionHidden('markPhoneVerified', $user)
        ->callTableAction('removePhoneVerification', $user)
        ->assertHasNoTableActionErrors();

    expect($user->refresh()->phone_verified_at)->toBeNull()
        ->and($user->phone_verified_method)->toBeNull();
});

it('filters customers by phone verification', function (): void {
    $verified = phoneVerifiedUser('existing');
    $unverified = User::factory()->create();

    Livewire::test(ListUsers::class)
        ->filterTable('phone_verification', true)
        ->assertCanSeeTableRecords([$verified])
        ->assertCanNotSeeTableRecords([$unverified])
        ->filterTable('phone_verification', false)
        ->assertCanSeeTableRecords([$unverified])
        ->assertCanNotSeeTableRecords([$verified]);
});

it('shows the last attempt without code hashes', function (): void {
    $user = User::factory()->create();
    PhoneVerification::query()->create([
        'user_id' => $user->id,
        'phone' => $user->phone,
        'code_hash' => str_repeat('a', 64),
        'expires_at' => now()->addMinutes(10),
        'sender_phone' => '03009998877',
        'failure_reason' => 'sender_mismatch',
    ]);

    foreach (['view', 'edit'] as $page) {
        $this->get(UserResource::getUrl($page, ['record' => $user], panel: 'admin'))
            ->assertOk()
            ->assertSee('03009998877')
            ->assertSee('Sender Mismatch')
            ->assertDontSee(str_repeat('a', 64));
    }
});

it('saves the require phone verification setting', function (): void {
    $setting = Setting::query()->where('key', 'phone_verification_required')->firstOrFail();

    Livewire::test(EditSetting::class, ['record' => $setting->getRouteKey()])
        ->fillForm(['value' => true])
        ->call('save')
        ->assertHasNoFormErrors();

    app(SettingsService::class)->clearCache();

    expect(filter_var($setting->refresh()->value, FILTER_VALIDATE_BOOLEAN))->toBeTrue();
});
