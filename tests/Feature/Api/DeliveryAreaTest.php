<?php

use App\Enums\AdminRole;
use App\Enums\AdminStatus;
use App\Enums\PaymentMethod;
use App\Models\Admin;
use App\Models\CustomerAddress;
use App\Models\DeliveryZone;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\CoverageRequestService;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    $this->seed([SettingsSeeder::class, DemoCatalogSeeder::class]);
    areaProduct()->update(['customer_price' => 300]);
    areaSwitch(true);
});

function areaSwitch(bool $on): void
{
    Setting::query()->where('key', 'delivery_area_enforced')->firstOrFail()->update(['value' => $on ? '1' : '0']);
}

function areaProduct(): Product
{
    return Product::query()->where('sku_code', 'PEPSI-1.5L')->firstOrFail();
}

/** Active square zone: longitude 73 to 73.1, latitude 31 to 31.1. */
function areaZone(): void
{
    DeliveryZone::query()->create([
        'code' => 'square', 'name' => 'Square', 'status' => 'active', 'reviewed_at' => now(), 'geometry_version' => 1,
        'geometry' => ['type' => 'MultiPolygon', 'coordinates' => [[[[73, 31], [73.1, 31], [73.1, 31.1], [73, 31.1], [73, 31]]]]],
    ]);
}

/** @return array{0: array<string, string>, 1: CustomerAddress} */
function areaBuyer(string $accountType, ?array $pin = [31.05, 73.05]): array
{
    $user = User::factory()->create();
    $user->forceFill(['account_type' => $accountType])->save();

    $address = CustomerAddress::query()->create(['user_id' => $user->id, 'name' => 'Ali', 'phone' => '03009998877', 'address' => 'Main Bazaar']);
    if ($pin !== null) {
        $address->forceFill(['latitude' => $pin[0], 'longitude' => $pin[1], 'gps_accuracy_m' => 500])->save();
    }

    $headers = authApiHeaders($user);
    areaFillCart($headers);

    return [$headers, $address];
}

function areaFillCart(array $headers): void
{
    test()->postJson('/api/v1/cart/items', ['product_id' => areaProduct()->id, 'quantity' => 1], $headers)->assertCreated();
}

function areaInput(CustomerAddress $address): array
{
    return ['payment_method' => PaymentMethod::Cod->value, 'address_id' => $address->id];
}

function areaSummary(array $headers, CustomerAddress $address, string $status, bool $canRequest): void
{
    test()->postJson('/api/v1/checkout/summary', areaInput($address), $headers)->assertOk()
        ->assertJsonPath('data.delivery_coverage', ['enforced' => true, 'status' => $status, 'can_request' => $canRequest, 'note' => null]);
}

dataset('accounts', ['shop', 'customer']);

it('accepts pins inside a zone or within 50 m of it', function (string $account, float $longitude): void {
    areaZone();
    [$headers, $address] = areaBuyer($account, [31.05, $longitude]);

    areaSummary($headers, $address, 'inside', false);
    $this->postJson('/api/v1/checkout/place-order', areaInput($address), $headers)->assertCreated();
})->with('accounts')->with(['inside' => 73.05, 'on the boundary' => 73.0, 'just outside' => 72.9999]);

it('refuses pins outside the zones whether or not coverage is marked ready', function (string $account, float $longitude): void {
    areaZone();
    [$headers, $address] = areaBuyer($account, [31.05, $longitude]);

    areaSummary($headers, $address, 'outside', true);
    $this->postJson('/api/v1/checkout/place-order', areaInput($address), $headers)
        ->assertUnprocessable()->assertJsonPath('code', 'outside_delivery_zone');
    expect(Order::query()->count())->toBe(0);
})->with('accounts')->with(['beyond tolerance' => 72.999, 'far away' => 73.5]);

it('needs a saved location', function (string $account): void {
    areaZone();
    [$headers, $address] = areaBuyer($account, null);

    areaSummary($headers, $address, 'location_missing', false);
    $this->postJson('/api/v1/checkout/place-order', areaInput($address), $headers)
        ->assertUnprocessable()->assertJsonPath('code', 'location_required');
    $this->postJson('/api/v1/checkout/place-order', [
        'payment_method' => PaymentMethod::Cod->value, 'name' => 'Ali', 'phone' => '03009998877', 'address' => 'Main Bazaar',
    ], $headers)->assertUnprocessable()->assertJsonPath('code', 'location_required');
})->with('accounts');

it('refuses every pin without an active zone but allows a review request', function (string $account): void {
    [$headers, $address] = areaBuyer($account);

    areaSummary($headers, $address, 'outside', true);
    $this->postJson('/api/v1/checkout/place-order', areaInput($address), $headers)
        ->assertUnprocessable()->assertJsonPath('code', 'outside_delivery_zone');
    $this->postJson("/api/v1/addresses/{$address->id}/coverage-requests", ['location_revision' => 0], $headers)->assertCreated();
})->with('accounts');

