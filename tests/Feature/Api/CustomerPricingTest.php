<?php

use App\Enums\CatalogStatus;
use App\Enums\DiscountType;
use App\Enums\HomeSectionType;
use App\Enums\PaymentMethod;
use App\Enums\ProductCollectionSource;
use App\Models\CustomerAddress;
use App\Models\HomeSection;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Support\Facades\Queue;

// Seeded: Nido 850 (sale 799), Pepsi 220 (no sale).

beforeEach(function (): void {
    Queue::fake();
    $this->seed([SettingsSeeder::class, DemoCatalogSeeder::class]);
    setPricing('shop_verification_required', '1');
});

function setPricing(string $key, string $value): void
{
    Setting::query()->updateOrCreate(['key' => $key], ['value' => $value, 'type' => $key === 'shop_verification_required' ? 'boolean' : 'string']);
}

function pricedProduct(string $sku, array $values = []): Product
{
    $product = Product::query()->where('sku_code', $sku)->firstOrFail();
    $product->update($values);

    return $product;
}

/** Headers for one kind of viewer. */
function viewer(string $kind): array
{
    // The sanctum guard caches its user between requests of one test.
    app('auth')->forgetGuards();

    if ($kind === 'guest') {
        return [];
    }

    $user = User::factory()->create();
    $user->forceFill([
        'account_type' => $kind === 'customer' ? 'customer' : 'shop',
        'shop_verification_status' => $kind === 'verified' ? 'verified' : 'unverified',
    ])->save();

    return authApiHeaders($user);
}

function seenProduct(Product $product, string $kind): array
{
    return test()->getJson("/api/v1/products/{$product->id}", viewer($kind))->assertOk()->json('data');
}

function audienceOffer(string $audience, string $percent): Offer
{
    return Offer::query()->create([
        'title' => "Offer {$audience}",
        'discount_type' => DiscountType::Percentage,
        'discount_value' => $percent,
        'start_date' => now('Asia/Karachi')->toDateString(),
        'end_date' => now('Asia/Karachi')->addDay()->toDateString(),
        'status' => CatalogStatus::Active,
        'audience' => $audience,
    ]);
}

it('keeps shop prices for everyone when the switch is off', function (string $kind): void {
    setPricing('shop_verification_required', '0');
    setPricing('customer_markup_percent', '10');
    audienceOffer('customer', '50');
    $nido = pricedProduct('NIDO-400G', ['customer_price' => 1000]);

    expect(seenProduct($nido, $kind))->toMatchArray(['regular_price' => '850.00', 'sale_price' => '799.00', 'offer_id' => null]);
})->with(['guest', 'unverified', 'verified']);

it('lists customer prices to a customer when the switch is off', function (): void {
    setPricing('shop_verification_required', '0');
    $pepsi = pricedProduct('PEPSI-1.5L', ['customer_price' => 300]);

    $this->getJson('/api/v1/products/search?q=Pepsi', viewer('customer'))->assertOk()
        ->assertJsonPath('data.0.regular_price', '300.00');
    expect(seenProduct($pepsi, 'customer')['regular_price'])->toBe('300.00');
});

it('totals a customer order with customer prices when the switch is off', function (): void {
    setPricing('shop_verification_required', '0');
    foreach (['delivery_charges' => '50', 'customer_delivery_charges' => '120', 'free_delivery_min_amount' => '100000', 'tax_percent' => '0'] as $key => $value) {
        Setting::query()->where('key', $key)->firstOrFail()->update(['value' => $value]);
    }
    $pepsi = pricedProduct('PEPSI-1.5L', ['customer_price' => 300]);
    $headers = viewer('customer');
    $input = ['payment_method' => PaymentMethod::Cod->value, 'name' => 'Ali', 'phone' => '03009998877', 'address' => 'Main Bazaar'];

    $this->postJson('/api/v1/cart/items', ['product_id' => $pepsi->id, 'quantity' => 2], $headers)->assertCreated();
    // Delivery charge stays the shop one while the switch is off.
    $this->postJson('/api/v1/checkout/summary', $input, $headers)->assertOk()
        ->assertJsonPath('data.items.0.unit_price', '300.00')
        ->assertJsonPath('data.grand_total', '650.00');
    $this->postJson('/api/v1/checkout/place-order', $input, $headers)->assertCreated()
        ->assertJsonPath('data.grand_total', '650.00');

    expect((string) Order::query()->firstOrFail()->items()->firstOrFail()->unit_price)->toBe('300.00');
});

