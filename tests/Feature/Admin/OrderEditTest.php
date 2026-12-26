<?php

use App\Enums\AccountType;
use App\Enums\AdminRole;
use App\Enums\OrderPaymentStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PriceAudience;
use App\Exceptions\BusinessException;
use App\Filament\Resources\OrderResource\Pages\EditOrder;
use App\Filament\Resources\OrderResource\RelationManagers\ItemsRelationManager;
use App\Models\Admin;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\OfferPricingService;
use App\Services\OrderService;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([AdminSeeder::class, SettingsSeeder::class, DemoCatalogSeeder::class]);

    $this->admin = Admin::query()->where('email', 'admin@nankanadistributors.com')->firstOrFail();
    $this->user = User::factory()->create(['phone' => '03001112233', 'shop_name' => 'Old Shop']);
    $nido = Product::query()->where('sku_code', 'NIDO-400G')->firstOrFail();
    $this->order = Order::query()->findOrFail(placeCodOrder($this->user, $nido, 1));
});

it('does not restore stock when a delivered order is deleted', function (): void {
    $product = $this->order->items()->sole()->product;
    $remainingStock = $product->stock_quantity;
    $this->order->update(['order_status' => OrderStatus::Delivered]);

    $this->order->fresh()->delete();

    expect($product->fresh()->stock_quantity)->toBe($remainingStock);
});

