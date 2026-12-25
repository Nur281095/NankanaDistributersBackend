<?php

use App\Enums\CatalogStatus;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Models\Admin;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\HomeSectionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([
        AdminSeeder::class,
        DemoCatalogSeeder::class,
        HomeSectionsSeeder::class,
    ]);
});

describe('Product packing', function (): void {
    it('stores packing metadata while keeping existing products retail-only', function (): void {
        $product = Product::query()->where('sku_code', 'NIDO-400G')->firstOrFail();

        expect($product->items_per_carton)->toBeNull()
            ->and($product->pack_label)->toBeNull();

        $product->update([
            'items_per_carton' => 12,
        ]);

        expect($product->refresh()->items_per_carton)->toBe(12)
            ->and($product->pack_label)->toBe('Carton');

        $product->update([
            'items_per_carton' => null,
        ]);

        expect($product->refresh()->items_per_carton)->toBeNull()
            ->and($product->pack_label)->toBeNull();
    });

    it('exposes packing metadata on catalog and product detail responses', function (): void {
        $product = Product::query()->where('sku_code', 'NIDO-400G')->firstOrFail();
        $product->update([
            'items_per_carton' => 12,
            'pack_label' => 'Box',
        ]);

        $this->getJson("/api/v1/brands/{$product->brand_id}/products")
            ->assertOk()
            ->assertJsonPath('data.0.items_per_carton', 12)
            ->assertJsonPath('data.0.pack_label', 'Box');

        $this->getJson("/api/v1/products/{$product->id}")
            ->assertOk()
            ->assertJsonPath('data.items_per_carton', 12)
            ->assertJsonPath('data.pack_label', 'Box');

        $retailOnlyProduct = Product::query()->where('sku_code', 'PEPSI-1.5L')->firstOrFail();

        $this->getJson("/api/v1/products/{$retailOnlyProduct->id}")
            ->assertOk()
            ->assertJsonPath('data.items_per_carton', null)
            ->assertJsonPath('data.pack_label', null);
    });

    it('exposes packing metadata on home product cards', function (): void {
        Product::query()->where('sku_code', 'NIDO-400G')->update([
            'items_per_carton' => 12,
            'pack_label' => 'Case',
        ]);

        $response = $this->getJson('/api/v1/home')->assertOk();
        $products = collect($response->json('data.sections'))
            ->flatMap(fn (array $section): array => $section['data']['products'] ?? []);
        $product = $products->firstWhere('sku_code', 'NIDO-400G');

        expect($product)->not->toBeNull()
            ->and($product['items_per_carton'])->toBe(12)
            ->and($product['pack_label'])->toBe('Case');
    });

    it('validates packing values in the Filament product form', function (): void {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $admin = Admin::query()->where('email', 'admin@nankanadistributors.com')->firstOrFail();
        $company = Company::query()->where('slug', 'nestle')->firstOrFail();
        $brand = Brand::query()->where('slug', 'nido')->firstOrFail();

        $this->actingAs($admin, 'admin');

        $validProductData = [
            'company_id' => $company->id,
            'brand_id' => $brand->id,
            'name' => 'Packing validation product',
            'sku_code' => 'PACK-VALIDATION',
            'regular_price' => 100,
            'stock_quantity' => 10,
            'low_stock_threshold' => 2,
            'status' => CatalogStatus::Active->value,
            'sort_order' => 0,
        ];

        Livewire::test(CreateProduct::class)
            ->fillForm(array_merge($validProductData, [
                'items_per_carton' => 1,
                'pack_label' => 'Carton',
            ]))
            ->call('create')
            ->assertHasFormErrors([
                'items_per_carton' => 'min',
            ]);

        Livewire::test(CreateProduct::class)
            ->fillForm(array_merge($validProductData, [
                'items_per_carton' => 2.5,
                'pack_label' => 'Carton',
            ]))
            ->call('create')
            ->assertHasFormErrors([
                'items_per_carton' => 'integer',
            ]);

        Livewire::test(CreateProduct::class)
            ->fillForm(array_merge($validProductData, [
                'items_per_carton' => 12,
                'pack_label' => null,
            ]))
            ->call('create')
            ->assertHasFormErrors([
                'pack_label' => 'required',
            ]);
    });

    it('persists multi-digit carton quantities entered through the Filament form', function (): void {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $admin = Admin::query()->where('email', 'admin@nankanadistributors.com')->firstOrFail();
        $company = Company::query()->where('slug', 'nestle')->firstOrFail();
        $brand = Brand::query()->where('slug', 'nido')->firstOrFail();

        $this->actingAs($admin, 'admin');

        Livewire::test(CreateProduct::class)
            ->fillForm([
                'company_id' => $company->id,
                'brand_id' => $brand->id,
                'name' => 'Twenty-four pack product',
                'sku_code' => 'PACK-24',
                'regular_price' => 100,
                'stock_quantity' => 24,
                'low_stock_threshold' => 2,
                'status' => CatalogStatus::Active->value,
                'sort_order' => 0,
                'items_per_carton' => 24,
                'pack_label' => 'Carton',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        expect(Product::query()->where('sku_code', 'PACK-24')->value('items_per_carton'))
            ->toBe(24);
    });

    it('continues to treat cart quantities as pieces', function (): void {
        $product = Product::query()->where('sku_code', 'NIDO-400G')->firstOrFail();
        $product->update([
            'items_per_carton' => 12,
            'pack_label' => 'Carton',
        ]);
        $user = User::factory()->create();

        $this->postJson('/api/v1/cart/items', [
            'product_id' => $product->id,
            'quantity' => 24,
        ], authApiHeaders($user))
            ->assertCreated()
            ->assertJsonPath('data.items.0.quantity', 24);
    });
});