it('gives customer prices to everyone but verified shops', function (string $kind, string $regular, string $sale): void {
    setPricing('customer_markup_percent', '10');
    $nido = pricedProduct('NIDO-400G');

    expect(seenProduct($nido, $kind))->toMatchArray(['regular_price' => $regular, 'sale_price' => $sale]);
})->with([
    ['guest', '935.00', '878.90'],
    ['customer', '935.00', '878.90'],
    ['verified', '850.00', '799.00'],
]);

it('prefers the manual customer price over markup, without a sale unless one is set', function (): void {
    setPricing('customer_markup_percent', '10');
    $nido = pricedProduct('NIDO-400G', ['customer_price' => 1000]);

    expect(seenProduct($nido, 'guest'))->toMatchArray(['regular_price' => '1000.00', 'sale_price' => null, 'is_on_sale' => false]);

    $nido->update(['customer_sale_price' => 950]);

    expect(seenProduct($nido, 'guest'))->toMatchArray(['regular_price' => '1000.00', 'sale_price' => '950.00']);
});

it('never prices a customer below the shop', function (): void {
    $nido = pricedProduct('NIDO-400G', ['customer_price' => 700, 'customer_sale_price' => 600]);

    expect(seenProduct($nido, 'guest'))->toMatchArray(['regular_price' => '850.00', 'sale_price' => '799.00']);
});

it('hides products without a customer price or markup', function (): void {
    $nido = pricedProduct('NIDO-400G');
    pricedProduct('PEPSI-1.5L', ['customer_price' => 300]);
    audienceOffer('both', '1');
    $offer = Offer::query()->firstOrFail();
    HomeSection::query()->delete();
    $section = HomeSection::query()->create([
        'type' => HomeSectionType::ProductCollection,
        'title' => 'Featured',
        'product_source' => ProductCollectionSource::Featured,
        'is_active' => true,
        'sort_order' => 1,
    ]);

    $headers = viewer('customer');
    $this->getJson("/api/v1/products/{$nido->id}", $headers)->assertNotFound();
    $this->getJson('/api/v1/products/search?q=Nido', $headers)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/products/suggested', $headers)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/brands/{$nido->brand_id}/products", $headers)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/offers/{$offer->id}/products", $headers)->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/home', $headers)->assertOk()
        ->assertJsonPath('data.sections.0.id', $section->id)
        ->assertJsonCount(1, 'data.sections.0.data.products');
    $this->postJson('/api/v1/cart/items', ['product_id' => $nido->id, 'quantity' => 1], $headers)->assertUnprocessable();
    $this->postJson('/api/v1/checkout/summary', [
        'payment_method' => PaymentMethod::Cod->value,
        'name' => 'Ali', 'phone' => '03009998877', 'address' => 'Main Bazaar',
        'items' => [['product_id' => $nido->id, 'quantity' => 1]],
    ])->assertUnprocessable();

    expect(seenProduct($nido, 'verified')['regular_price'])->toBe('850.00');
});

it('lists only products on sale for the audience', function (): void {
    pricedProduct('NIDO-400G', ['customer_price' => 1000]);
    pricedProduct('PEPSI-1.5L', ['customer_price' => 300, 'customer_sale_price' => 280]);
    HomeSection::query()->delete();
    HomeSection::query()->create([
        'type' => HomeSectionType::ProductCollection,
        'title' => 'Sale',
        'product_source' => ProductCollectionSource::OnSale,
        'is_active' => true,
        'sort_order' => 1,
    ]);

    $this->getJson('/api/v1/home', viewer('guest'))->assertOk()
        ->assertJsonCount(1, 'data.sections.0.data.products')
        ->assertJsonPath('data.sections.0.data.products.0.sku_code', 'PEPSI-1.5L');
    $this->getJson('/api/v1/home', viewer('verified'))->assertOk()
        ->assertJsonCount(1, 'data.sections.0.data.products')
        ->assertJsonPath('data.sections.0.data.products.0.sku_code', 'NIDO-400G');
});

