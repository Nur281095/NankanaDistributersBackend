<?php

use App\Enums\AccountType;
use App\Enums\AdminRole;
use App\Enums\AdminStatus;
use App\Enums\OrderStatus;
use App\Enums\PointTransactionType;
use App\Models\Admin;
use App\Models\Order;
use App\Models\PointTransaction;
use App\Models\Setting;
use App\Models\User;
use App\Services\LoyaltyService;
use App\Services\OrderService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Queue::fake();
    loyaltySetting('points_enabled', '1');
});

function loyaltySetting(string $key, string $value): void
{
    Setting::query()->where('key', $key)->firstOrFail()->update(['value' => $value]);
}

function loyaltyShop(string $accountType = 'shop', string $status = 'verified'): User
{
    $user = User::factory()->create();
    $user->forceFill(['account_type' => $accountType, 'shop_verification_status' => $status])->save();

    return $user;
}

function loyaltyOrder(User $user, string $subtotal, string $discount = '0'): Order
{
    return Order::query()->create([
        'order_number' => 'ORD-'.Str::random(8),
        'user_id' => $user->id,
        'customer_name' => 'Ali',
        'customer_phone' => '03009998877',
        'delivery_address' => 'Main Bazaar',
        'account_type' => $user->account_type ?? AccountType::Shop,
        'subtotal' => $subtotal,
        'delivery_charges' => '500',
        'discount_amount' => $discount,
        'tax_amount' => '300',
        'grand_total' => '5000',
        'payment_method' => 'cod',
        'payment_status' => 'cod_pending',
        'order_status' => OrderStatus::Received,
    ]);
}

function loyaltyMove(Order $order, OrderStatus $status): Order
{
    $admin = Admin::query()->first() ?? Admin::query()->create([
        'name' => 'Admin',
        'email' => 'loyalty@example.test',
        'password' => Str::random(20),
        'role' => AdminRole::Admin,
        'status' => AdminStatus::Active,
    ]);

    return app(OrderService::class)->advanceOrderStatus($order->fresh(), $status, $admin);
}

function loyaltyBalance(User $user): int
{
    return app(LoyaltyService::class)->balance($user);
}

it('rounds down and leaves out delivery, tax and the discount', function (): void {
    $user = loyaltyShop();
    loyaltyMove(loyaltyOrder($user, '999.99', '100'), OrderStatus::Delivered);

    expect(loyaltyBalance($user))->toBe(8);
});

it('gives nothing to customers or unverified shops', function (string $accountType, string $status): void {
    $user = loyaltyShop($accountType, $status);
    loyaltyMove(loyaltyOrder($user, '2000'), OrderStatus::Delivered);

    expect(PointTransaction::query()->count())->toBe(0);
})->with([['customer', 'verified'], ['shop', 'unverified'], ['shop', 'pending'], ['shop', 'revoked']]);

it('never doubles when an order is delivered again', function (): void {
    $user = loyaltyShop();
    $order = loyaltyOrder($user, '2000');

    loyaltyMove($order, OrderStatus::Delivered);
    app(LoyaltyService::class)->syncOrderEarnings($order->fresh());
    expect(loyaltyBalance($user))->toBe(70);

    loyaltyMove($order, OrderStatus::OnWay);
    expect(loyaltyBalance($user))->toBe(0);

    loyaltyMove($order, OrderStatus::Delivered);
    expect(loyaltyBalance($user))->toBe(70);
});

it('gives the first order bonus once per shop', function (): void {
    $user = loyaltyShop();
    loyaltyMove(loyaltyOrder($user, '900'), OrderStatus::Delivered);
    expect(loyaltyBalance($user))->toBe(9);

    $first = loyaltyOrder($user, '1000');
    loyaltyMove($first, OrderStatus::Delivered);
    loyaltyMove(loyaltyOrder($user, '1500'), OrderStatus::Delivered);

    expect(loyaltyBalance($user))->toBe(9 + 60 + 15)
        ->and(PointTransaction::query()->where('type', PointTransactionType::Bonus)->count())->toBe(1);

    // Once reversed, the bonus goes to the next qualifying delivery, and only that one.
    loyaltyMove($first, OrderStatus::OnWay);
    loyaltyMove(loyaltyOrder($user, '1000'), OrderStatus::Delivered);
    loyaltyMove($first, OrderStatus::Delivered);

    expect(loyaltyBalance($user))->toBe(9 + 15 + 60 + 10);
});

it('reverses points when delivered orders are deleted and keeps the history', function (): void {
    $user = loyaltyShop();
    $single = loyaltyOrder($user, '2000');
    $bulk = loyaltyOrder($user, '500');
    loyaltyMove($single, OrderStatus::Delivered);
    loyaltyMove($bulk, OrderStatus::Delivered);

    $single->fresh()->delete();
    expect(loyaltyBalance($user))->toBe(5);

    Order::query()->get()->each->delete();

    expect(loyaltyBalance($user))->toBe(0)
        ->and(PointTransaction::query()->where('order_id', $single->id)->count())->toBe(3);
});

it('reverses for a shop that is no longer verified, allowing a negative balance', function (): void {
    $user = loyaltyShop();
    $order = loyaltyOrder($user, '2000');
    loyaltyMove($order, OrderStatus::Delivered);
    PointTransaction::query()->create(['user_id' => $user->id, 'points' => -70, 'type' => PointTransactionType::Redeem]);
    $user->forceFill(['shop_verification_status' => 'revoked'])->save();
    loyaltySetting('points_enabled', '0');

    loyaltyMove($order, OrderStatus::OnWay);

    expect(loyaltyBalance($user))->toBe(-70);
});

it('earns nothing while the program is off', function (): void {
    loyaltySetting('points_enabled', '0');
    $user = loyaltyShop();
    loyaltyMove(loyaltyOrder($user, '2000'), OrderStatus::Delivered);

    expect(PointTransaction::query()->count())->toBe(0);
});
