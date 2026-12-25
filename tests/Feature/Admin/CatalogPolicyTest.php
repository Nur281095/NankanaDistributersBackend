<?php

use App\Enums\AdminStatus;
use App\Enums\CatalogStatus;
use App\Filament\Resources\BrandResource;
use App\Filament\Resources\BrandResource\Pages\ViewBrand;
use App\Filament\Resources\BrandResource\RelationManagers\ProductsRelationManager;
use App\Filament\Resources\CompanyResource\Pages\ViewCompany;
use App\Filament\Resources\CompanyResource\RelationManagers\BrandsRelationManager;
use App\Filament\Resources\ProductResource;
use App\Models\Admin;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Product;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DemoCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([
        AdminSeeder::class,
        DemoCatalogSeeder::class,
    ]);
});

describe('Admin catalog policies', function (): void {
    it('allows active admins to manage catalog resources', function (): void {
        $admin = Admin::query()->where('email', 'admin@nankanadistributors.com')->firstOrFail();
        $company = Company::query()->firstOrFail();
        $brand = Brand::query()->firstOrFail();
        $product = Product::query()->firstOrFail();

        expect(Gate::forUser($admin)->allows('viewAny', Company::class))->toBeTrue();
        expect(Gate::forUser($admin)->allows('update', $company))->toBeTrue();
        expect(Gate::forUser($admin)->allows('update', $brand))->toBeTrue();
        expect(Gate::forUser($admin)->allows('update', $product))->toBeTrue();
    });

    it('denies inactive admins catalog access', function (): void {
        $admin = Admin::query()->where('email', 'admin@nankanadistributors.com')->firstOrFail();
        $admin->update(['status' => AdminStatus::Inactive]);

        expect(Gate::forUser($admin)->allows('viewAny', Product::class))->toBeFalse();
    });

    it('links company brand rows to the brand detail page', function (): void {
        $admin = Admin::query()->where('email', 'admin@nankanadistributors.com')->firstOrFail();
        $company = Company::query()->has('brands')->firstOrFail();
        $brand = $company->brands()->firstOrFail();

        $this->actingAs($admin, 'admin');

        $component = Livewire::test(BrandsRelationManager::class, [
            'ownerRecord' => $company,
            'pageClass' => ViewCompany::class,
        ]);

        expect($component->instance()->getTable()->getRecordUrl($brand))
            ->toBe(BrandResource::getUrl('view', ['record' => $brand]));
    });

    it('shows product view and edit navigation from brand product rows', function (): void {
        $admin = Admin::query()->where('email', 'admin@nankanadistributors.com')->firstOrFail();
        $brand = Brand::query()->has('products')->firstOrFail();
        $product = $brand->products()->firstOrFail();

        $this->actingAs($admin, 'admin');

        $component = Livewire::test(ProductsRelationManager::class, [
            'ownerRecord' => $brand,
            'pageClass' => ViewBrand::class,
        ])
            ->assertCanSeeTableRecords([$product])
            ->assertTableActionHasUrl(
                'view',
                ProductResource::getUrl('view', ['record' => $product]),
                $product,
            )
            ->assertTableActionHasUrl(
                'edit',
                ProductResource::getUrl('edit', ['record' => $product]),
                $product,
            );

        expect($component->instance()->getTable()->getRecordUrl($product))
            ->toBe(ProductResource::getUrl('view', ['record' => $product]));
    });
});

describe('Catalog visibility rules', function (): void {
    it('keeps inactive catalog records out of the public api', function (): void {
        $company = Company::query()->where('slug', 'nestle')->firstOrFail();
        $company->update(['status' => CatalogStatus::Inactive]);

        $this->getJson('/api/v1/companies/'.$company->id)->assertNotFound();
    });

    it('still allows admins to load inactive companies in filament query scope', function (): void {
        $company = Company::query()->where('slug', 'nestle')->firstOrFail();
        $company->update(['status' => CatalogStatus::Inactive]);

        expect(Company::query()->whereKey($company->id)->exists())->toBeTrue();
    });
});
