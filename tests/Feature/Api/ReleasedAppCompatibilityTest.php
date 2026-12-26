<?php

use App\Models\Product;
use App\Models\Setting;
use App\Services\SettingsService;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Support\Facades\Auth;

// Released app 1.0.4+7 has no matching commit. Request shapes and response keys
// here come from the prod-snapshot branch, the API that app works against.

beforeEach(function (): void {
    $this->seed([SettingsSeeder::class, DemoCatalogSeeder::class]);

    Setting::query()->whereIn('key', [
        'shop_verification_required',
        'phone_verification_required',
        'points_enabled',
        'delivery_area_enforced',
        'customer_markup_percent',
    ])->update(['value' => '0']);
    app(SettingsService::class)->clearCache();
});

const RELEASED_USER_KEYS = [
    'id', 'name', 'email', 'phone', 'area', 'shop_name', 'profile_photo', 'status',
    'can_edit_home_layout', 'email_verified_at', 'created_at',
];

const RELEASED_PRODUCT_KEYS = [
    'id', 'company_id', 'brand_id', 'name', 'slug', 'sku_code', 'sort_order', 'image',
    'regular_price', 'sale_price', 'is_on_sale', 'unit_savings', 'offer_id', 'offer_title',
    'stock_quantity', 'in_stock', 'unit', 'items_per_carton', 'pack_label', 'status',
    'is_featured', 'is_new_arrival', 'is_suggested',
];

const RELEASED_ADDRESS_KEYS = [
    'id', 'label', 'name', 'phone', 'address', 'city', 'area', 'is_default', 'created_at', 'updated_at',
];

const RELEASED_ORDER_KEYS = [
    'id', 'order_number', 'is_guest', 'customer_name', 'customer_phone', 'customer_email',
    'delivery_address', 'city', 'area', 'subtotal', 'delivery_charges', 'discount_amount',
    'tax_percent', 'tax_amount', 'grand_total', 'refund_due', 'payment_method', 'payment_status',
    'order_status', 'notes', 'cancellation_deadline', 'can_cancel', 'cancelled_at',
    'delivered_at', 'created_at',
];

/** @return array{Authorization: string} */
function releasedRegister(): array
{
    $response = test()->postJson('/api/v1/auth/register', [
        'name' => 'Ali Khan',
        'phone' => '03001234567',
        'email' => 'ali@example.com',
        'password' => 'password1',
        'password_confirmation' => 'password1',
    ])->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonStructure(['success', 'message', 'data' => ['token', 'token_type', 'user' => RELEASED_USER_KEYS]]);

    return ['Authorization' => 'Bearer '.$response->json('data.token')];
}

function releasedProduct(): Product
{
    return Product::query()->where('sku_code', 'NIDO-400G')->firstOrFail();
}

it('registers, logs out, logs in and asks for a reset code', function (): void {
    $headers = releasedRegister();

    $this->postJson('/api/v1/auth/logout', [], $headers)->assertOk();
    Auth::forgetGuards();

    $this->postJson('/api/v1/auth/login', ['phone' => '03001234567', 'password' => 'password1'])
        ->assertOk()
        ->assertJsonStructure(['data' => ['token', 'token_type', 'user' => RELEASED_USER_KEYS]]);

    $this->postJson('/api/v1/auth/forgot-password', ['phone' => '03001234567'])->assertOk();
});

it('accepts a registration that carries area and shop name', function (): void {
    $this->postJson('/api/v1/auth/register', [
        'name' => 'Ali Khan',
        'phone' => '03001234567',
        'area' => 'guru-bazar',
        'shop_name' => null,
        'password' => 'password1',
        'password_confirmation' => 'password1',
    ])->assertCreated()->assertJsonPath('data.user.area', 'guru-bazar');
});

it('reads and updates the profile', function (): void {
    $headers = releasedRegister();

    $this->getJson('/api/v1/auth/profile', $headers)
        ->assertOk()->assertJsonStructure(['data' => RELEASED_USER_KEYS]);

    $this->patchJson('/api/v1/auth/profile', ['name' => 'New Name'], $headers)
        ->assertOk()->assertJsonPath('data.name', 'New Name');

    $this->putJson('/api/v1/auth/profile', ['name' => 'Ali Khan', 'phone' => '03001234567', 'shop_name' => ''], $headers)
        ->assertOk()->assertJsonPath('data.phone', '03001234567');
});

it('browses products with the same prices and keys', function (): void {
    $product = releasedProduct();

    $this->getJson('/api/v1/products/'.$product->id)
        ->assertOk()
        ->assertJsonStructure(['data' => RELEASED_PRODUCT_KEYS])
        ->assertJsonPath('data.regular_price', '850.00')
        ->assertJsonPath('data.sale_price', '799.00');

    $this->getJson('/api/v1/products/search?q=Nido&page=1&per_page=20')
        ->assertOk()->assertJsonStructure(['data' => ['*' => RELEASED_PRODUCT_KEYS], 'meta', 'links']);

    $this->getJson('/api/v1/products/suggested')->assertOk();
    $this->getJson('/api/v1/brands/'.$product->brand_id.'/products')->assertOk();
});