it('lets an admin correct the order and the account from the edit page', function (): void {
    $this->actingAs($this->admin, 'admin');

    Livewire::test(EditOrder::class, ['record' => $this->order->id])
        ->assertFormSet(['user_name' => $this->user->name, 'user_shop_name' => 'Old Shop'])
        ->fillForm([
            'customer_phone' => '03009998877',
            'delivery_address' => 'House 99, Model Town',
            'delivery_charges' => 250,
            'user_shop_name' => 'New Shop',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $order = $this->order->fresh();
    $taxable = bcadd((string) $order->subtotal, '250', 2);

    expect($order->customer_phone)->toBe('03009998877')
        ->and($order->delivery_address)->toBe('House 99, Model Town')
        ->and($order->delivery_charges)->toBe('250.00')
        ->and($order->grand_total)->toBe(bcadd($taxable, (string) $order->tax_amount, 2))
        ->and($order->payments()->sole()->amount)->toBe($order->grand_total)
        ->and($this->user->fresh()->shop_name)->toBe('New Shop');

    $log = $order->statusLogs()->latest('id')->first();

    expect($log->changed_by)->toBe($this->admin->id)
        ->and($log->note)->toContain($this->admin->name)
        ->and($log->note)->toContain('customer phone')
        ->and($log->note)->toContain('delivery charges');
});

it('lets a manager correct details', function (): void {
    $this->admin->update(['role' => AdminRole::Manager]);

    $updated = app(OrderService::class)->correctDetails($this->order, ['city' => 'Kasur'], $this->admin);

    expect($updated->city)->toBe('Kasur');
});

it('refuses other staff roles', function (): void {
    $this->admin->update(['role' => AdminRole::SalesStaff]);

    expect(fn () => app(OrderService::class)->correctDetails($this->order, ['city' => 'Kasur'], $this->admin))
        ->toThrow(AuthorizationException::class);
});

it('logs nothing when nothing changed', function (): void {
    $logs = $this->order->statusLogs()->count();

    app(OrderService::class)->correctDetails($this->order, ['city' => 'Lahore'], $this->admin);

    expect($this->order->statusLogs()->count())->toBe($logs);
});

it('locks delivery charges on closed or online paid orders', function (array $attributes): void {
    $this->order->update($attributes);

    expect(fn () => app(OrderService::class)->correctDetails(
        $this->order,
        ['delivery_charges' => '999.00'],
        $this->admin,
    ))->toThrow(BusinessException::class, 'Delivery charges can no longer be changed for this order.');
})->with([
    'delivered' => [['order_status' => OrderStatus::Delivered]],
    'cancelled' => [['order_status' => OrderStatus::Cancelled]],
    'paid online' => [[
        'payment_method' => PaymentMethod::Jazzcash,
        'payment_status' => OrderPaymentStatus::Paid,
    ]],
]);

/** A second product that is not on the order. */
function otherProduct(int $stock = 50): Product
{
    $product = Product::query()->active()->where('sku_code', '!=', 'NIDO-400G')->firstOrFail();
    $product->update(['stock_quantity' => $stock]);

    return $product->fresh();
}

it('changes quantity and price and keeps stock, totals and payment in step', function (): void {
    $item = $this->order->items()->sole();
    $item->product->update(['stock_quantity' => 10]);

    $order = app(OrderService::class)->updateItem($this->order, $item, 4, '100', $this->admin);

    expect($item->product->fresh()->stock_quantity)->toBe(7)
        ->and($item->fresh()->total_price)->toBe('400.00')
        ->and($order->subtotal)->toBe('400.00')
        ->and($order->grand_total)->toBe(bcadd(
            bcadd('400.00', (string) $order->delivery_charges, 2),
            (string) $order->tax_amount,
            2,
        ));

    if ($order->payment_status === OrderPaymentStatus::CodPending) {
        expect($order->payments()->sole()->amount)->toBe($order->grand_total);
    }

    app(OrderService::class)->updateItem($order, $item, 2, '100', $this->admin);

    expect($item->product->fresh()->stock_quantity)->toBe(9)
        ->and($order->statusLogs()->latest('id')->first()->note)->toContain('quantity 4 to 2');
});

it('keeps a corrected delivery charge and the original tax rate after an item edit', function (): void {
    // A rate the current settings do not use, as if they changed after checkout.
    $this->order->update(['tax_percent' => '5.00']);
    app(OrderService::class)->correctDetails($this->order, ['delivery_charges' => '250.00'], $this->admin);

    $item = $this->order->items()->sole();
    $item->product->update(['stock_quantity' => 10]);

    $order = app(OrderService::class)->updateItem($this->order, $item, 4, '100', $this->admin);

    expect($order->delivery_charges)->toBe('250.00')
        ->and($order->tax_percent)->toEqual('5.00')
        ->and($order->tax_amount)->toBe('32.50')
        ->and($order->grand_total)->toBe('682.50');
});

it('keeps the order charges, discount and tax rate when an item is out of stock', function (): void {
    $this->order->update(['tax_percent' => '5.00', 'discount_amount' => '50.00']);
    app(OrderService::class)->correctDetails($this->order, ['delivery_charges' => '250.00'], $this->admin);

    $item = $this->order->items()->sole();
    $item->product->update(['stock_quantity' => 10]);
    app(OrderService::class)->updateItem($this->order, $item, 4, '100', $this->admin);

    $product = otherProduct();
    $added = app(OrderService::class)->addItem($this->order, $product->id, 1, $this->admin)
        ->items->firstWhere('product_id', $product->id);

    $order = app(OrderService::class)->markItemOutOfStock($this->order, $added, $this->admin);

    expect($order->subtotal)->toBe('400.00')
        ->and($order->delivery_charges)->toBe('250.00')
        ->and($order->tax_percent)->toEqual('5.00')
        ->and($order->tax_amount)->toBe('30.00')
        ->and($order->grand_total)->toBe('630.00');
});

it('adds an item at the shop price and removes it again', function (): void {
    $product = otherProduct(20);

    $order = app(OrderService::class)->addItem($this->order, $product->id, 3, $this->admin);
    $item = $order->items->firstWhere('product_id', $product->id);
    $price = app(OfferPricingService::class)->price($product, PriceAudience::Shop)['unit_price'];

    expect($item->unit_price)->toBe($price)
        ->and($product->fresh()->stock_quantity)->toBe(17);

    $order = app(OrderService::class)->removeItem($order, $item, $this->admin);

    expect($order->items)->toHaveCount(1)
        ->and($product->fresh()->stock_quantity)->toBe(20)
        ->and($order->statusLogs()->latest('id')->first()->note)->toContain('removed');
});

it('uses the customer price for a customer order', function (): void {
    Setting::query()->updateOrCreate(
        ['key' => 'shop_verification_required'],
        ['value' => '1', 'type' => 'boolean'],
    );
    $this->order->update(['account_type' => AccountType::Customer]);
    $product = otherProduct();
    $product->update(['customer_price' => bcadd((string) $product->regular_price, '75', 2)]);

    $order = app(OrderService::class)->addItem($this->order, $product->id, 1, $this->admin);
    $price = app(OfferPricingService::class)->price($product->fresh(), PriceAudience::Customer)['unit_price'];

    expect($order->items->firstWhere('product_id', $product->id)->unit_price)->toBe($price);
});

it('never lets stock go negative and changes nothing when it would', function (): void {
    $item = $this->order->items()->sole();
    $item->product->update(['stock_quantity' => 1]);
    $total = $this->order->fresh()->grand_total;

    expect(fn () => app(OrderService::class)->updateItem($this->order, $item, 3, '100', $this->admin))
        ->toThrow(BusinessException::class, 'Insufficient stock');

    expect($item->fresh()->quantity)->toBe(1)
        ->and($item->product->fresh()->stock_quantity)->toBe(1)
        ->and($this->order->fresh()->grand_total)->toBe($total);
});

it('keeps at least one item on the order', function (): void {
    expect(fn () => app(OrderService::class)->removeItem($this->order, $this->order->items()->sole(), $this->admin))
        ->toThrow(BusinessException::class, 'at least one item');
});

it('refuses item edits on closed or online paid orders', function (array $attributes): void {
    $this->order->update($attributes);

    expect(fn () => app(OrderService::class)->addItem($this->order, otherProduct()->id, 1, $this->admin))
        ->toThrow(BusinessException::class, 'can no longer be changed');
})->with([
    'delivered' => [['order_status' => OrderStatus::Delivered]],
    'cancelled' => [['order_status' => OrderStatus::Cancelled]],
    'paid online' => [[
        'payment_method' => PaymentMethod::Jazzcash,
        'payment_status' => OrderPaymentStatus::Paid,
    ]],
]);

it('refuses item edits by other staff roles', function (): void {
    $this->admin->update(['role' => AdminRole::SalesStaff]);

    expect(fn () => app(OrderService::class)->removeItem($this->order, $this->order->items()->sole(), $this->admin))
        ->toThrow(AuthorizationException::class);
});

it('edits an item from the order page', function (): void {
    $this->actingAs($this->admin, 'admin');
    $item = $this->order->items()->sole();
    $item->product->update(['stock_quantity' => 10]);

    Livewire::test(ItemsRelationManager::class, [
        'ownerRecord' => $this->order,
        'pageClass' => EditOrder::class,
    ])
        ->callTableAction('editItem', $item, ['quantity' => 2, 'unit_price' => 150])
        ->assertHasNoTableActionErrors();

    expect($item->fresh()->total_price)->toBe('300.00');
});