it('applies offers to their audience on that audience price', function (): void {
    $pepsi = pricedProduct('PEPSI-1.5L', ['customer_price' => 300]);
    $customerOffer = audienceOffer('customer', '20');
    $shopOffer = audienceOffer('shop', '10');

    expect(seenProduct($pepsi, 'customer'))->toMatchArray(['sale_price' => '240.00', 'offer_id' => $customerOffer->id])
        ->and(seenProduct($pepsi, 'verified'))->toMatchArray(['sale_price' => '198.00', 'offer_id' => $shopOffer->id]);

    $this->getJson("/api/v1/offers/{$shopOffer->id}", viewer('customer'))->assertNotFound();
    $this->getJson("/api/v1/offers/{$customerOffer->id}", viewer('verified'))->assertNotFound();
});

it('does not leak shop or purchase prices to customers', function (): void {
    $nido = pricedProduct('NIDO-400G', ['customer_price' => 1000, 'customer_sale_price' => 950]);
    $headers = viewer('customer');

    $responses = [
        $this->getJson("/api/v1/products/{$nido->id}", $headers)->assertOk(),
        $this->getJson('/api/v1/products/search?q=Nido', $headers)->assertOk(),
        $this->postJson('/api/v1/cart/items', ['product_id' => $nido->id, 'quantity' => 2], $headers)->assertCreated(),
        $this->getJson('/api/v1/cart', $headers)->assertOk(),
    ];

    foreach ($responses as $response) {
        expect($response->getContent())->not->toContain('850.00', '799.00', '650.00', 'purchase_price', 'customer_price');
    }
});

it('totals the cart and summary with customer prices', function (): void {
    $pepsi = pricedProduct('PEPSI-1.5L', ['customer_price' => 300]);
    $headers = viewer('customer');

    $this->postJson('/api/v1/cart/items', ['product_id' => $pepsi->id, 'quantity' => 2], $headers)
        ->assertCreated()
        ->assertJsonPath('data.items.0.price', '300.00')
        ->assertJsonPath('data.items.0.line_total', '600.00')
        ->assertJsonPath('data.subtotal', '600.00')
        ->assertJsonPath('data.grand_total', '603.00');

    $this->postJson('/api/v1/checkout/summary', [
        'payment_method' => PaymentMethod::Cod->value,
        'name' => 'Ali', 'phone' => '03009998877', 'address' => 'Main Bazaar',
    ], $headers)->assertOk()
        ->assertJsonPath('data.items.0.unit_price', '300.00')
        ->assertJsonPath('data.grand_total', '603.00');
});

it('stores the prices of the ordering audience', function (string $accountType, string $unitPrice): void {
    $pepsi = pricedProduct('PEPSI-1.5L', ['customer_price' => 300]);
    // Verification is still required to order; only a verified shop account gets shop prices.
    app('auth')->forgetGuards();
    $user = User::factory()->create();
    $user->forceFill(['account_type' => $accountType, 'shop_verification_status' => 'verified'])->save();

    // Customers can only order to a saved location; with no active zones any location passes.
    $address = CustomerAddress::query()->create(['user_id' => $user->id, 'name' => 'Ali', 'phone' => '03009998877', 'address' => 'Main Bazaar']);
    $address->forceFill(['latitude' => 31.05, 'longitude' => 73.05])->save();
    $headers = authApiHeaders($user);
    $this->postJson('/api/v1/cart/items', ['product_id' => $pepsi->id, 'quantity' => 2], $headers)->assertCreated();
    $this->postJson('/api/v1/checkout/place-order', ['payment_method' => PaymentMethod::Cod->value, 'address_id' => $address->id], $headers)->assertCreated();

    $item = Order::query()->firstOrFail()->items()->firstOrFail();
    expect((string) $item->unit_price)->toBe($unitPrice)
        ->and((string) $item->original_unit_price)->toBe($unitPrice);
})->with([['shop', '220.00'], ['customer', '300.00']]);

it('leaves hidden items out of an existing cart', function (): void {
    $nido = pricedProduct('NIDO-400G', ['customer_price' => 1000]);
    $headers = viewer('customer');
    $this->postJson('/api/v1/cart/items', ['product_id' => $nido->id, 'quantity' => 1], $headers)->assertCreated();

    $nido->update(['customer_price' => null]);

    $this->getJson('/api/v1/cart', $headers)->assertOk()
        ->assertJsonCount(0, 'data.items')
        ->assertJsonPath('data.subtotal', '0.00');
});
