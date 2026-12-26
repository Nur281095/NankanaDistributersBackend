<?php

use App\Enums\AccountType;
use App\Enums\AdminRole;
use App\Enums\AdminStatus;
use App\Models\Admin;
use App\Models\ShopVerification;
use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\ShopVerificationService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

function accountPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Ali Khan',
        'phone' => '03001234567',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
    ], $overrides);
}

it('registers both account types', function (string $type, array $extra): void {
    $this->postJson('/api/v1/auth/register', accountPayload(['account_type' => $type, ...$extra]))
        ->assertCreated()
        ->assertJsonPath('data.user.account_type', $type)
        ->assertJsonPath('data.user.must_change_password', false);

    expect(User::query()->sole()->account_type)->toBe(AccountType::from($type));
})->with([
    'shop' => ['shop', ['shop_name' => 'Ali Store']],
    'customer' => ['customer', []],
]);

it('treats a request without account_type as a shop', function (): void {
    $this->postJson('/api/v1/auth/register', accountPayload())
        ->assertCreated()
        ->assertJsonPath('data.user.account_type', 'shop');
});

it('rejects a shop without shop_name', function (array $extra): void {
    $this->postJson('/api/v1/auth/register', accountPayload(['account_type' => 'shop', ...$extra]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['shop_name']);

    expect(User::query()->count())->toBe(0);
})->with([
    'missing' => [[]],
    'empty' => [['shop_name' => '']],
]);

it('logs in with any +92 form', function (string $phone): void {
    User::factory()->create(['phone' => '03001234567']);

    $this->postJson('/api/v1/auth/login', ['phone' => $phone, 'password' => 'password'])
        ->assertOk()
        ->assertJsonPath('data.user.phone', '03001234567');
})->with(['+923001234567', '923001234567', '00923001234567', '+92 300-1234567', '0300 1234567']);

it('flags a temporary password and clears it on password change', function (): void {
    $user = User::factory()->create(['phone' => '03001234567']);
    $user->createToken('old');

    app(AuthService::class)->setTemporaryPassword($user, 'temp12345');

    expect($user->tokens()->count())->toBe(0)
        ->and($user->fresh()->must_change_password)->toBeTrue();

    $login = $this->postJson('/api/v1/auth/login', ['phone' => '03001234567', 'password' => 'temp12345'])
        ->assertOk()
        ->assertJsonPath('data.user.must_change_password', true);

    $this->patchJson('/api/v1/auth/profile', [
        'password' => 'fresh12345',
        'password_confirmation' => 'fresh12345',
    ], ['Authorization' => 'Bearer '.$login->json('data.token')])
        ->assertOk()
        ->assertJsonPath('data.must_change_password', false);
});

it('turns a customer into a shop on approval', function (): void {
    Storage::fake('local');
    Queue::fake();
    $user = User::factory()->create();
    $user->forceFill(['account_type' => AccountType::Customer])->save();
    $admin = Admin::query()->create(['name' => 'Manager', 'email' => 'manager@example.com', 'password' => 'password', 'role' => AdminRole::Manager, 'status' => AdminStatus::Active]);

    $this->post('/api/v1/shop-verification', [
        'shop_name' => 'Ali Store',
        'photo' => UploadedFile::fake()->image('shop.jpg'),
        'latitude' => 31.45,
        'longitude' => 73.7,
        'gps_accuracy_m' => 20,
        'captured_at' => now()->subMinute()->toIso8601String(),
    ], authApiHeaders($user))->assertCreated();

    expect($user->fresh()->account_type)->toBe(AccountType::Customer);

    app(ShopVerificationService::class)->decide($admin, ShopVerification::query()->sole()->id, 'approve');

    expect($user->fresh()->account_type)->toBe(AccountType::Shop);
});
