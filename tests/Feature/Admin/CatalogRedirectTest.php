<?php

use App\Filament\Resources\BrandResource;
use App\Filament\Resources\BrandResource\Pages\CreateBrand;
use App\Filament\Resources\BrandResource\Pages\EditBrand;
use App\Filament\Resources\CompanyResource;
use App\Filament\Resources\CompanyResource\Pages\CreateCompany;
use App\Filament\Resources\CompanyResource\Pages\EditCompany;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Models\Admin;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Product;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DemoCatalogSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([
        AdminSeeder::class,
        DemoCatalogSeeder::class,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(Admin::query()->where('email', 'admin@nankanadistributors.com')->firstOrFail(), 'admin');
});

it('redirects catalog create and edit pages to their resource list', function (): void {
    $company = Company::query()->firstOrFail();
    $brand = Brand::query()->firstOrFail();
    $product = Product::query()->firstOrFail();

    foreach ([
        [CreateCompany::class, [], CompanyResource::getUrl('index')],
        [EditCompany::class, ['record' => $company->getRouteKey()], CompanyResource::getUrl('index')],
        [CreateBrand::class, [], BrandResource::getUrl('index')],
        [EditBrand::class, ['record' => $brand->getRouteKey()], BrandResource::getUrl('index')],
        [CreateProduct::class, [], ProductResource::getUrl('index')],
        [EditProduct::class, ['record' => $product->getRouteKey()], ProductResource::getUrl('index')],
    ] as [$page, $parameters, $expectedUrl]) {
        $instance = Livewire::test($page, $parameters)->instance();

        $redirectUrl = (function (): string {
            return $this->getRedirectUrl();
        })->call($instance);

        expect($redirectUrl)->toBe($expectedUrl);
    }
});