it('creates, lists, updates and deletes an address', function (): void {
    $headers = releasedRegister();

    $id = $this->postJson('/api/v1/addresses', [
        'label' => 'Home',
        'name' => 'Ali Khan',
        'phone' => '03001234567',
        'address' => '123 Main Street',
        'city' => 'Lahore',
        'area' => 'Gulberg',
        'is_default' => true,
    ], $headers)->assertCreated()
        ->assertJsonStructure(['data' => RELEASED_ADDRESS_KEYS])
        ->json('data.id');

    $this->getJson('/api/v1/addresses', $headers)
        ->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonStructure(['data' => ['*' => RELEASED_ADDRESS_KEYS]]);
    $this->getJson('/api/v1/addresses/'.$id, $headers)->assertOk();
    $this->patchJson('/api/v1/addresses/'.$id, ['address' => '45 New Road'], $headers)
        ->assertOk()->assertJsonPath('data.address', '45 New Road');
    $this->deleteJson('/api/v1/addresses/'.$id, [], $headers)->assertOk();
});

it('places, lists, shows and cancels a cash order', function (): void {
    $headers = releasedRegister();
    $addressId = $this->postJson('/api/v1/addresses', [
        'name' => 'Ali Khan',
        'phone' => '03001234567',
        'address' => '123 Main Street',
    ], $headers)->assertCreated()->json('data.id');

    $this->postJson('/api/v1/cart/items', ['product_id' => releasedProduct()->id, 'quantity' => 1], $headers)
        ->assertCreated();

    $this->postJson('/api/v1/checkout/summary', ['payment_method' => 'cod', 'address_id' => $addressId], $headers)
        ->assertOk()
        ->assertJsonStructure(['data' => [
            'subtotal', 'delivery_charges', 'discount_amount', 'tax_percent', 'tax_amount', 'grand_total',
            'min_order_amount', 'min_order_met', 'currency', 'payment_method', 'delivery',
        ]])
        // 799.00 plus the seeded 0.50% tax; delivery is seeded at 0.
        ->assertJsonPath('data.grand_total', '803.00');

    $orderId = $this->postJson('/api/v1/checkout/place-order', ['payment_method' => 'cod', 'address_id' => $addressId], $headers)
        ->assertCreated()
        ->assertJsonStructure(['data' => [...RELEASED_ORDER_KEYS, 'items', 'status_logs']])
        ->assertJsonPath('data.grand_total', '803.00')
        ->assertJsonPath('data.order_status', 'received')
        ->json('data.id');

    $this->getJson('/api/v1/orders?status_group=current&page=1&per_page=20', $headers)
        ->assertOk()
        ->assertJsonStructure(['data' => ['*' => [...RELEASED_ORDER_KEYS, 'items_count']], 'meta', 'links'])
        ->assertJsonPath('data.0.id', $orderId);
    $this->getJson('/api/v1/orders/'.$orderId, $headers)
        ->assertOk()->assertJsonStructure(['data' => [...RELEASED_ORDER_KEYS, 'items', 'status_logs']]);
    $this->postJson('/api/v1/orders/'.$orderId.'/cancel', [], $headers)
        ->assertOk()->assertJsonPath('data.order_status', 'cancelled');
});

it('places an order from typed delivery details', function (): void {
    $headers = releasedRegister();

    $this->postJson('/api/v1/cart/items', ['product_id' => releasedProduct()->id, 'quantity' => 1], $headers)
        ->assertCreated();

    $this->postJson('/api/v1/checkout/place-order', [
        'payment_method' => 'cod',
        'name' => 'Ali Khan',
        'phone' => '03001234567',
        'address' => 'House 12, Model Town',
        'city' => 'Lahore',
    ], $headers)->assertCreated();
});

/** @return array<string, mixed> */
function releasedGuestPayload(): array
{
    return [
        'payment_method' => 'cod',
        'name' => 'Guest Buyer',
        'phone' => '03001112233',
        'email' => 'guest@example.com',
        'address' => 'Shop 3, Main Bazaar',
        'city' => 'Lahore',
        'items' => [['product_id' => releasedProduct()->id, 'quantity' => 1]],
    ];
}

it('accepts a guest order as prod-snapshot did while guest orders are not blocked', function (): void {
    $this->postJson('/api/v1/checkout/summary', releasedGuestPayload())->assertOk();

    $this->postJson('/api/v1/checkout/place-order', releasedGuestPayload())
        ->assertCreated()
        ->assertJsonStructure(['data' => [...RELEASED_ORDER_KEYS, 'items', 'status_logs']])
        ->assertJsonPath('data.is_guest', true)
        ->assertJsonPath('data.grand_total', '803.00');

    $this->assertDatabaseHas('guest_customers', ['phone' => '03001112233', 'email' => 'guest@example.com']);
});

it('refuses a guest order with login_required while guest orders are blocked', function (): void {
    Setting::query()->where('key', 'block_guest_orders')->update(['value' => '1']);

    $this->postJson('/api/v1/checkout/summary', releasedGuestPayload())->assertOk();

    $this->postJson('/api/v1/checkout/place-order', releasedGuestPayload())
        ->assertForbidden()
        ->assertJsonPath('success', false)
        ->assertJsonPath('code', 'login_required');

    $this->assertDatabaseCount('orders', 0);
    $this->assertDatabaseCount('guest_customers', 0);
});
