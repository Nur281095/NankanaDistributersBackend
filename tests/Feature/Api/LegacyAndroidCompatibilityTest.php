<?php

use App\Models\Product;
use App\Models\Setting;
use App\Services\SettingsService;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([SettingsSeeder::class, DemoCatalogSeeder::class]);

    Setting::query()->whereIn('key', [
        'shop_verification_required',
        'phone_verification_required',
        'points_enabled',
        'delivery_area_enforced',
    ])->update(['value' => '0']);
    app(SettingsService::class)->clearCache();
});

// Request shapes are based on the earliest available integrated mobile source,
// commit bc9b939. The exact source of the live 1.0.4 build 7 is unavailable.
it('supports the earlier Android account, catalog and order workflow with new switches off', function (): void {
    $credentials = ['phone' => '03001234567', 'password' => 'password1'];
    $registration = $this->postJson('/api/v1/auth/register', [
        'name' => 'Ali Khan',
        ...$credentials,
        'password_confirmation' => 'password1',
        'area' => 'guru-bazar',
        'shop_name' => 'Ali Store',
    ])->assertCreated()->assertJsonStructure(['data' => ['token', 'user' => ['id', 'name', 'phone']]]);

    $registrationHeaders = ['Authorization' => 'Bearer '.$registration->json('data.token')];
    $this->postJson('/api/v1/auth/logout', [], $registrationHeaders)->assertOk();
    Auth::forgetGuards();

    $login = $this->postJson('/api/v1/auth/login', $credentials)
        ->assertOk()->assertJsonStructure(['data' => ['token', 'user' => ['id', 'name', 'phone']]]);
    $headers = ['Authorization' => 'Bearer '.$login->json('data.token')];

    $this->getJson('/api/v1/auth/profile', $headers)
        ->assertOk()->assertJsonPath('data.phone', $credentials['phone']);

    $product = Product::query()->where('sku_code', 'NIDO-400G')->firstOrFail();
    $this->getJson('/api/v1/products/'.$product->id)
        ->assertOk()->assertJsonPath('data.id', $product->id)
        ->assertJsonStructure(['data' => ['id', 'name', 'regular_price']]);

    $address = $this->postJson('/api/v1/addresses', [
        'label' => 'Shop',
        'name' => 'Ali Khan',
        'phone' => $credentials['phone'],
        'address' => '123 Main Street',
        'city' => 'Nankana Sahib',
        'is_default' => true,
    ], $headers)->assertCreated()->assertJsonStructure(['data' => ['id', 'address']]);
    $this->getJson('/api/v1/addresses', $headers)->assertOk()->assertJsonCount(1, 'data');

    $this->postJson('/api/v1/cart/items', [
        'product_id' => $product->id,
        'quantity' => 1,
    ], $headers)->assertCreated();

    $order = $this->postJson('/api/v1/checkout/place-order', [
        'payment_method' => 'cod',
        'address_id' => $address->json('data.id'),
    ], $headers)->assertCreated()
        ->assertJsonStructure(['data' => ['id', 'order_number', 'grand_total', 'payment_method', 'order_status', 'payment_status']]);

    $this->getJson('/api/v1/orders?status_group=current&page=1&per_page=20', $headers)
        ->assertOk()->assertJsonStructure(['data', 'meta', 'links'])
        ->assertJsonFragment(['id' => $order->json('data.id')]);
});
