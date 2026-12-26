<?php

use App\Enums\PaymentMethod;
use App\Filament\Resources\OrderResource\Pages\EditOrder;
use App\Models\Admin;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\OrderSlipBuilder;
use App\Services\SettingsService;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed([AdminSeeder::class, SettingsSeeder::class, DemoCatalogSeeder::class]);

    $this->user = User::factory()->create(['phone' => '03001112233']);
    $this->product = Product::query()->where('sku_code', 'NIDO-400G')->firstOrFail();
});

function atPakistanTime(string $time): void
{
    test()->travelTo(Carbon::parse($time, 'Asia/Karachi')->utc());
}

function orderPlacedAt(string $time): Order
{
    atPakistanTime($time);

    return Order::query()->findOrFail(placeCodOrder(test()->user, test()->product));
}

it('sets the date from the Pakistan cutoff', function (string $placedAt, string $expected): void {
    expect(orderPlacedAt($placedAt)->expected_delivery_date->toDateString())->toBe($expected);
})->with([
    '15:59' => ['2026-03-10 15:59:00', '2026-03-10'],
    '16:00' => ['2026-03-10 16:00:00', '2026-03-10'],
    '16:01' => ['2026-03-10 16:01:00', '2026-03-11'],
    'before midnight' => ['2026-03-10 23:59:00', '2026-03-11'],
    'after midnight, still the previous day in UTC' => ['2026-03-11 00:01:00', '2026-03-11'],
    'month end' => ['2026-01-31 16:01:00', '2026-02-01'],
    'year end' => ['2026-12-31 16:01:00', '2027-01-01'],
]);

it('follows the cutoff setting', function (): void {
    $setting = Setting::query()->where('key', 'delivery_cutoff_time')->firstOrFail();
    app(SettingsService::class)->updateValue($setting, '12:30');

    expect(orderPlacedAt('2026-03-10 12:31:00')->expected_delivery_date->toDateString())->toBe('2026-03-11')
        ->and(app(SettingsService::class)->publicSettings()['delivery_cutoff_time'])->toBe('12:30');
});

it('rejects a cutoff that is not HH:MM', function (string $value): void {
    $setting = Setting::query()->where('key', 'delivery_cutoff_time')->firstOrFail();

    expect(fn () => app(SettingsService::class)->updateValue($setting, $value))
        ->toThrow(ValidationException::class);
})->with(['4pm', '24:00', '16:60', '9:00', '']);

it('returns the date from the checkout summary and the order API', function (): void {
    atPakistanTime('2026-03-10 16:01:00');
    $headers = authApiHeaders($this->user);

    $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 1], $headers)
        ->assertCreated();

    $details = [
        'payment_method' => PaymentMethod::Cod->value,
        'name' => $this->user->name,
        'phone' => $this->user->phone,
        'address' => 'House 12, Model Town',
        'city' => 'Lahore',
    ];

    $this->postJson('/api/v1/checkout/summary', $details, $headers)
        ->assertOk()
        ->assertJsonPath('data.expected_delivery_date', '2026-03-11');

    $this->postJson('/api/v1/checkout/place-order', $details, $headers)
        ->assertCreated()
        ->assertJsonPath('data.expected_delivery_date', '2026-03-11');
});

it('lets an admin change the date and logs it', function (): void {
    $order = orderPlacedAt('2026-03-10 10:00:00');
    $admin = Admin::query()->where('email', 'admin@nankanadistributors.com')->firstOrFail();
    $this->actingAs($admin, 'admin');

    Livewire::test(EditOrder::class, ['record' => $order->id])
        ->fillForm(['expected_delivery_date' => '2026-03-12'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($order->fresh()->expected_delivery_date->toDateString())->toBe('2026-03-12')
        ->and($order->statusLogs()->latest('id')->first()->note)
        ->toContain('expected delivery date "2026-03-10" to "2026-03-12"');

    $logs = $order->statusLogs()->count();

    Livewire::test(EditOrder::class, ['record' => $order->id])->call('save')->assertHasNoFormErrors();

    expect($order->statusLogs()->count())->toBe($logs);
});

it('prints the date on the slip and leaves old orders empty', function (): void {
    $order = orderPlacedAt('2026-03-10 10:00:00');
    $builder = app(OrderSlipBuilder::class);

    expect($builder->build($order)['expected_delivery_date'])->toBe('10-03-2026');

    $order->update(['expected_delivery_date' => null]);

    expect($builder->build($order->fresh())['expected_delivery_date'])->toBeNull();

    $this->getJson("/api/v1/orders/{$order->id}", authApiHeaders($this->user))
        ->assertOk()
        ->assertJsonPath('data.expected_delivery_date', null);
});
