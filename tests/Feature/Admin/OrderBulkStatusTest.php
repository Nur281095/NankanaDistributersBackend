<?php

use App\Enums\OrderStatus;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Models\Admin;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SettingsSeeder;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([AdminSeeder::class, SettingsSeeder::class, DemoCatalogSeeder::class]);

    $this->admin = Admin::query()->where('email', 'admin@nankanadistributors.com')->firstOrFail();
    $user = User::factory()->create(['phone' => '03001112233']);
    $product = Product::query()->where('sku_code', 'NIDO-400G')->firstOrFail();
    $product->update(['stock_quantity' => 10]);

    $this->orders = collect(range(1, 2))->map(
        fn (): Order => Order::query()->findOrFail(placeCodOrder($user, $product->fresh(), 1)),
    );

    $this->actingAs($this->admin, 'admin');
});

it('updates the selected orders and skips the ones that cannot move', function (): void {
    [$open, $cancelled] = $this->orders->all();
    $cancelled->update(['order_status' => OrderStatus::Cancelled]);

    Livewire::test(ListOrders::class)
        ->callTableBulkAction('updateStatus', $this->orders, [
            'order_status' => OrderStatus::Packed->value,
            'note' => 'Packed in bulk',
        ])
        ->assertHasNoTableBulkActionErrors()
        ->assertNotified(
            Notification::make()
                ->title('1 order updated')
                ->body('Skipped: '.$cancelled->order_number)
                ->warning()
                ->persistent(),
        )
        ->assertSet('selectedTableRecords', []);

    expect($open->fresh()->order_status)->toBe(OrderStatus::Packed)
        ->and($open->statusLogs()->latest('id')->first()->note)->toBe('Packed in bulk')
        ->and($cancelled->fresh()->order_status)->toBe(OrderStatus::Cancelled);
});

it('does not offer bulk cancel', function (): void {
    Livewire::test(ListOrders::class)
        ->callTableBulkAction('updateStatus', $this->orders, [
            'order_status' => OrderStatus::Cancelled->value,
        ])
        ->assertHasTableBulkActionErrors(['order_status']);

    $this->orders->each(
        fn (Order $order) => expect($order->fresh()->order_status)->toBe(OrderStatus::Received),
    );
});

it('does not cancel through the single order status update', function (): void {
    $order = $this->orders->first();

    Livewire::test(ViewOrder::class, ['record' => $order->id])
        ->callAction('updateOrderStatus', ['order_status' => OrderStatus::Cancelled->value])
        ->assertHasActionErrors(['order_status']);

    expect($order->fresh()->order_status)->toBe(OrderStatus::Received);
});
