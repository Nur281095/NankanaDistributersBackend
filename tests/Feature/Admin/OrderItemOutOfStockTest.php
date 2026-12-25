<?php

use App\Enums\InventoryLogType;
use App\Enums\OrderPaymentStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Exceptions\BusinessException;
use App\Models\Admin;
use App\Models\AppNotification;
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
    $this->user = User::factory()->create(['phone' => '03001112233']);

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
});

it('marks one line out of stock and keeps the rest of the order open', function (): void {
    $pepsiLine = $this->order->items->firstWhere('product_id', $this->pepsi->id);

    $updated = app(OrderService::class)->markItemOutOfStock($this->order, $pepsiLine, $this->admin);

    expect($updated->order_status)->toBe(OrderStatus::Received)
        ->and($updated->subtotal)->toBe('799.00')
        ->and($updated->tax_amount)->toBe('4.00')
        ->and($updated->grand_total)->toBe('803.00')
        ->and($updated->refund_due)->toBe('0.00')
        ->and($this->pepsi->fresh()->stock_quantity)->toBe(0)
        ->and($this->nido->fresh()->stock_quantity)->toBe(119)
        ->and($updated->items->firstWhere('product_id', $this->pepsi->id)->is_out_of_stock)->toBeTrue()
        ->and($updated->items->firstWhere('product_id', $this->nido->id)->is_out_of_stock)->toBeFalse()
        ->and($updated->payments->first()->amount)->toBe('803.00')
        ->and($updated->statusLogs->last()->note)->toBe('Pepsi 1.5L is out of stock and will not be supplied.');

    expect(
        $this->pepsi->inventoryLogs()->where('type', InventoryLogType::OutOfStock)->exists()
    )->toBeTrue();
    expect(AppNotification::query()->where('user_id', $this->user->id)->exists())->toBeFalse();
});

it('closes the order when every line is out of stock', function (): void {
    $service = app(OrderService::class);
    $pepsiLine = $this->order->items->firstWhere('product_id', $this->pepsi->id);
    $nidoLine = $this->order->items->firstWhere('product_id', $this->nido->id);

    $afterPepsi = $service->markItemOutOfStock($this->order, $pepsiLine, $this->admin);
    $closed = $service->markItemOutOfStock(
        $afterPepsi,
        $afterPepsi->items->firstWhere('product_id', $this->nido->id),
        $this->admin,
    );

    expect($closed->order_status)->toBe(OrderStatus::OutOfStock)
        ->and($closed->grand_total)->toBe('0.00')
        ->and($closed->tax_amount)->toBe('0.00')
        ->and($this->nido->fresh()->stock_quantity)->toBe(0)
        ->and($closed->statusLogs->last()->note)->toBe('All remaining items are out of stock.');

    expect(AppNotification::query()->where('user_id', $this->user->id)->sole()->data['new_status'])
        ->toBe('out_of_stock');

    expect(fn () => $service->advanceOrderStatus(
        $closed,
        OrderStatus::Packed,
        $this->admin,
    ))->toThrow(BusinessException::class);

    expect($nidoLine)->not->toBeNull();
});

it('does not restore stock for a line already marked out of stock', function (): void {
    $service = app(OrderService::class);
    $pepsiLine = $this->order->items->firstWhere('product_id', $this->pepsi->id);

    $service->markItemOutOfStock($this->order, $pepsiLine, $this->admin);

    $cancelled = $service->cancelOrderByAdmin(
        $this->order->fresh(),
        $this->admin,
        'Customer no longer wants the remaining items.',
    );

    expect($cancelled->order_status)->toBe(OrderStatus::Cancelled)
        ->and($this->pepsi->fresh()->stock_quantity)->toBe(0)
        ->and($this->nido->fresh()->stock_quantity)->toBe(120);
});

it('records refund due when an already paid order loses a line', function (): void {
    $this->order->update(['payment_status' => OrderPaymentStatus::Paid]);
    $this->order->payments()->update([
        'payment_status' => PaymentStatus::Paid,
        'amount' => $this->order->grand_total,
    ]);

    $paidAmount = $this->order->fresh()->grand_total;
    $pepsiLine = $this->order->items->firstWhere('product_id', $this->pepsi->id);

    $updated = app(OrderService::class)->markItemOutOfStock(
        $this->order->fresh(),
        $pepsiLine,
        $this->admin,
    );

    expect($updated->payment_status)->toBe(OrderPaymentStatus::Paid)
        ->and($updated->payments->first()->amount)->toBe($paidAmount)
        ->and($updated->refund_due)->toBe('221.10')
        ->and($updated->grand_total)->toBe('803.00');
});

it('rejects a second mark and a mark on a delivered order', function (): void {
    $service = app(OrderService::class);
    $pepsiLine = $this->order->items->firstWhere('product_id', $this->pepsi->id);
    $updated = $service->markItemOutOfStock($this->order, $pepsiLine, $this->admin);
    $marked = $updated->items->firstWhere('product_id', $this->pepsi->id);

    expect(fn () => $service->markItemOutOfStock($updated, $marked, $this->admin))
        ->toThrow(BusinessException::class, 'This item is already out of stock.');

    $deliveredOrderId = placeCodOrder($this->user, $this->nido->fresh(), 1);
    $delivered = Order::query()->with('items')->findOrFail($deliveredOrderId);
    $service->advanceOrderStatus($delivered, OrderStatus::Packed, $this->admin);
    $service->advanceOrderStatus($delivered->fresh(), OrderStatus::OnWay, $this->admin);
    $service->advanceOrderStatus($delivered->fresh(), OrderStatus::Delivered, $this->admin);

    expect(fn () => $service->markItemOutOfStock(
        $delivered->fresh(),
        $delivered->items->first(),
        $this->admin,
    ))->toThrow(BusinessException::class, 'This order can no longer be changed.');
});

it('counts other open orders that still include the product', function (): void {
    $otherUser = User::factory()->create(['phone' => '03004445566']);

    app(OrderService::class)->createOrder(
        user: $otherUser,
        guestCustomerId: null,
        delivery: [
            'name' => $otherUser->name,
            'phone' => $otherUser->phone,
            'address' => 'House 4',
            'city' => 'Lahore',
        ],
        lines: [[
            'product_id' => $this->pepsi->id,
            'product_name' => $this->pepsi->name,
            'sku_code' => $this->pepsi->sku_code,
            'quantity' => 1,
            'unit_price' => '220.00',
            'line_total' => '220.00',
        ]],
        subtotal: '220.00',
        deliveryCharges: '0.00',
        taxPercent: '0.50',
        taxAmount: '1.10',
        grandTotal: '221.10',
        paymentMethod: PaymentMethod::Cod,
    );

    expect(app(OrderService::class)->otherOpenOrdersForProduct($this->pepsi->id, $this->order->id))
        ->toBe(1);
});
