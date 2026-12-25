<?php

use App\Enums\PaymentMethod;
use App\Models\CustomerAddress;
use App\Models\DeliveryZone;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\DeliveryZoneSeeder;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

// One Pepsi at customer price 300 is ordered throughout.

beforeEach(function (): void {
    Queue::fake();
    $this->seed([SettingsSeeder::class, DemoCatalogSeeder::class]);
    ruleSetting('shop_verification_required', '1');
    ruleSetting('free_delivery_min_amount', '100000');
    ruleProduct()->update(['customer_price' => 300]);
});

function ruleSetting(string $key, string $value): void
{
    Setting::query()->where('key', $key)->firstOrFail()->update(['value' => $value]);
}

function ruleProduct(): Product
{
    return Product::query()->where('sku_code', 'PEPSI-1.5L')->firstOrFail();
}

function ruleZone(): void
{
    test()->seed(DeliveryZoneSeeder::class);
    DeliveryZone::query()->where('code', 'nankana-city')->update([
        'status' => 'active', 'reviewed_at' => now(), 'geometry_version' => 1,
        'geometry' => ['type' => 'MultiPolygon', 'coordinates' => [[[[73, 31], [73.1, 31], [73.1, 31.1], [73, 31.1], [73, 31]]]]],
    ]);
}

/** @return array{0: array<string, string>, 1: CustomerAddress} */
function ruleBuyer(string $accountType = 'customer', string $status = 'unverified', ?array $pin = [31.05, 73.05]): array
{
    $user = User::factory()->create();
    $user->forceFill(['account_type' => $accountType, 'shop_verification_status' => $status])->save();

    $address = CustomerAddress::query()->create(['user_id' => $user->id, 'name' => 'Ali', 'phone' => '03009998877', 'address' => 'Main Bazaar']);
    if ($pin !== null) {
        $address->forceFill(['latitude' => $pin[0], 'longitude' => $pin[1], 'gps_accuracy_m' => 500])->save();
    }

    $headers = authApiHeaders($user);
    test()->postJson('/api/v1/cart/items', ['product_id' => ruleProduct()->id, 'quantity' => 1], $headers)->assertCreated();

    return [$headers, $address];
}

function ruleInput(?CustomerAddress $address): array
{
    $input = ['payment_method' => PaymentMethod::Cod->value];

    return $address
        ? $input + ['address_id' => $address->id]
        : $input + ['name' => 'Ali', 'phone' => '03009998877', 'address' => 'Main Bazaar'];
}

it('asks guests to log in', function (): void {
    $this->postJson('/api/v1/checkout/place-order', ruleInput(null) + [
        'items' => [['product_id' => ruleProduct()->id, 'quantity' => 1]],
    ])->assertForbidden()->assertJsonPath('code', 'login_required');
});

it('lets a customer order whatever the shop application says', function (string $status): void {
    ruleZone();
    [$headers, $address] = ruleBuyer(status: $status);

    $this->postJson('/api/v1/checkout/place-order', ruleInput($address), $headers)->assertCreated();

    $order = Order::query()->firstOrFail();
    expect($order->account_type->value)->toBe('customer')
        ->and((float) $order->delivery_latitude)->toBe(31.05)
        ->and((float) $order->delivery_longitude)->toBe(73.05);
})->with(['unverified', 'pending', 'rejected']);

it('needs a saved location from customers', function (bool $useAddress): void {
    [$headers, $address] = ruleBuyer(pin: null);

    $this->postJson('/api/v1/checkout/place-order', ruleInput($useAddress ? $address : null), $headers)
        ->assertUnprocessable()->assertJsonPath('code', 'location_required');
})->with([true, false]);

it('refuses a location outside the delivery zones', function (string $coverageReady): void {
    ruleZone();
    ruleSetting('delivery_coverage_ready', $coverageReady);
    [$headers, $address] = ruleBuyer(pin: [31.5, 73.5]);

    $this->postJson('/api/v1/checkout/place-order', ruleInput($address), $headers)
        ->assertUnprocessable()->assertJsonPath('code', 'outside_delivery_zone');
})->with(['0', '1']);

it('allows any location without active zones', function (): void {
    [$headers, $address] = ruleBuyer(pin: [31.5, 73.5]);

    $this->postJson('/api/v1/checkout/place-order', ruleInput($address), $headers)->assertCreated();
});

it('charges customers their own delivery fee', function (): void {
    ruleSetting('delivery_charges', '50');
    ruleSetting('customer_delivery_charges', '120');
    [$headers, $address] = ruleBuyer();

    $this->getJson('/api/v1/cart', $headers)->assertOk()->assertJsonPath('data.delivery_charges', '120.00');
    $this->postJson('/api/v1/checkout/summary', ruleInput($address), $headers)->assertOk()
        ->assertJsonPath('data.delivery_charges', '120.00');
    $this->postJson('/api/v1/checkout/place-order', ruleInput($address), $headers)->assertCreated()
        ->assertJsonPath('data.delivery_charges', '120.00');
});

it('applies the customer minimum order', function (): void {
    ruleSetting('customer_min_order_amount', '500');
    [$headers, $address] = ruleBuyer();

    $this->postJson('/api/v1/checkout/summary', ruleInput($address), $headers)->assertUnprocessable();
    $this->postJson('/api/v1/checkout/place-order', ruleInput($address), $headers)->assertUnprocessable();
});

it('ignores the shop minimum for customers', function (): void {
    ruleSetting('min_order_amount', '5000');
    [$headers, $address] = ruleBuyer();

    $this->postJson('/api/v1/checkout/place-order', ruleInput($address), $headers)->assertCreated();
});

it('limits customer cash on delivery', function (string $limit, int $status): void {
    ruleSetting('customer_cod_max_amount', $limit);
    [$headers, $address] = ruleBuyer();

    $response = $this->postJson('/api/v1/checkout/place-order', ruleInput($address), $headers)->assertStatus($status);

    if ($status === 422) {
        $response->assertJsonPath('code', 'cod_limit_exceeded');
    }
})->with([['0', 201], ['100', 422], ['1000', 201]]);

it('keeps customer rules away from verified shops', function (): void {
    ruleZone();
    ruleSetting('customer_min_order_amount', '5000');
    ruleSetting('customer_cod_max_amount', '1');
    [$headers] = ruleBuyer('shop', 'verified', null);

    $this->postJson('/api/v1/checkout/place-order', ruleInput(null), $headers)->assertCreated();

    expect(Order::query()->firstOrFail()->account_type->value)->toBe('shop');
});

it('ignores customer rules when the switch is off', function (): void {
    ruleSetting('shop_verification_required', '0');
    ruleSetting('delivery_charges', '50');
    ruleSetting('customer_min_order_amount', '5000');
    ruleSetting('customer_delivery_charges', '120');
    ruleSetting('customer_cod_max_amount', '1');
    [$headers] = ruleBuyer(pin: null);

    $this->postJson('/api/v1/checkout/place-order', ruleInput(null), $headers)->assertCreated()
        ->assertJsonPath('data.delivery_charges', '50.00');

    expect(Order::query()->firstOrFail()->account_type->value)->toBe('customer');
});
