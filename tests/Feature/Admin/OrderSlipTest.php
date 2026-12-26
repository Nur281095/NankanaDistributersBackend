<?php

use App\Enums\AdminStatus;
use App\Enums\PaymentMethod;
use App\Models\Admin;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderService;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([
        AdminSeeder::class,
        SettingsSeeder::class,
        DemoCatalogSeeder::class,
    ]);

    $this->admin = Admin::query()->where('email', 'admin@nankanadistributors.com')->firstOrFail();
    $this->nido = Product::query()->where('sku_code', 'NIDO-400G')->firstOrFail();
    $this->pepsi = Product::query()->where('sku_code', 'PEPSI-1.5L')->firstOrFail();
    $this->user = User::factory()->create(['phone' => '03007776655']);

    $headers = authApiHeaders($this->user);

    test()->postJson('/api/v1/cart/items', [
        'product_id' => $this->nido->id,
        'quantity' => 1,
    ], $headers)->assertCreated();

    test()->postJson('/api/v1/cart/items', [
        'product_id' => $this->pepsi->id,
        'quantity' => 1,
    ], $headers)->assertCreated();

    $response = test()->postJson('/api/v1/checkout/place-order', [
        'payment_method' => PaymentMethod::Cod->value,
        'name' => $this->user->name,
        'phone' => $this->user->phone,
        'address' => 'House 12, Model Town',
        'city' => 'Lahore',
    ], $headers);

    $response->assertCreated();
    $this->order = Order::query()->with('items')->findOrFail($response->json('data.id'));
    $pepsiLine = $this->order->items->firstWhere('product_id', $this->pepsi->id);
    $this->order = app(OrderService::class)->markItemOutOfStock($this->order, $pepsiLine, $this->admin);
});

it('prints an order slip that marks out of stock products', function (): void {
    $this->actingAs($this->admin, 'admin');

    // The unit is stored with the order line, so a later product edit cannot
    // change what was sold on an existing receipt.
    $this->nido->update(['unit' => 'Changed after checkout']);
    $this->order->refresh();

    $this->get(route('filament.admin.orders.slip.print', $this->order))
        ->assertOk()
        ->assertSee('Al Basit Traders')
        ->assertSee('Near Boys Degree College, Purana')
        ->assertSee('0308-4777086')
        ->assertSee('0305-4139739')
        ->assertSee('#'.$this->order->order_number)
        ->assertSee('System Admin')
        ->assertSee('Nido 400g')
        ->assertSee('<div class="item-unit">400g</div>', false)
        ->assertSee('Pepsi 1.5L')
        ->assertSee('<div class="item-unit">1.5L</div>', false)
        ->assertSee('Out of stock - not supplied')
        ->assertSee('Some items on this order will not be supplied.')
        ->assertSee('Filer Tax: 0.5%')
        ->assertSee('Final Bill: 803 Rs')
        ->assertSee('House 12, Model Town');
});

it('uses the current product unit when printing a legacy order item without a unit snapshot', function (): void {
    $this->order->items()
        ->where('product_id', $this->nido->id)
        ->update(['unit' => null]);
    $this->nido->update(['unit' => 'Legacy 400 gram pack']);
    $this->order->refresh();

    $this->actingAs($this->admin, 'admin');

    $this->get(route('filament.admin.orders.slip.print', $this->order))
        ->assertOk()
        ->assertSee('<div class="item-unit">Legacy 400 gram pack</div>', false);
});

it('says every item is out of stock when none remain supplied', function (): void {
    $nidoLine = $this->order->items->firstWhere('product_id', $this->nido->id);
    $closed = app(OrderService::class)->markItemOutOfStock($this->order, $nidoLine, $this->admin);

    $this->actingAs($this->admin, 'admin');

    $this->get(route('filament.admin.orders.slip.print', $closed))
        ->assertOk()
        ->assertSee('Every item on this order is out of stock and will not be supplied.')
        ->assertSee('Out of stock - not supplied')
        ->assertSee('Final Bill: 0 Rs')
        ->assertSee('Total Items: 0');
});

it('downloads the same order as a pdf', function (): void {
    $this->actingAs($this->admin, 'admin');

    $response = $this->get(route('filament.admin.orders.slip.download', $this->order));

    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('application/pdf')
        ->and($response->headers->get('content-disposition'))->toContain($this->order->order_number.'.pdf')
        ->and(substr($response->getContent(), 0, 4))->toBe('%PDF');
});

it('keeps the slip closed to guests and inactive admins', function (): void {
    $this->get(route('filament.admin.orders.slip.print', $this->order))
        ->assertRedirect();

    $this->admin->update(['status' => AdminStatus::Inactive]);
    $this->actingAs($this->admin, 'admin');

    $this->get(route('filament.admin.orders.slip.download', $this->order))
        ->assertForbidden();
});
