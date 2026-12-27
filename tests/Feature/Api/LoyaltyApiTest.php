<?php

use App\Enums\OrderStatus;
use App\Enums\PointTransactionType;
use App\Models\AppNotification;
use App\Models\Order;
use App\Models\PointTransaction;
use App\Models\Reward;
use App\Models\Setting;
use App\Models\User;
use App\Services\LoyaltyService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Queue::fake();
    Setting::query()->where('key', 'points_enabled')->firstOrFail()->update(['value' => '1']);
});

function apiShop(string $accountType = 'shop', string $status = 'verified'): User
{
    $user = User::factory()->create();
    $user->forceFill(['account_type' => $accountType, 'shop_verification_status' => $status])->save();

    return $user;
}

function apiPoints(User $user, int $points, ?int $orderId = null): void
{
    PointTransaction::query()->create([
        'user_id' => $user->id,
        'order_id' => $orderId,
        'points' => $points,
        'type' => PointTransactionType::Earn,
    ]);
}

function apiOrder(User $user): Order
{
    return Order::query()->create([
        'order_number' => 'ORD-'.Str::random(8),
        'user_id' => $user->id,
        'customer_name' => 'Ali',
        'customer_phone' => '03009998877',
        'delivery_address' => 'Main Bazaar',
        'account_type' => $user->account_type,
        'subtotal' => '2000',
        'delivery_charges' => '0',
        'grand_total' => '2000',
        'payment_method' => 'cod',
        'payment_status' => 'cod_pending',
        'order_status' => OrderStatus::Delivered,
    ]);
}

function apiGet(User $user, string $path): Illuminate\Testing\TestResponse
{
    // The guard would otherwise keep the previous request's user.
    app('auth')->forgetGuards();

    return test()->getJson('/api/v1/'.$path, authApiHeaders($user));
}

it('shows a shop only its own data', function (): void {
    $mine = apiShop();
    $other = apiShop();
    $order = apiOrder($mine);
    $theirs = apiOrder($other);
    apiPoints($mine, 120, $order->id);
    apiPoints($other, 900, $theirs->id);
    Reward::query()->create(['name' => 'Mug', 'points' => 100]);
    Reward::query()->create(['name' => 'Fan', 'points' => 500]);

    apiGet($mine, 'loyalty')->assertOk()->assertJsonPath('data', [
        'enabled' => true,
        'eligible' => true,
        'reason' => null,
        'balance' => 120,
        'min_redeem' => 100,
        'rupees_per_point' => 100,
        'redeem_value' => 1,
        'next_gift' => ['name' => 'Fan', 'points' => 500],
    ]);
    apiGet($mine, 'loyalty/history')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.points', 120)
        ->assertJsonPath('data.0.order_number', $order->order_number);
    apiGet($mine, 'loyalty/rewards')->assertOk()->assertJsonCount(2, 'data');
    apiGet($mine, 'orders')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.points_earned', 120)
        ->assertJsonPath('data.0.points_redeemed', 0)
        ->assertJsonPath('data.0.gift_name', null);
    apiGet($mine, 'orders/'.$theirs->id)->assertForbidden();
});

it('lets an unverified shop see its points but not use them', function (string $status): void {
    $user = apiShop('shop', $status);
    apiPoints($user, 300);
    Reward::query()->create(['name' => 'Mug', 'points' => 500]);

    apiGet($user, 'loyalty')->assertOk()
        ->assertJsonPath('data.enabled', true)
        ->assertJsonPath('data.eligible', false)
        ->assertJsonPath('data.reason', 'shop_not_verified')
        ->assertJsonPath('data.balance', 300)
        ->assertJsonPath('data.next_gift', null);
    apiGet($user, 'loyalty/history')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.points', 300);
    apiGet($user, 'loyalty/rewards')->assertOk()->assertJsonCount(0, 'data');
})->with(['unverified', 'pending', 'revoked']);

it('gives customers nothing', function (): void {
    $user = apiShop('customer');
    apiPoints($user, 300);
    Reward::query()->create(['name' => 'Mug', 'points' => 100]);

    apiGet($user, 'loyalty')->assertOk()
        ->assertJsonPath('data.enabled', false)
        ->assertJsonPath('data.eligible', false)
        ->assertJsonPath('data.balance', 0)
        ->assertJsonPath('data.next_gift', null);
    apiGet($user, 'loyalty/history')->assertOk()->assertJsonCount(0, 'data');
    apiGet($user, 'loyalty/rewards')->assertOk()->assertJsonCount(0, 'data');
});

it('notifies shops of points changes, and no one else', function (): void {
    $shop = apiShop();
    $customer = apiShop('customer');
    $admin = App\Models\Admin::query()->create([
        'name' => 'Admin',
        'email' => 'loyalty-api@example.test',
        'password' => Str::random(20),
        'role' => App\Enums\AdminRole::Admin,
        'status' => App\Enums\AdminStatus::Active,
    ]);

    app(LoyaltyService::class)->adjust($shop, 25, 'Goodwill', $admin);
    app(LoyaltyService::class)->syncOrderEarnings(apiOrder($shop));
    app(LoyaltyService::class)->syncOrderEarnings(apiOrder($customer));

    expect(AppNotification::query()->where('user_id', $shop->id)->pluck('data')->pluck('event')->sort()->values()->all())
        ->toBe(['points_adjusted', 'points_earned'])
        ->and(AppNotification::query()->where('user_id', $customer->id)->count())->toBe(0);
});
