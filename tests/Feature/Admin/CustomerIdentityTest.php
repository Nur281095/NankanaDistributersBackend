<?php

use App\Enums\AdminStatus;
use App\Enums\NotificationType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Filament\Resources\AppNotificationResource;
use App\Filament\Resources\GuestCustomerResource;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Filament\Resources\PaymentResource;
use App\Filament\Resources\UserResource;
use App\Models\Admin;
use App\Models\AppNotification;
use App\Models\GuestCustomer;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SettingsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(AdminSeeder::class);
    $this->admin = Admin::query()->firstOrFail();
});

it('shows the same customer photo and stacked details on admin lists and records', function (): void {
    $this->seed([SettingsSeeder::class, DemoCatalogSeeder::class]);
    $customer = User::factory()->create([
        'name' => 'Ayesha Noor',
        'phone' => '03001000001',
        'area' => 'guru-bazar',
        'shop_name' => 'Noor & Sons',
    ]);
    $customer->forceFill(['profile_photo_path' => "profile-photos/{$customer->id}/profile.png"])->save();
    $product = Product::query()->where('sku_code', 'NIDO-400G')->firstOrFail();
    $order = Order::query()->findOrFail(placeCodOrder($customer, $product, 2));
    $order->update(['customer_name' => 'Checkout Contact', 'area' => 'Delivery area on order']);
    $payment = $order->payments()->create([
        'payment_method' => PaymentMethod::Cod,
        'payment_status' => PaymentStatus::Pending,
        'amount' => 100,
        'currency' => 'PKR',
    ]);
    $notification = AppNotification::query()->create([
        'user_id' => $customer->id,
        'type' => NotificationType::Order,
        'title' => 'Order update',
        'message' => 'Your order was updated.',
    ]);
    $this->actingAs($this->admin, 'admin');
    $photoUrl = route('filament.admin.customers.photo', [$customer, 'profile.png']);

    foreach ([
        UserResource::class => $customer,
        OrderResource::class => $order,
        PaymentResource::class => $payment,
        AppNotificationResource::class => $notification,
    ] as $resource => $record) {
        $this->get($resource::getUrl(panel: 'admin'))
            ->assertOk()->assertSeeInOrder([$photoUrl, 'Ayesha Noor', 'Noor & Sons', 'Guru Bazar']);
        $this->get($resource::getUrl('view', ['record' => $record], panel: 'admin'))
            ->assertOk()->assertSeeInOrder([$photoUrl, 'Ayesha Noor', 'Noor & Sons', 'Guru Bazar']);
    }

    $this->get(OrderResource::getUrl('view', ['record' => $order], panel: 'admin'))
        ->assertSee('Checkout Contact')->assertSee('Delivery area on order');

    $this->get(UserResource::getUrl('edit', ['record' => $customer], panel: 'admin'))
        ->assertOk()->assertSeeInOrder([$photoUrl, 'Ayesha Noor', 'Noor & Sons', 'Guru Bazar']);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Livewire::test(ListOrders::class)->searchTable('Noor')->assertCanSeeTableRecords([$order]);
    expect(Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])->instance()->getHeading())
        ->toBe('Noor & Sons — Ayesha Noor');

    $guest = GuestCustomer::query()->create([
        'name' => 'Guest Buyer',
        'phone' => '03001000002',
        'city' => 'Nankana Sahib',
        'address' => 'Guest address',
    ]);
    $order->update(['user_id' => null, 'is_guest' => true, 'guest_customer_id' => $guest->id]);
    expect(Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])->instance()->getHeading())
        ->toBe('Checkout Contact');
    $this->get(OrderResource::getUrl('view', ['record' => $order], panel: 'admin'))
        ->assertOk()->assertSee('Checkout Contact')->assertDontSee($photoUrl);
    $this->get(GuestCustomerResource::getUrl('view', ['record' => $guest], panel: 'admin'))
        ->assertOk()->assertSee('Guest Buyer')->assertSee('Not converted');
});

it('serves customer photos privately to active admin sessions', function (): void {
    $disk = Storage::fake('local');
    $customer = User::factory()->create();
    $path = "profile-photos/{$customer->id}/profile.png";
    $photo = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+cXJ0AAAAASUVORK5CYII=');
    $disk->put($path, $photo);
    $customer->forceFill(['profile_photo_path' => $path])->save();
    $url = route('filament.admin.customers.photo', [$customer, 'profile.png']);

    $this->actingAs($customer, 'web')->get($url)->assertRedirect(route('filament.admin.auth.login'));
    $this->actingAs($this->admin, 'admin');
    $response = $this->get($url)->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('Cache-Control', 'no-store, private');
    expect($response->streamedContent())->toBe($photo);

    $this->get(route('filament.admin.customers.photo', [$customer, 'previous.png']))->assertNotFound();
    $disk->delete($path);
    $this->get($url)->assertNotFound();

    $this->admin->update(['status' => AdminStatus::Inactive]);
    $this->get($url)->assertForbidden();
});
