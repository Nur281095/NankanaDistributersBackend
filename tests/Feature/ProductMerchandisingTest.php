<?php

use App\Enums\CatalogStatus;
use App\Enums\HomeSectionType;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Models\Admin;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Product;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\HomeSectionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([
        AdminSeeder::class,
        DemoCatalogSeeder::class,
        HomeSectionsSeeder::class,
    ]);
});

describe('Product merchandising', function (): void {
    it('requires a valid sale price when On sale is enabled in Filament', function (): void {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $admin = Admin::query()->where('email', 'admin@nankanadistributors.com')->firstOrFail();
        $company = Company::query()->where('slug', 'nestle')->firstOrFail();
        $brand = Brand::query()->where('slug', 'nido')->firstOrFail();

        $this->actingAs($admin, 'admin');

        $productData = [
            'company_id' => $company->id,
            'brand_id' => $brand->id,
            'name' => 'Merchandising validation product',
            'sku_code' => 'MERCH-VALIDATION',
            'regular_price' => 100,
            'is_on_sale' => true,
            'stock_quantity' => 10,
            'low_stock_threshold' => 2,
            'status' => CatalogStatus::Active->value,
            'sort_order' => 0,
        ];

        Livewire::test(CreateProduct::class)
            ->fillForm($productData)
            ->call('create')
            ->assertHasFormErrors(['sale_price' => 'required']);

        Livewire::test(CreateProduct::class)
            ->fillForm(array_merge($productData, ['sale_price' => 100]))
            ->call('create')
            ->assertHasFormErrors(['sale_price' => 'lt']);

        Livewire::test(CreateProduct::class)
            ->fillForm(array_merge($productData, [
                'sale_price' => 90,
                'is_new_arrival' => true,
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $product = Product::query()->where('sku_code', 'MERCH-VALIDATION')->firstOrFail();

        expect($product->is_on_sale)->toBeTrue()
            ->and($product->sale_price)->toBe('90.00')
            ->and($product->is_new_arrival)->toBeTrue();
    });

    it('clears sale price when On sale is disabled', function (): void {
        $product = Product::query()->where('sku_code', 'NIDO-400G')->firstOrFail();

        $product->update([
            'is_on_sale' => false,
            'sale_price' => 700,
        ]);

        expect($product->refresh()->is_on_sale)->toBeFalse()
            ->and($product->sale_price)->toBeNull();
    });

    it('uses explicit flags for New Arrivals and On Sale collections', function (): void {
        $nido = Product::query()->where('sku_code', 'NIDO-400G')->firstOrFail();
        $pepsi = Product::query()->where('sku_code', 'PEPSI-1.5L')->firstOrFail();

        $nido->update(['is_new_arrival' => false]);
        $pepsi->update(['is_new_arrival' => true]);

        DB::table('products')->where('id', $pepsi->id)->update([
            'sale_price' => 200,
            'is_on_sale' => false,
        ]);

        $response = $this->getJson('/api/v1/home')->assertOk();
        $collections = collect($response->json('data.sections'))
            ->where('type', HomeSectionType::ProductCollection->value)
            ->keyBy('title');

        expect(collect($collections['New arrivals']['data']['products'])->pluck('sku_code')->all())
            ->toBe(['PEPSI-1.5L'])
            ->and(collect($collections['On sale']['data']['products'])->pluck('sku_code')->all())
            ->toBe(['NIDO-400G']);
    });

    it('exposes merchandising flags through the catalog API', function (): void {
        $product = Product::query()->where('sku_code', 'NIDO-400G')->firstOrFail();

        $this->getJson("/api/v1/products/{$product->id}")
            ->assertOk()
            ->assertJsonPath('data.is_on_sale', true)
            ->assertJsonPath('data.is_new_arrival', true)
            ->assertJsonPath('data.sale_price', '799.00');
    });
});
