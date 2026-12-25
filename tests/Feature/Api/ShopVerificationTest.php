<?php

use App\Enums\AdminRole;
use App\Enums\AdminStatus;
use App\Exceptions\BusinessException;
use App\Models\Admin;
use App\Models\ShopVerification;
use App\Models\User;
use App\Services\Auth\AccountDeletionService;
use App\Services\ShopVerificationService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');
    Queue::fake();
});

function shopPayload(array $overrides = []): array
{
    return array_merge([
        'shop_name' => 'Ali Store',
        'photo' => UploadedFile::fake()->image('shop.jpg'),
        'latitude' => 31.45,
        'longitude' => 73.7,
        'gps_accuracy_m' => 20,
        'captured_at' => now()->subMinute()->toIso8601String(),
    ], $overrides);
}

function shopAdmin(AdminRole $role = AdminRole::Manager): Admin
{
    return Admin::query()->create(['name' => $role->value, 'email' => $role->value.'@example.com', 'password' => 'password', 'role' => $role, 'status' => AdminStatus::Active]);
}

it('requires authentication', function (): void {
    $this->getJson('/api/v1/shop-verification')->assertUnauthorized();
    $this->postJson('/api/v1/shop-verification')->assertUnauthorized();
});

it('submits a shop, stores the photo privately and notifies admins', function (): void {
    $admin = shopAdmin();
    $staff = shopAdmin(AdminRole::SalesStaff);
    $user = User::factory()->create();
    $headers = authApiHeaders($user);

    $this->getJson('/api/v1/shop-verification', $headers)->assertOk()->assertJsonPath('data.status', 'unverified')->assertJsonPath('data.submitted_at', null);
    $this->post('/api/v1/shop-verification', shopPayload(), $headers)->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.shop_name', 'Ali Store');

    Storage::disk('local')->assertExists(ShopVerification::query()->sole()->photo_path);
    $this->assertDatabaseHas('app_notifications', ['admin_id' => $admin->id, 'reference_type' => 'shop_verification']);
    $this->assertDatabaseMissing('app_notifications', ['admin_id' => $staff->id]);
    $this->getJson('/api/v1/auth/profile', $headers)->assertOk()->assertJsonPath('data.shop_verification_status', 'pending');
});

it('validates the submission', function (): void {
    $headers = authApiHeaders(User::factory()->create());

    $this->post('/api/v1/shop-verification', shopPayload([
        'photo' => UploadedFile::fake()->image('shop.jpg')->size(5121),
        'gps_accuracy_m' => 101,
        'captured_at' => now()->addHour()->toIso8601String(),
    ]), $headers)->assertUnprocessable()->assertJsonValidationErrors(['photo', 'gps_accuracy_m', 'captured_at']);

    expect(ShopVerification::query()->count())->toBe(0);
});

it('rejects a second submission while pending or verified without keeping the photo', function (): void {
    $user = User::factory()->create();
    $headers = authApiHeaders($user);
    $this->post('/api/v1/shop-verification', shopPayload(), $headers)->assertCreated();
    $this->post('/api/v1/shop-verification', shopPayload(), $headers)->assertUnprocessable();

    app(ShopVerificationService::class)->decide(shopAdmin(), ShopVerification::query()->sole()->id, 'approve');
    $this->post('/api/v1/shop-verification', shopPayload(), $headers)->assertUnprocessable();

    expect(ShopVerification::query()->count())->toBe(1)
        ->and(Storage::disk('local')->allFiles())->toHaveCount(1);
});

it('approves, revokes and allows resubmission', function (): void {
    $user = User::factory()->create();
    $headers = authApiHeaders($user);
    $this->post('/api/v1/shop-verification', shopPayload(), $headers)->assertCreated();
    $service = app(ShopVerificationService::class);
    $admin = shopAdmin(AdminRole::Admin);
    $id = ShopVerification::query()->sole()->id;

    $service->decide($admin, $id, 'approve');
    expect($user->refresh()->shop_verification_status->value)->toBe('verified')
        ->and($user->shop_verified_at)->not->toBeNull();
    $this->assertDatabaseHas('app_notifications', ['user_id' => $user->id, 'reference_id' => $id]);

    expect(fn () => $service->decide($admin, $id, 'revoke'))->toThrow(BusinessException::class);
    $service->decide($admin, $id, 'revoke', 'Shop moved');
    expect($user->refresh()->shop_verified_at)->toBeNull();
    // The test client reuses the resolved user; real requests load it fresh.
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/v1/shop-verification', $headers)->assertOk()->assertJsonPath('data.status', 'revoked')->assertJsonPath('data.reason', 'Shop moved');

    $this->post('/api/v1/shop-verification', shopPayload(), $headers)->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.reason', null);
    expect(ShopVerification::query()->count())->toBe(2);
});

it('needs a reason and an allowed role to reject', function (): void {
    $user = User::factory()->create();
    $this->post('/api/v1/shop-verification', shopPayload(), authApiHeaders($user))->assertCreated();
    $service = app(ShopVerificationService::class);
    $admin = shopAdmin();
    $id = ShopVerification::query()->sole()->id;

    expect(fn () => $service->decide(shopAdmin(AdminRole::DeliveryStaff), $id, 'approve'))->toThrow(BusinessException::class);
    expect(fn () => $service->decide($admin, $id, 'reject', '  '))->toThrow(BusinessException::class);
    $service->decide($admin, $id, 'reject', 'Photo is blurry');
    expect($user->refresh()->shop_verification_status->value)->toBe('rejected');
    expect(fn () => $service->decide($admin, $id, 'approve'))->toThrow(BusinessException::class);
});

it('deletes submissions and photos with the account', function (): void {
    $user = User::factory()->create();
    $this->post('/api/v1/shop-verification', shopPayload(), authApiHeaders($user))->assertCreated();

    app(AccountDeletionService::class)->delete($user);

    expect(ShopVerification::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});