it('honours an approval only until the pin moves', function (string $account): void {
    areaZone();
    [$headers, $address] = areaBuyer($account, [31.5, 73.5]);

    $id = $this->postJson("/api/v1/addresses/{$address->id}/coverage-requests", ['location_revision' => 0], $headers)->assertCreated()->json('data.id');
    areaSummary($headers, $address, 'pending', false);
    $this->postJson('/api/v1/checkout/place-order', areaInput($address), $headers)
        ->assertUnprocessable()->assertJsonPath('code', 'outside_delivery_zone');

    $admin = Admin::query()->create(['name' => 'Admin', 'email' => 'area@example.com', 'password' => 'password', 'role' => AdminRole::Admin, 'status' => AdminStatus::Active]);
    app(CoverageRequestService::class)->decide($admin, $id, 'approved');
    areaSummary($headers, $address, 'approved', false);
    $this->postJson('/api/v1/checkout/place-order', areaInput($address), $headers)->assertCreated();

    areaFillCart($headers);
    $this->putJson("/api/v1/addresses/{$address->id}/location", ['latitude' => 31.6, 'longitude' => 73.5, 'gps_accuracy_m' => 10], $headers)->assertOk();
    areaSummary($headers, $address, 'outside', true);
    $this->postJson('/api/v1/checkout/place-order', areaInput($address), $headers)
        ->assertUnprocessable()->assertJsonPath('code', 'outside_delivery_zone');
})->with('accounts');

it('refuses guest orders even when guest orders are not blocked', function (): void {
    areaZone();
    $input = [
        'payment_method' => PaymentMethod::Cod->value, 'name' => 'Ali', 'phone' => '03009998877', 'address' => 'Main Bazaar',
        'items' => [['product_id' => areaProduct()->id, 'quantity' => 1]],
    ];

    $this->postJson('/api/v1/checkout/summary', $input)->assertOk()
        ->assertJsonPath('data.delivery_coverage', ['enforced' => true, 'status' => 'location_missing', 'can_request' => false, 'note' => null]);
    $this->postJson('/api/v1/checkout/place-order', $input)
        ->assertForbidden()->assertJsonPath('code', 'login_required');
    expect(Order::query()->count())->toBe(0);
});

it('checks nothing when the switch is off', function (string $account, ?array $pin): void {
    areaSwitch(false);
    areaZone();
    [$headers, $address] = areaBuyer($account, $pin);

    $this->postJson('/api/v1/checkout/summary', areaInput($address), $headers)->assertOk()
        ->assertJsonPath('data.delivery_coverage', ['enforced' => false, 'status' => null, 'can_request' => false, 'note' => null]);
    $this->postJson('/api/v1/checkout/place-order', areaInput($address), $headers)->assertCreated();
})->with('accounts')->with(['outside' => [[31.5, 73.5]], 'no pin' => [null]]);

function areaFixture(): string
{
    return base_path('tests/Fixtures/delivery-area.geojson');
}

it('imports a boundary as a draft only', function (): void {
    $this->artisan('delivery:import-zone', ['file' => areaFixture(), '--code' => 'delivery-area', '--name' => 'Delivery area'])
        ->assertSuccessful();

    $zone = DeliveryZone::query()->where('code', 'delivery-area')->firstOrFail();
    expect($zone->draft_geometry)->toEqual(json_decode(file_get_contents(areaFixture()), true))
        ->and($zone->geometry)->toBeNull()
        ->and($zone->status)->toBe('draft')
        ->and($zone->reviewed_at)->toBeNull()
        ->and($zone->draft_version)->toBe(1);
});

it('replaces an existing draft only when confirmed', function (string $answer, int $version): void {
    $arguments = ['file' => areaFixture(), '--code' => 'delivery-area', '--name' => 'Delivery area'];
    $this->artisan('delivery:import-zone', $arguments)->assertSuccessful();

    $this->artisan('delivery:import-zone', $arguments)
        ->expectsConfirmation('Zone delivery-area already has a draft. Replace it?', $answer);

    expect(DeliveryZone::query()->firstOrFail()->draft_version)->toBe($version);
})->with([['no', 1], ['yes', 2]]);

it('imports nothing from a bad file or without a name for a new zone', function (): void {
    $this->artisan('delivery:import-zone', ['file' => base_path('composer.json'), '--code' => 'bad', '--name' => 'Bad'])->assertFailed();
    $this->artisan('delivery:import-zone', ['file' => areaFixture(), '--code' => 'nameless'])->assertFailed();

    expect(DeliveryZone::query()->count())->toBe(0);
});
