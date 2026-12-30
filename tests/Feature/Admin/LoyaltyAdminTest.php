<?php

use App\Enums\AdminRole;
use App\Enums\AdminStatus;
use App\Enums\OrderStatus;
use App\Enums\PointTransactionType;
use App\Filament\Pages\LoyaltyReport;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Filament\Resources\RewardResource;
use App\Filament\Resources\RewardResource\Pages\CreateReward;
use App\Filament\Resources\RewardResource\Pages\ListRewards;
use App\Filament\Resources\SettingResource\Pages\ManageSettings;
use App\Filament\Resources\UserResource\Pages\ViewUser;
use App\Filament\Resources\UserResource\RelationManagers\PointTransactionsRelationManager;
use App\Models\Admin;
use App\Models\Order;
use App\Models\PointTransaction;
use App\Models\Reward;
use App\Models\RewardRedemption;
use App\Models\Setting;
use App\Models\User;
use App\Services\LoyaltyReportService;
use App\Services\LoyaltyService;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

function loyaltyAdmin(AdminRole $role = AdminRole::Admin): Admin
{
    return Admin::query()->create([
        'name' => $role->value,
        'email' => 'loyalty-'.$role->value.'@example.com',
        'password' => 'password',
        'role' => $role,
        'status' => AdminStatus::Active,
    ]);
}

function loyaltyAccount(string $type = 'shop'): User
{
    $user = User::factory()->create();
    $user->forceFill(['account_type' => $type, 'shop_verification_status' => 'verified'])->save();

    return $user;
}

function loyaltyReward(array $attributes = []): Reward
{
    return Reward::query()->create(['name' => 'Kettle', 'points' => 100, 'cost_price' => 80, ...$attributes]);
}

function loyaltyDelivered(User $user, array $attributes = []): Order
{
    return Order::query()->create([
        'order_number' => 'ORD-'.fake()->unique()->numerify('######'),
        'user_id' => $user->id,
        'customer_name' => 'Ali',
        'customer_phone' => '03009998877',
        'delivery_address' => 'Main Bazaar',
        'account_type' => $user->account_type,
        'subtotal' => '1000',
        'delivery_charges' => '0',
        'discount_amount' => '0',
        'tax_amount' => '0',
        'grand_total' => '1000',
        'payment_method' => 'cod',
        'payment_status' => 'cod_pending',
        'order_status' => OrderStatus::Delivered,
        'delivered_at' => now(),
        ...$attributes,
    ]);
}

function loyaltyRedemption(Order $order, Reward $reward): RewardRedemption
{
    return RewardRedemption::query()->create([
        'user_id' => $order->user_id,
        'order_id' => $order->id,
        'reward_id' => $reward->id,
        'type' => 'gift',
        'points' => $reward->points,
        'reward_name' => $reward->name,
        'status' => 'given',
    ]);
}

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

describe('rewards', function (): void {
    beforeEach(fn () => $this->actingAs(loyaltyAdmin(), 'admin'));

    it('creates a reward with an image', function (): void {
        Storage::fake('public');

        Livewire::test(CreateReward::class)
            ->fillForm(['name' => 'Kettle', 'points' => 100, 'cost_price' => 80, 'image' => UploadedFile::fake()->image('kettle.png')])
            ->call('create')
            ->assertHasNoFormErrors();

        Storage::disk('public')->assertExists(Reward::query()->sole()->image);
    });

    it('rejects zero points', function (): void {
        Livewire::test(CreateReward::class)
            ->fillForm(['name' => 'Kettle', 'points' => 0, 'cost_price' => 80])
            ->call('create')
            ->assertHasFormErrors(['points']);
    });

    it('warns when the cost is above the points value', function (): void {
        expect(RewardResource::costWarning(100, 101))->not->toBeNull()
            ->and(RewardResource::costWarning(100, 100))->toBeNull();

        Livewire::test(CreateReward::class)
            ->fillForm(['points' => 100, 'cost_price' => 500])
            ->assertSee('more than these points are worth');
    });

    it('deletes only rewards that were never redeemed', function (): void {
        $unused = loyaltyReward();
        $used = loyaltyReward(['name' => 'Fan']);
        loyaltyRedemption(loyaltyDelivered(loyaltyAccount()), $used);

        Livewire::test(ListRewards::class)
            ->assertTableActionHidden('delete', $used)
            ->callTableAction('delete', $unused);

        expect(Reward::query()->pluck('id')->all())->toBe([$used->id]);
    });
});

describe('settings', function (): void {
    beforeEach(fn () => $this->actingAs(loyaltyAdmin(), 'admin'));

    it('accepts only positive whole numbers', function (mixed $value, bool $valid): void {
        $setting = Setting::query()->where('key', 'points_rupees_per_point')->firstOrFail();

        $page = Livewire::test(ManageSettings::class)
            ->fillForm(['points_rupees_per_point' => $value])
            ->callAction('save');

        $valid ? $page->assertHasNoFormErrors() : $page->assertHasFormErrors(['points_rupees_per_point']);
        expect($setting->refresh()->value)->toBe($valid ? (string) $value : '100');
    })->with([[50, true], [0, false], [-5, false], [1.5, false]]);
});

