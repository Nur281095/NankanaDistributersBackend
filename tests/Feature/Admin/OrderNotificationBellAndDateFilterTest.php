<?php

use App\Enums\NotificationType;
use App\Enums\OrderStatus;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Livewire\AdminNotificationBell;
use App\Models\Admin;
use App\Models\AppNotification;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SettingsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([
        AdminSeeder::class,
        SettingsSeeder::class,
        DemoCatalogSeeder::class,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->admin = Admin::query()->where('email', 'admin@nankanadistributors.com')->firstOrFail();
    $this->actingAs($this->admin, 'admin');
});

it('shows only the signed-in admin notifications and marks them all read', function (): void {
    $otherAdmin = Admin::query()->create([
        'name' => 'Other Admin',
        'email' => 'other-admin@example.test',
        'password' => 'password',
        'role' => $this->admin->role,
        'status' => $this->admin->status,
    ]);

    $ownNotification = AppNotification::query()->create([
        'admin_id' => $this->admin->id,
        'title' => 'New order ORD-000101',
        'message' => 'Customer placed an order.',
        'type' => NotificationType::Order,
        'reference_type' => 'order',
        'reference_id' => 101,
    ]);
    $otherNotification = AppNotification::query()->create([
        'admin_id' => $otherAdmin->id,
        'title' => 'Private notification',
        'message' => 'This must not appear for the first admin.',
        'type' => NotificationType::Order,
    ]);

    Livewire::test(AdminNotificationBell::class)
        ->assertSeeHtml('data-unread-count="1"')
        ->assertSee($ownNotification->title)
        ->assertDontSee($otherNotification->title)
        ->call('markAllAsRead')
        ->assertSeeHtml('data-unread-count="0"')
        ->assertSee('0 unread');

    expect($ownNotification->fresh()->is_read)->toBeTrue();
    expect($otherNotification->fresh()->is_read)->toBeFalse();
});

it('announces notifications created while the admin panel is open', function (): void {
    $component = Livewire::test(AdminNotificationBell::class)
        ->assertSeeHtml('wire:poll.10s.keep-alive="checkForNewNotifications"')
        ->assertSeeHtml('data-unread-count="0"');

    $notification = AppNotification::query()->create([
        'admin_id' => $this->admin->id,
        'title' => 'New order ORD-000102',
        'message' => 'A new order needs review.',
        'type' => NotificationType::Order,
        'reference_type' => 'order',
        'reference_id' => 102,
    ]);

    $component
        ->call('checkForNewNotifications')
        ->assertDispatched('admin-notification-received', notificationId: $notification->id)
        ->assertSet('lastKnownNotificationId', $notification->id)
        ->assertSeeHtml('data-unread-count="1"');

    $notification->update(['is_read' => true]);

    $component->call('checkForNewNotifications')
        ->assertSeeHtml('data-unread-count="0"');
});

it('defaults orders to today in Pakistan and can show multiple selected dates', function (): void {
    $user = User::factory()->create();
    $product = Product::query()->firstOrFail();
    $todayOrderId = placeCodOrder($user, $product);
    $previousOrderId = placeCodOrder($user, $product);

    $today = now('Asia/Karachi')->startOfDay();
    $previousDate = $today->copy()->subDay();

    Order::query()->whereKey($todayOrderId)->update([
        'created_at' => $today->copy()->addHours(4)->utc(),
        'updated_at' => $today->copy()->addHours(4)->utc(),
    ]);
    Order::query()->whereKey($previousOrderId)->update([
        'created_at' => $previousDate->copy()->addHours(4)->utc(),
        'updated_at' => $previousDate->copy()->addHours(4)->utc(),
    ]);

    $todayOrder = Order::query()->findOrFail($todayOrderId);
    $previousOrder = Order::query()->findOrFail($previousOrderId);

    Livewire::test(ListOrders::class)
        ->assertSet('selectedDates', [$today->toDateString()])
        ->assertCanSeeTableRecords([$todayOrder])
        ->assertCanNotSeeTableRecords([$previousOrder])
        ->mountAction('selectOrderDates')
        ->assertSee('Select one or more dates')
        ->setActionData([
            'dates' => [$today->toDateString(), $previousDate->toDateString()],
        ])
        ->callMountedAction()
        ->assertSet('selectedDates', [$previousDate->toDateString(), $today->toDateString()])
        ->assertCanSeeTableRecords([$todayOrder, $previousOrder]);
});

it('filters orders by every status and can show all statuses again', function (): void {
    $user = User::factory()->create();
    $product = Product::query()->firstOrFail();
    $orders = collect(OrderStatus::cases())->mapWithKeys(function (OrderStatus $status) use ($user, $product): array {
        $order = Order::query()->findOrFail(placeCodOrder($user, $product));
        $order->update(['order_status' => $status]);

        return [$status->value => $order];
    });

    $component = Livewire::test(ListOrders::class)
        ->assertSee('All order statuses')
        ->assertSee('In Packing')
        ->assertSee('On the Way')
        ->assertCanSeeTableRecords($orders);

    foreach (OrderStatus::cases() as $status) {
        $component->filterTable('order_status', $status->value)
            ->assertCanSeeTableRecords([$orders[$status->value]])
            ->assertCanNotSeeTableRecords($orders->except($status->value));
    }

    $component->filterTable('order_status', null)
        ->assertCanSeeTableRecords($orders);
});

it('restores the selected dates when the admin returns to the order list', function (): void {
    $previousDate = now('Asia/Karachi')->subDay()->toDateString();

    Livewire::test(ListOrders::class)
        ->callAction('selectOrderDates', data: ['dates' => [$previousDate]])
        ->assertSet('selectedDates', [$previousDate]);

    Livewire::test(ListOrders::class)
        ->assertSet('selectedDates', [$previousDate]);
});

it('prefers the dates in the URL over the remembered dates', function (): void {
    $previousDate = now('Asia/Karachi')->subDay()->toDateString();
    $olderDate = now('Asia/Karachi')->subDays(2)->toDateString();

    Livewire::test(ListOrders::class)
        ->callAction('selectOrderDates', data: ['dates' => [$previousDate]]);

    Livewire::withQueryParams(['dates' => [$olderDate]])
        ->test(ListOrders::class)
        ->assertSet('selectedDates', [$olderDate]);
});

it('forgets the remembered dates when today is chosen so a new day shows that day', function (string $method): void {
    $previousDate = now('Asia/Karachi')->subDay()->toDateString();

    $component = Livewire::test(ListOrders::class)
        ->callAction('selectOrderDates', data: ['dates' => [$previousDate]]);

    if ($method === 'button') {
        $component->callAction('showToday');
    } else {
        $component->callAction('selectOrderDates', data: ['dates' => [now('Asia/Karachi')->toDateString()]]);
    }

    $this->travel(1)->days();

    Livewire::test(ListOrders::class)
        ->assertSet('selectedDates', [now('Asia/Karachi')->toDateString()]);
})->with(['button', 'picker']);
