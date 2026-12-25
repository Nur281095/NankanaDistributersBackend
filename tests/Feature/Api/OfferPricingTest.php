<?php

use App\Enums\CatalogStatus;
use App\Enums\DiscountType;
use App\Enums\OfferTargetType;
use App\Models\Offer;
use App\Models\Product;
use App\Models\User;
use App\Services\OfferPricingService;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([SettingsSeeder::class, DemoCatalogSeeder::class]);
    $this->product = Product::query()->where('sku_code', 'NIDO-400G')->firstOrFail();
    $this->product->update(['regular_price' => '1000.00', 'sale_price' => '850.00', 'is_on_sale' => true, 'stock_quantity' => 20]);
});

function pricingOffer(string $type, string $value, ?Product $target = null, array $overrides = []): Offer
{
    $offer = Offer::query()->create(array_merge([
        'title' => 'Test offer', 'discount_type' => $type, 'discount_value' => $value,
        'start_date' => now('Asia/Karachi')->toDateString(), 'end_date' => now('Asia/Karachi')->toDateString(),
        'status' => CatalogStatus::Active,
    ], $overrides));
    if ($target) {
        $offer->targets()->create(['target_type' => OfferTargetType::Product, 'target_id' => $target->id]);
    }

    return $offer;
}

it('chooses the best sale or eligible offer without stacking and handles expiry and zero price', function (): void {
    $service = app(OfferPricingService::class);
    pricingOffer(DiscountType::Percentage->value, '10', $this->product);
    expect($service->price($this->product)['unit_price'])->toBe('850.00');
    $best = pricingOffer(DiscountType::Fixed->value, '200', $this->product);
    $price = $service->price($this->product);
    expect($price['unit_price'])->toBe('800.00')->and($price['offer_id'])->toBe($best->id);
    pricingOffer(DiscountType::Percentage->value, '100', $this->product, ['status' => CatalogStatus::Inactive]);
    pricingOffer(DiscountType::Percentage->value, '100', $this->product, ['start_date' => now('Asia/Karachi')->addDay()->toDateString(), 'end_date' => now('Asia/Karachi')->addDays(2)->toDateString()]);
    expect($service->price($this->product)['unit_price'])->toBe('800.00');
    pricingOffer(DiscountType::Fixed->value, '2000', $this->product);
    expect($service->price($this->product)['unit_price'])->toBe('0.00');
});

it('uses current pricing in cart and checkout and snapshots it on the order', function (): void {
    $offer = pricingOffer(DiscountType::Fixed->value, '200', $this->product);
    $user = User::factory()->create();
    $headers = authApiHeaders($user);
    $input = ['payment_method' => 'cod', 'name' => 'Ali Khan', 'phone' => '03009998877', 'address' => 'House 12'];
    $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 2], $headers)
        ->assertCreated()->assertJsonPath('data.items.0.price', '800.00')->assertJsonPath('data.subtotal', '1600.00');
    $this->postJson('/api/v1/checkout/summary', $input, $headers)->assertOk()
        ->assertJsonPath('data.items.0.original_unit_price', '1000.00')
        ->assertJsonPath('data.items.0.unit_savings', '200.00')->assertJsonPath('data.subtotal', '1600.00');
    $response = $this->postJson('/api/v1/checkout/place-order', $input, $headers)->assertCreated()
        ->assertJsonPath('data.items.0.unit_price', '800.00')->assertJsonPath('data.items.0.unit_savings', '200.00');
    $offer->update(['discount_value' => '300']);
    $this->assertDatabaseHas('order_items', ['order_id' => $response->json('data.id'), 'unit_price' => '800', 'original_unit_price' => '1000', 'unit_savings' => '200', 'offer_id_snapshot' => $offer->id]);
});

it('matches company and brand targets and exposes pricing in catalog and guest checkout', function (): void {
    $brand = pricingOffer(DiscountType::Percentage->value, '10');
    $brand->targets()->create(['target_type' => OfferTargetType::Brand, 'target_id' => $this->product->brand_id]);
    $company = pricingOffer(DiscountType::Percentage->value, '25');
    $company->targets()->create(['target_type' => OfferTargetType::Company, 'target_id' => $this->product->company_id]);
    $this->getJson('/api/v1/products/'.$this->product->id)->assertOk()
        ->assertJsonPath('data.sale_price', '750.00')->assertJsonPath('data.unit_savings', '250.00');
    $input = ['payment_method' => 'cod', 'name' => 'Ali Khan', 'phone' => '03009998877', 'address' => 'House 12', 'items' => [['product_id' => $this->product->id, 'quantity' => 2]]];
    $this->postJson('/api/v1/checkout/summary', $input)->assertOk()->assertJsonPath('data.subtotal', '1500.00');
    $this->postJson('/api/v1/checkout/place-order', $input)->assertCreated()->assertJsonPath('data.items.0.unit_price', '750.00');
});

it('reprices an existing cart after an offer expires', function (): void {
    $offer = pricingOffer(DiscountType::Fixed->value, '200', $this->product);
    $user = User::factory()->create();
    $headers = authApiHeaders($user);
    $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 2], $headers)
        ->assertCreated()->assertJsonPath('data.items.0.price', '800.00');
    $offer->update(['status' => CatalogStatus::Inactive]);
    $this->getJson('/api/v1/cart', $headers)->assertOk()
        ->assertJsonPath('data.items.0.price', '850.00')->assertJsonPath('data.subtotal', '1700.00');
});

it('rounds percentage prices to paisa and does not apply a target for another product', function (): void {
    $this->product->update(['regular_price' => '10.05', 'sale_price' => null, 'is_on_sale' => false]);
    $other = Product::query()->whereKeyNot($this->product->id)->firstOrFail();
    pricingOffer(DiscountType::Percentage->value, '100', $other);
    expect(app(OfferPricingService::class)->price($this->product)['unit_price'])->toBe('10.05');
    pricingOffer(DiscountType::Percentage->value, '10', $this->product);
    expect(app(OfferPricingService::class)->price($this->product)['unit_price'])->toBe('9.05');
});
