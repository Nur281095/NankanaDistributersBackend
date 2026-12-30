<?php

use App\Enums\AdminRole;
use App\Enums\AdminStatus;
use App\Enums\OrderStatus;
use App\Enums\PointTransactionType;
use App\Enums\RedemptionStatus;
use App\Models\Admin;
use App\Models\Order;
use App\Models\PointTransaction;
use App\Models\Product;
use App\Models\Reward;
use App\Models\RewardRedemption;
use App\Models\Setting;
use App\Models\User;
use App\Services\LoyaltyService;
use App\Services\OrderService;
use App\Services\OrderSlipBuilder;
use App\Services\SettingsService;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Queue::fake();
    $this->seed([SettingsSeeder::class, DemoCatalogSeeder::class]);

    foreach ([
        'points_enabled' => '1',
        'min_order_amount' => '500',
        'free_delivery_min_amount' => '700',
        'delivery_charges' => '100',
        'tax_percent' => '10',
    ] as $key => $value) {
        redeemSetting($key, $value);
    }
});

function redeemSetting(string $key, string $value): void
{
    Setting::query()->where('key', $key)->firstOrFail()->update(['value' => $value]);
    app(SettingsService::class)->clearCache();
}

function redeemShop(int $points = 500, string $accountType = 'shop'): User
{
    $user = User::factory()->create(['phone' => '0300'.random_int(1000000, 9999999)]);
    $user->forceFill(['account_type' => $accountType, 'shop_verification_status' => 'verified'])->save();

    if ($points !== 0) {
        PointTransaction::query()->create(['user_id' => $user->id, 'points' => $points, 'type' => PointTransactionType::Adjust]);
    }

    return $user;
}

/** Costs Rs 799, so delivery is free. */
function redeemProduct(): Product
{
    return Product::query()->where('sku_code', 'NIDO-400G')->firstOrFail();
}

function giftProduct(int $stock = 5): Product
{
    $product = Product::query()->where('id', '!=', redeemProduct()->id)->firstOrFail();
    $product->update(['stock_quantity' => $stock]);

    return $product;
}

function redeemReward(?Product $product = null, int $points = 200): Reward
{
    return Reward::query()->create(['name' => 'Tea Set', 'points' => $points, 'product_id' => $product?->id]);
}

/** @param  array<string, mixed>  $redeem */
function redeemCall(User $user, string $path, array $redeem = [])
{
    app('auth')->forgetGuards();

    if (test()->getJson('/api/v1/cart', authApiHeaders($user))->json('data.items') === []) {
        test()->postJson('/api/v1/cart/items', ['product_id' => redeemProduct()->id, 'quantity' => 1], authApiHeaders($user))
            ->assertCreated();
    }

    return test()->postJson("/api/v1/checkout/{$path}", [
        'payment_method' => 'cod',
        'name' => 'Ali',
        'phone' => '03009998877',
        'address' => 'Main Bazaar',
        ...$redeem,
    ], authApiHeaders($user));
}

/** @param  array<string, mixed>  $redeem */
function redeemOrder(User $user, array $redeem): Order
{
    return Order::query()->findOrFail(redeemCall($user, 'place-order', $redeem)->assertCreated()->json('data.id'));
}

function redeemAdmin(): Admin
{
    return Admin::query()->first() ?? Admin::query()->create([
        'name' => 'Admin',
        'email' => 'redeem@example.test',
        'password' => Str::random(20),
        'role' => AdminRole::Admin,
        'status' => AdminStatus::Active,
    ]);
}

function redeemBalance(User $user): int
{
    return app(LoyaltyService::class)->balance($user);
}

it('takes a points discount off the items total before tax', function (): void {
    $user = redeemShop();
    $choice = ['redeem_type' => 'discount', 'redeem_points' => 200];

    redeemCall($user, 'summary', $choice)->assertOk()
        ->assertJsonPath('data.discount_amount', '200.00')
        ->assertJsonPath('data.delivery_charges', '0.00')
        ->assertJsonPath('data.tax_amount', '59.90')
        ->assertJsonPath('data.grand_total', '658.90')
        ->assertJsonPath('data.loyalty.balance', 500)
        ->assertJsonPath('data.loyalty.max_discount_points', 500)
        ->assertJsonPath('data.loyalty.will_earn', 5);
    expect(redeemBalance($user))->toBe(500);

    $order = redeemOrder($user, $choice);

    expect($order->discount_amount)->toBe('200.00')
        ->and($order->points_redeemed)->toBe(200)
        ->and($order->grand_total)->toBe('658.90')
        ->and($order->payments()->first()->amount)->toEqual('658.90')
        ->and(redeemBalance($user))->toBe(300)
        ->and(app(OrderSlipBuilder::class)->build($order)['discount_points'])->toBe(200);
});

