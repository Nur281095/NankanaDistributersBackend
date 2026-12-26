<?php

use App\Enums\PaymentMethod;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    $this->seed([SettingsSeeder::class, DemoCatalogSeeder::class]);
});

function requireShopVerification(): void
{
    Setting::query()->where('key', 'shop_verification_required')->update(['value' => '1']);
}

function shopOrderPayload(array $overrides = []): array
{
    return array_merge([
        'payment_method' => PaymentMethod::Cod->value,
        'name' => 'Ali Khan',
        'phone' => '03009998877',
        'address' => 'Shop 3, Main Bazaar',
        'city' => 'Lahore',
    ], $overrides);
}

function shopOrderProductId(): int
{
    return Product::query()->where('sku_code', 'NIDO-400G')->firstOrFail()->id;
}

/** Logged-in user with one item in the cart. */
function shopOrderHeaders(string $status): array
{
    $user = User::factory()->create();
    $user->forceFill(['shop_verification_status' => $status])->save();
    $headers = authApiHeaders($user);

    test()->postJson('/api/v1/cart/items', ['product_id' => shopOrderProductId(), 'quantity' => 1], $headers)
        ->assertCreated();

    return $headers;
}

it('blocks guests when guest orders are blocked, whatever the shop switch says', function (string $required): void {
    Setting::query()->where('key', 'block_guest_orders')->update(['value' => '1']);
    Setting::query()->where('key', 'shop_verification_required')->update(['value' => $required]);

    $this->postJson('/api/v1/checkout/place-order', shopOrderPayload([
        'items' => [['product_id' => shopOrderProductId(), 'quantity' => 1]],
    ]))->assertForbidden()->assertJsonPath('code', 'login_required');

    expect(Order::query()->count())->toBe(0);
})->with(['0', '1']);

it('lets guests order when guest orders are not blocked, whatever the shop switch says', function (string $required): void {
    Setting::query()->where('key', 'shop_verification_required')->update(['value' => $required]);
    // Guests see customer prices while the shop switch is on.
    Setting::query()->where('key', 'customer_markup_percent')->update(['value' => '10']);

    $this->postJson('/api/v1/checkout/place-order', shopOrderPayload([
        'items' => [['product_id' => shopOrderProductId(), 'quantity' => 1]],
    ]))->assertCreated()->assertJsonPath('data.is_guest', true);
})->with(['0', '1']);

it('blocks users without a verified shop', function (string $status): void {
    requireShopVerification();
    // Unverified shops see customer prices; without one the product cannot be added to the cart.
    Product::query()->whereKey(shopOrderProductId())->update(['customer_price' => 10000]);

    $this->postJson('/api/v1/checkout/place-order', shopOrderPayload(), shopOrderHeaders($status))
        ->assertForbidden()
        ->assertJsonPath('code', 'shop_verification_required');

    expect(Order::query()->count())->toBe(0);
})->with(['unverified', 'pending', 'rejected', 'revoked']);

it('allows a verified shop to order', function (): void {
    requireShopVerification();

    $this->postJson('/api/v1/checkout/place-order', shopOrderPayload(), shopOrderHeaders('verified'))
        ->assertCreated();

    expect(Order::query()->count())->toBe(1);
});