describe('customer points', function (): void {
    it('shows the balance and history for shops', function (): void {
        $this->actingAs(loyaltyAdmin(), 'admin');
        $shop = loyaltyAccount();

        Livewire::test(ViewUser::class, ['record' => $shop->getRouteKey()])
            ->assertSee('Loyalty points')
            ->assertActionVisible('adjustPoints');

        expect(PointTransactionsRelationManager::canViewForRecord($shop, ViewUser::class))->toBeTrue();
    });

    it('shows no points section for customers', function (): void {
        $this->actingAs(loyaltyAdmin(), 'admin');
        $customer = loyaltyAccount('customer');

        Livewire::test(ViewUser::class, ['record' => $customer->getRouteKey()])
            ->assertDontSee('Loyalty points')
            ->assertActionHidden('adjustPoints');

        expect(PointTransactionsRelationManager::canViewForRecord($customer, ViewUser::class))->toBeFalse();
    });

    it('records an adjustment with its admin and reason', function (AdminRole $role): void {
        $admin = loyaltyAdmin($role);
        $this->actingAs($admin, 'admin');
        $shop = loyaltyAccount();

        Livewire::test(ViewUser::class, ['record' => $shop->getRouteKey()])
            ->callAction('adjustPoints', ['points' => -25, 'reason' => 'Damaged goods'])
            ->assertHasNoActionErrors();

        $row = PointTransaction::query()->sole();
        expect([$row->points, $row->type, $row->note, $row->admin_id])
            ->toBe([-25, PointTransactionType::Adjust, 'Damaged goods', $admin->id])
            ->and(app(LoyaltyService::class)->balance($shop))->toBe(-25);
    })->with([AdminRole::Admin, AdminRole::Manager]);

    it('requires a number and a reason', function (): void {
        $this->actingAs(loyaltyAdmin(), 'admin');

        Livewire::test(ViewUser::class, ['record' => loyaltyAccount()->getRouteKey()])
            ->callAction('adjustPoints', ['points' => 0, 'reason' => ''])
            ->assertHasActionErrors(['points', 'reason']);

        expect(PointTransaction::query()->count())->toBe(0);
    });

    it('hides adjusting from other roles', function (AdminRole $role): void {
        $this->actingAs(loyaltyAdmin($role), 'admin');

        Livewire::test(ViewUser::class, ['record' => loyaltyAccount()->getRouteKey()])
            ->assertActionHidden('adjustPoints');
    })->with([AdminRole::InventoryStaff, AdminRole::DeliveryStaff, AdminRole::SalesStaff]);
});

describe('orders', function (): void {
    beforeEach(fn () => $this->actingAs(loyaltyAdmin(), 'admin'));

    it('shows points and gift on shop orders', function (): void {
        $order = loyaltyDelivered(loyaltyAccount(), ['points_redeemed' => 100]);
        loyaltyRedemption($order, loyaltyReward());

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee('Points earned')
            ->assertSee('Points redeemed')
            ->assertSee('Kettle');
    });

    it('shows no points section on customer orders', function (): void {
        $order = loyaltyDelivered(loyaltyAccount('customer'));

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertDontSee('Loyalty points')
            ->assertDontSee('Points earned');
    });
});

describe('report', function (): void {
    it('totals points and costs for delivered shop orders in the range', function (): void {
        $shop = loyaltyAccount();
        $order = loyaltyDelivered($shop, ['points_redeemed' => 50, 'discount_amount' => '50']);
        loyaltyRedemption($order, loyaltyReward());
        loyaltyDelivered($shop, ['delivered_at' => now()->subMonths(3)]);
        loyaltyDelivered(loyaltyAccount('customer'));

        foreach ([['earn', 200], ['redeem', -150], ['return', 20], ['adjust', 5]] as [$type, $points]) {
            PointTransaction::query()->create(['user_id' => $shop->id, 'type' => $type, 'points' => $points]);
        }

        expect(app(LoyaltyReportService::class)->summary(now()->startOfDay(), now()->endOfDay()))->toBe([
            'issued' => 200,
            'redeemed' => 130,
            'adjusted' => 5,
            'outstanding' => 75,
            'sales' => 1000.0,
            'discount' => 50.0,
            'gift_cost' => 80.0,
            'discount_percent' => 5.0,
            'gift_cost_percent' => 8.0,
        ]);
    });

    it('is open to the admin role', function (): void {
        $this->actingAs(loyaltyAdmin(), 'admin');

        Livewire::test(LoyaltyReport::class)->assertOk()->assertSee('Outstanding at end date');
    });

    it('is closed to every other role', function (AdminRole $role): void {
        $this->actingAs(loyaltyAdmin($role), 'admin');

        $this->get(LoyaltyReport::getUrl())->assertForbidden();
    })->with([AdminRole::Manager, AdminRole::InventoryStaff, AdminRole::DeliveryStaff, AdminRole::SalesStaff]);
});