it('reserves a gift and its stock', function (): void {
    $user = redeemShop();
    $product = giftProduct();
    $reward = redeemReward($product);

    redeemCall($user, 'summary')->assertOk()
        ->assertJsonPath('data.loyalty.gifts.0.id', $reward->id)
        ->assertJsonPath('data.loyalty.gifts.0.affordable', true);

    $order = redeemOrder($user, ['redeem_type' => 'gift', 'reward_id' => $reward->id]);

    expect($order->discount_amount)->toBe('0.00')
        ->and($order->points_redeemed)->toBe(200)
        ->and(redeemBalance($user))->toBe(300)
        ->and($product->fresh()->stock_quantity)->toBe(4)
        ->and($order->redemptions()->first()->reward_name)->toBe('Tea Set')
        ->and(app(OrderSlipBuilder::class)->build($order)['gift'])->toBe(['name' => 'Tea Set', 'points' => 200]);
});

it('behaves as before without redeem fields', function (): void {
    $user = redeemShop();

    redeemCall($user, 'summary')->assertOk()
        ->assertJsonPath('data.discount_amount', '0.00')
        ->assertJsonPath('data.grand_total', '878.90');
    $order = redeemOrder($user, []);

    expect($order->points_redeemed)->toBe(0)
        ->and(redeemBalance($user))->toBe(500)
        ->and(RewardRedemption::query()->count())->toBe(0);
});

it('refuses what the shop cannot redeem', function (int $balance, array $redeem, string $code): void {
    $user = redeemShop($balance);
    redeemReward(points: 400);
    $redeem['reward_id'] = Reward::query()->value('id');

    redeemCall($user, 'summary', $redeem)->assertUnprocessable()->assertJsonPath('code', $code);
    redeemCall($user, 'place-order', $redeem)->assertUnprocessable()->assertJsonPath('code', $code);

    expect(Order::query()->count())->toBe(0)->and(redeemBalance($user))->toBe($balance);
})->with([
    'below minimum' => [99, ['redeem_type' => 'discount', 'redeem_points' => 50], 'points_below_minimum'],
    'more than balance' => [150, ['redeem_type' => 'discount', 'redeem_points' => 151], 'points_insufficient'],
    'more than subtotal' => [2000, ['redeem_type' => 'discount', 'redeem_points' => 800], 'points_over_limit'],
    'gift too dear' => [300, ['redeem_type' => 'gift'], 'points_insufficient'],
]);

it('refuses customers, a program that is off and a gift out of stock', function (): void {
    // Customers only see products that have a customer price.
    redeemProduct()->update(['customer_price' => 900]);
    $customer = redeemShop(500, 'customer');
    redeemCall($customer, 'summary')->assertOk()
        ->assertJsonPath('data.loyalty.eligible', false)
        ->assertJsonPath('data.loyalty.balance', 0);
    redeemCall($customer, 'place-order', ['redeem_type' => 'discount', 'redeem_points' => 100])
        ->assertForbidden()->assertJsonPath('code', 'points_not_eligible');

    $user = redeemShop();
    $reward = redeemReward(giftProduct(0));
    redeemCall($user, 'place-order', ['redeem_type' => 'gift', 'reward_id' => $reward->id])
        ->assertUnprocessable()->assertJsonPath('code', 'gift_out_of_stock');

    redeemSetting('points_enabled', '0');
    redeemCall($user, 'summary')->assertOk()->assertJsonPath('data.loyalty.enabled', false);
    redeemCall($user, 'place-order', ['redeem_type' => 'discount', 'redeem_points' => 100])
        ->assertUnprocessable()->assertJsonPath('code', 'points_disabled');

    expect(Order::query()->count())->toBe(0);
});

