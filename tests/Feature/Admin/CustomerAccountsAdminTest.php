<?php

use App\Enums\AdminRole;
use App\Enums\AdminStatus;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\UserResource\Pages\ViewUser;
use App\Models\Admin;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\DemoCatalogSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

function accountsAdmin(AdminRole $role): Admin
{
    return Admin::query()->create([
        'name' => $role->value,
        'email' => $role->value.'@example.com',
        'password' => 'password',
        'role' => $role,
        'status' => AdminStatus::Active,
    ]);
}

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

describe('price validation', function (): void {
    beforeEach(function (): void {
        $this->seed(DemoCatalogSeeder::class);
        $this->actingAs(accountsAdmin(AdminRole::Admin), 'admin');
        $this->product = Product::query()->where('sku_code', 'NIDO-400G')->firstOrFail();
    });

    it('rejects invalid customer prices', function (array $prices, string $field): void {
        Livewire::test(EditProduct::class, ['record' => $this->product->getRouteKey()])
            ->fillForm(['is_on_sale' => false, 'regular_price' => 100, ...$prices])
            ->call('save')
            ->assertHasFormErrors([$field]);
    })->with([
        'below shop price' => [['customer_price' => 99, 'customer_sale_price' => null], 'customer_price'],
        'sale equal to customer price' => [['customer_price' => 120, 'customer_sale_price' => 120], 'customer_sale_price'],
        'sale above customer price' => [['customer_price' => 120, 'customer_sale_price' => 130], 'customer_sale_price'],
        'sale without customer price' => [['customer_price' => null, 'customer_sale_price' => 90], 'customer_sale_price'],
    ]);

    it('saves valid customer prices', function (): void {
        Livewire::test(EditProduct::class, ['record' => $this->product->getRouteKey()])
            ->fillForm(['is_on_sale' => false, 'regular_price' => 100, 'customer_price' => 100, 'customer_sale_price' => 90])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($this->product->refresh()->customer_price)->toBe('100.00')
            ->and($this->product->customer_sale_price)->toBe('90.00');
    });
});

describe('temporary password', function (): void {
    it('can be set by admins and managers', function (AdminRole $role): void {
        $user = User::factory()->create();
        $user->createToken('mobile-api');
        $this->actingAs(accountsAdmin($role), 'admin');

        Livewire::test(ViewUser::class, ['record' => $user->getRouteKey()])
            ->callAction('setTemporaryPassword', ['password' => 'Temp1234'])
            ->assertHasNoActionErrors();

        $user->refresh();
        expect(Hash::check('Temp1234', $user->password))->toBeTrue()
            ->and($user->must_change_password)->toBeTrue()
            ->and($user->tokens()->count())->toBe(0);
    })->with([AdminRole::Admin, AdminRole::Manager]);

    it('is hidden from other roles', function (AdminRole $role): void {
        $user = User::factory()->create();
        $this->actingAs(accountsAdmin($role), 'admin');

        Livewire::test(ViewUser::class, ['record' => $user->getRouteKey()])
            ->assertActionHidden('setTemporaryPassword');
    })->with([AdminRole::InventoryStaff, AdminRole::DeliveryStaff, AdminRole::SalesStaff]);

    it('rejects weak passwords', function (string $password): void {
        $user = User::factory()->create();
        $this->actingAs(accountsAdmin(AdminRole::Admin), 'admin');

        Livewire::test(ViewUser::class, ['record' => $user->getRouteKey()])
            ->callAction('setTemporaryPassword', ['password' => $password])
            ->assertHasActionErrors(['password']);

        expect($user->fresh()->must_change_password)->toBeFalse();
    })->with(['Ab1', 'abcdefgh', '12345678']);
});
