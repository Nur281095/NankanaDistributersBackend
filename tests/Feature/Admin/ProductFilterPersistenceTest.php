<?php

use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Models\Admin;
use App\Models\Company;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DemoCatalogSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('keeps applied product filters when the products table is mounted again', function (): void {
    $this->seed([
        AdminSeeder::class,
        DemoCatalogSeeder::class,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(Admin::query()->where('email', 'admin@nankanadistributors.com')->firstOrFail(), 'admin');
    $company = Company::query()->firstOrFail();

    $listProducts = Livewire::test(ListProducts::class)
        ->filterTable('company_id', $company->id);

    $sessionKey = $listProducts->instance()->getTableFiltersSessionKey();

    expect(session()->get($sessionKey))->toMatchArray([
        'company_id' => ['value' => $company->id],
    ]);

    Livewire::test(ListProducts::class)
        ->assertSet('tableFilters.company_id.value', $company->id);
});