it('ignores tampered amounts and rejects tampered points', function (): void {
    $user = redeemShop();

    redeemCall($user, 'place-order', ['redeem_type' => 'discount', 'redeem_points' => -100])->assertUnprocessable();
    $order = redeemOrder($user, ['discount_amount' => '700', 'grand_total' => '1', 'redeem_points' => 500]);

    expect($order->discount_amount)->toBe('0.00')
        ->and($order->grand_total)->toBe('878.90')
        ->and(redeemBalance($user))->toBe(500);
});

it('cannot spend the same points on two orders', function (): void {
    $user = redeemShop(200);
    $choice = ['redeem_type' => 'discount', 'redeem_points' => 200];

    redeemOrder($user, $choice);
    redeemCall($user, 'place-order', $choice)->assertUnprocessable();

    expect(Order::query()->count())->toBe(1)->and(redeemBalance($user))->toBe(0);
});

it('returns points and gift stock once on every return path', function (string $path): void {
    $user = redeemShop();
    $product = giftProduct();
    $order = redeemOrder($user, ['redeem_type' => 'gift', 'reward_id' => redeemReward($product)->id]);
    $orders = app(OrderService::class);

    match ($path) {
        'customer cancel' => $orders->cancelOrder($user, $order),
        'admin cancel' => $orders->cancelOrderByAdmin($order, redeemAdmin()),
        'admin status' => $orders->advanceOrderStatus($order, OrderStatus::Cancelled, redeemAdmin()),
        'out of stock' => $orders->markItemOutOfStock($order, $order->items()->first(), redeemAdmin()),
        'delete' => $order->delete(),
    };

    app(LoyaltyService::class)->returnForOrder($order);
    Order::query()->find($order->id)?->delete();

    expect(redeemBalance($user))->toBe(500)
        ->and($product->fresh()->stock_quantity)->toBe(5)
        ->and(PointTransaction::query()->where('type', PointTransactionType::Return)->count())->toBe(1);
})->with(['customer cancel', 'admin cancel', 'admin status', 'out of stock', 'delete']);

it('marks the reward given on delivery and keeps it when the order is deleted', function (): void {
    $user = redeemShop();
    $order = redeemOrder($user, ['redeem_type' => 'gift', 'reward_id' => redeemReward()->id]);
    $orders = app(OrderService::class);
    $status = fn (): RedemptionStatus => RewardRedemption::query()->firstOrFail()->status;

    $orders->advanceOrderStatus($order->fresh(), OrderStatus::Delivered, redeemAdmin());
    expect($status())->toBe(RedemptionStatus::Given);

    $orders->advanceOrderStatus($order->fresh(), OrderStatus::Packed, redeemAdmin());
    expect($status())->toBe(RedemptionStatus::Reserved);

    $orders->advanceOrderStatus($order->fresh(), OrderStatus::Delivered, redeemAdmin());
    $order->fresh()->delete();

    expect($status())->toBe(RedemptionStatus::Given)
        ->and(PointTransaction::query()->where('type', PointTransactionType::Return)->count())->toBe(0);
});

it('caps the discount when items are reduced and returns the difference', function (string $path): void {
    $user = redeemShop(1000);
    $product = redeemProduct();
    $second = giftProduct(10);
    $second->update(['regular_price' => '100', 'sale_price' => null]);
    test()->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1], authApiHeaders($user))->assertCreated();
    test()->postJson('/api/v1/cart/items', ['product_id' => $second->id, 'quantity' => 1], authApiHeaders($user))->assertCreated();
    $order = redeemOrder($user, ['redeem_type' => 'discount', 'redeem_points' => 850]);
    $item = $order->items()->where('product_id', $product->id)->firstOrFail();
    $orders = app(OrderService::class);

    $path === 'edit'
        ? $orders->removeItem($order, $item, redeemAdmin())
        : $orders->markItemOutOfStock($order, $item, redeemAdmin());

    $order->refresh();
    $subtotal = (int) $order->subtotal;

    expect($order->discount_amount)->toBe($order->subtotal)
        ->and($order->points_redeemed)->toBe($subtotal)
        ->and(redeemBalance($user))->toBe(1000 - $subtotal)
        ->and($order->payments()->first()->amount)->toEqual($order->grand_total);
})->with(['edit', 'out of stock']);
