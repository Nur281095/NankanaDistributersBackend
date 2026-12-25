<?php

use App\Filament\Resources\BrandResource\Pages\ListBrands;
use App\Models\Admin;
use App\Models\Brand;
use App\Models\Company;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DemoCatalogSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('filters the brands table by a searchable company selector', function (): void {
    $this->seed([
        AdminSeeder::class,
        DemoCatalogSeeder::class,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $admin = Admin::query()->where('email', 'admin@nankanadistributors.com')->firstOrFail();
    $nestle = Company::query()->where('slug', 'nestle')->firstOrFail();
    $nido = Brand::query()->where('slug', 'nido')->firstOrFail();
    $pepsi = Brand::query()->where('slug', 'pepsi')->firstOrFail();

    $this->actingAs($admin, 'admin');

    Livewire::test(ListBrands::class)
        ->assertSee('All companies')
        ->assertCanSeeTableRecords([$nido, $pepsi])
        ->filterTable('company_id', $nestle->id)
        ->assertCanSeeTableRecords([$nido])
        ->assertCanNotSeeTableRecords([$pepsi]);
});
