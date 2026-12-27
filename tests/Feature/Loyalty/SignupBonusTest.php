<?php

use App\Enums\OrderStatus;
use App\Enums\PointTransactionType;
use App\Models\PointTransaction;
use App\Models\Setting;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Queue;

// loyaltySetting(), loyaltyOrder(), loyaltyMove() and loyaltyBalance() come from EarningTest.php.

beforeEach(function (): void {
    Queue::fake();
    loyaltySetting('points_enabled', '1');
});

function registerForBonus(string $accountType = 'shop'): User
{
    test()->postJson('/api/v1/auth/register', [
        'name' => 'Ali Khan',
        'phone' => '03001234567',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'account_type' => $accountType,
        'shop_name' => 'Ali Store',
    ])->assertCreated();

    return User::query()->sole();
}

it('gives a new shop the signup bonus', function (): void {
    $user = registerForBonus();
    $row = PointTransaction::query()->sole();

    expect($row->user_id)->toBe($user->id)
        ->and($row->points)->toBe(50)
        ->and($row->type)->toBe(PointTransactionType::Bonus)
        ->and($row->order_id)->toBeNull()
        ->and($row->note)->toBe('Signup bonus');
});

it('gives a customer nothing', function (): void {
    registerForBonus('customer');

    expect(PointTransaction::query()->count())->toBe(0);
});

it('gives nothing while the program is off', function (): void {
    loyaltySetting('points_enabled', '0');
    registerForBonus();

    expect(PointTransaction::query()->count())->toBe(0);
});

it('gives nothing when the bonus is 0', function (): void {
    // The admin form refuses 0, so write past the model validation.
    Setting::query()->where('key', 'points_signup_bonus')->toBase()->update(['value' => '0']);
    app(SettingsService::class)->clearCache();
    registerForBonus();

    expect(PointTransaction::query()->count())->toBe(0);
});

it('still gives the first delivered order bonus', function (): void {
    $user = registerForBonus();
    $user->forceFill(['shop_verification_status' => 'verified'])->save();

    loyaltyMove(loyaltyOrder($user, '1000'), OrderStatus::Delivered);

    // 50 signup + 50 first order + 10 earned
    expect(loyaltyBalance($user))->toBe(110);
});
