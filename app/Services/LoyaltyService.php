<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\OrderStatus;
use App\Enums\PointTransactionType;
use App\Enums\RedemptionStatus;
use App\Enums\RedemptionType;
use App\Enums\ShopVerificationStatus;
use App\Exceptions\BusinessException;
use App\Models\Admin;
use App\Models\Order;
use App\Models\PointTransaction;
use App\Models\Product;
use App\Models\Reward;
use App\Models\RewardRedemption;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Loyalty points; the rules are in POINTS.md. */
class LoyaltyService
{
    /** Ledger types that make up what an order has earned. */
    public const EARNING_TYPES = [
        PointTransactionType::Earn,
        PointTransactionType::Bonus,
        PointTransactionType::Reversal,
    ];

    public function __construct(
        private readonly SettingsService $settingsService,
        private readonly InventoryService $inventoryService,
        private readonly NotificationService $notificationService,
    ) {}

    /** Only verified shops take part, whether or not shop verification is required. */
    public function isEligible(User $user): bool
    {
        return $user->account_type === AccountType::Shop
            && $user->shop_verification_status === ShopVerificationStatus::Verified;
    }

    /** A locking read also sees rows committed after this transaction began. */
    public function balance(User $user, bool $lock = false): int
    {
        return (int) PointTransaction::query()
            ->where('user_id', $user->id)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->sum('points');
    }

    /**
     * The app's points screen. Any shop sees its balance, verified or not, also while the program is off.
     *
     * @return array<string, mixed>
     */
    public function summary(User $user): array
    {
        $isShop = $user->account_type === AccountType::Shop;
        $eligible = $this->isEligible($user);
        $enabled = $isShop && $this->settingsService->pointsEnabled();
        $balance = $isShop ? $this->balance($user) : 0;
        $nextGift = $this->rewardsFor($user)->where('points', '>', $balance)->sortBy('points')->first();

        return [
            'enabled' => $enabled,
            'eligible' => $eligible,
            'reason' => match (true) {
                ! $isShop => 'not_a_shop',
                ! $eligible => 'shop_not_verified',
                ! $enabled => 'points_disabled',
                default => null,
            },
            'balance' => $balance,
            'min_redeem' => $this->settingsService->pointsMinRedeem(),
            'rupees_per_point' => $this->settingsService->pointsRupeesPerPoint(),
            'redeem_value' => $this->settingsService->pointsRedeemValue(),
            'next_gift' => $nextGift === null ? null : ['name' => $nextGift->name, 'points' => $nextGift->points],
        ];
    }

    /** A shop's own ledger, newest first; empty for everyone else. */
    public function history(User $user, int $perPage): LengthAwarePaginator
    {
        return PointTransaction::query()
            ->with('order:id,order_number')
            ->where('user_id', $user->id)
            ->when($user->account_type !== AccountType::Shop, fn ($query) => $query->whereRaw('1 = 0'))
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * Gifts this user can choose from, affordable or not.
     *
     * @return Collection<int, Reward>
     */
    public function rewardsFor(User $user): Collection
    {
        return $this->settingsService->pointsEnabled() && $this->isEligible($user)
            ? $this->availableRewards()
            : collect();
    }

    /** Once per new shop, before verification; it can be used after the shop is verified. */
    public function grantSignupBonus(User $user): void
    {
        $bonus = $this->settingsService->pointsSignupBonus();

        if (! $this->settingsService->pointsEnabled() || $user->account_type !== AccountType::Shop || $bonus < 1) {
            return;
        }

        PointTransaction::query()->create([
            'user_id' => $user->id,
            'order_id' => null,
            'points' => $bonus,
            'type' => PointTransactionType::Bonus,
            'note' => 'Signup bonus',
        ]);
    }

    /** A manual correction by an admin: a new ledger row, never an edit. */
    public function adjust(User $user, int $points, string $reason, Admin $admin): void
    {
        $reason = trim($reason);

        if ($user->account_type !== AccountType::Shop || $points === 0 || $reason === '') {
            $this->refuse('Points can only be adjusted on a shop, with a number and a reason.', 'points_adjust_invalid');
        }

        DB::transaction(function () use ($user, $points, $reason, $admin): void {
            User::query()->lockForUpdate()->findOrFail($user->id);

            PointTransaction::query()->create([
                'user_id' => $user->id,
                'points' => $points,
                'type' => PointTransactionType::Adjust,
                'note' => $reason,
                'admin_id' => $admin->id,
            ]);

            $this->notificationService->queuePointsNotice($user->id, 'points_adjusted', $points, reason: $reason);
        });
    }

    /**
     * What the checkout screen may offer for this items total.
     *
     * @return array{
     *     enabled: bool,
     *     eligible: bool,
     *     balance: int,
     *     min_redeem: int,
     *     max_discount_points: int,
     *     gifts: list<array{id: int, name: string, image_url: string|null, points: int, affordable: bool}>,
     *     will_earn: int
     * }
     */
    public function checkoutOptions(?User $user, string $subtotal, string $discount = '0.00'): array
    {
        $enabled = $this->settingsService->pointsEnabled();
        $eligible = $user !== null && $this->isEligible($user);
        $balance = $eligible ? $this->balance($user) : 0;
        $minRedeem = $this->settingsService->pointsMinRedeem();
        $open = $enabled && $eligible;
        $canRedeem = $open && $balance >= $minRedeem;

        $gifts = ! $open ? [] : $this->availableRewards()
            ->map(fn (Reward $reward): array => [
                'id' => $reward->id,
                'name' => $reward->name,
                'image_url' => $reward->image,
                'points' => $reward->points,
                'affordable' => $canRedeem && $balance >= $reward->points,
            ])
            ->values()
            ->all();

        return [
            'enabled' => $enabled,
            'eligible' => $eligible,
            'balance' => $balance,
            'min_redeem' => $minRedeem,
            'max_discount_points' => $canRedeem ? max(0, min($balance, $this->pointsCovering($subtotal, $this->settingsService->pointsRedeemValue()))) : 0,
            'gifts' => $gifts,
            'will_earn' => $open ? $this->pointsForValue(bcsub($subtotal, $discount, 2)) : 0,
        ];
    }

    /**
     * Checks a redeem request and works out its value on the server. Null means nothing to redeem.
     * With $lock the shop's row stays locked until the surrounding transaction ends.
     *
     * @param  array<string, mixed>  $input  redeem_type, redeem_points, reward_id
     * @return array{type: RedemptionType, points: int, discount: string, reward: Reward|null}|null
     */
    public function quote(?User $user, string $subtotal, array $input, bool $lock = false): ?array
    {
        $type = RedemptionType::tryFrom((string) ($input['redeem_type'] ?? 'none'));

        if ($type === null) {
            return null;
        }

        if ($user !== null && $lock) {
            $user = User::query()->lockForUpdate()->find($user->id);
        }

        if (! $this->settingsService->pointsEnabled()) {
            $this->refuse('Points are not available right now.', 'points_disabled');
        }

        if ($user === null || ! $this->isEligible($user)) {
            $this->refuse('Only verified shops can use points.', 'points_not_eligible', Response::HTTP_FORBIDDEN);
        }

        $balance = $this->balance($user, $lock);
        $minRedeem = $this->settingsService->pointsMinRedeem();

        if ($balance < $minRedeem) {
            $this->refuse("You need at least {$minRedeem} points to redeem.", 'points_below_minimum');
        }

        $reward = null;
        $discount = '0.00';

        if ($type === RedemptionType::Discount) {
            $points = (int) ($input['redeem_points'] ?? 0);
            $value = $this->settingsService->pointsRedeemValue();
            $maximum = $this->pointsCovering($subtotal, $value);

            if ($points < 1 || $points > $maximum) {
                $this->refuse("You can use at most {$maximum} points on this order.", 'points_over_limit');
            }

            $discount = bcmul((string) $points, (string) $value, 2);
        } else {
            $reward = Reward::query()->where('is_active', true)->find((int) ($input['reward_id'] ?? 0));

            if ($reward === null) {
                $this->refuse('This gift is not available.', 'reward_unavailable');
            }

            $points = $reward->points;

            if ($reward->product_id !== null) {
                $product = Product::query()
                    ->when($lock, fn ($query) => $query->lockForUpdate())
                    ->find($reward->product_id);

                if ($product === null || $product->stock_quantity < 1) {
                    $this->refuse('This gift is out of stock.', 'gift_out_of_stock');
                }
            }
        }

        if ($points > $balance) {
            $this->refuse('You do not have enough points.', 'points_insufficient');
        }

        return ['type' => $type, 'points' => $points, 'discount' => $discount, 'reward' => $reward];
    }

    /**
     * Spends a locked quote on the order just created. Call inside the order transaction.
     *
     * @param  array{type: RedemptionType, points: int, discount: string, reward: Reward|null}  $quote
     */
    public function redeem(Order $order, array $quote): void
    {
        $reward = $quote['reward'];

        if ($reward?->product !== null) {
            $this->inventoryService->decrementForOrder($reward->product, 1, $order->id);
        }

        RewardRedemption::query()->create([
            'user_id' => $order->user_id,
            'order_id' => $order->id,
            'reward_id' => $reward?->id,
            'product_id' => $reward?->product_id,
            'type' => $quote['type'],
            'points' => $quote['points'],
            'reward_name' => $reward?->name,
            'status' => RedemptionStatus::Reserved,
        ]);

        $this->record($order->user_id, $order, -$quote['points'], PointTransactionType::Redeem);
        $order->update(['points_redeemed' => $quote['points']]);
    }

    /** Gives back the points and gift stock of an undelivered order. Safe to call repeatedly. */
    public function returnForOrder(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            $query = RewardRedemption::query()
                ->where('order_id', $order->id)
                ->where('status', RedemptionStatus::Reserved);
            $userId = (clone $query)->value('user_id');

            if ($userId === null) {
                return;
            }

            User::withTrashed()->lockForUpdate()->find($userId);

            $returned = 0;

            foreach ($query->lockForUpdate()->get() as $redemption) {
                $product = $redemption->product_id === null ? null : Product::withTrashed()->find($redemption->product_id);

                if ($product !== null) {
                    $this->inventoryService->restoreForCancelledOrder($product, 1, $order->id);
                }

                $this->record($redemption->user_id, $order, $redemption->points, PointTransactionType::Return);
                $redemption->update(['status' => RedemptionStatus::Returned]);
                $returned += $redemption->points;
            }

            $this->notificationService->queuePointsNotice((int) $userId, 'points_returned', $returned, $order);
        });
    }

    /** A delivered order has handed over its reward; moving it back reserves it again. */
    public function syncRedemptionStatus(Order $order): void
    {
        $delivered = $order->order_status === OrderStatus::Delivered;

        RewardRedemption::query()
            ->where('order_id', $order->id)
            ->where('status', $delivered ? RedemptionStatus::Reserved : RedemptionStatus::Given)
            ->update(['status' => $delivered ? RedemptionStatus::Given : RedemptionStatus::Reserved]);
    }

    /**
     * Keeps a points discount within a reduced items total and returns the unused points.
     * Uses the rate the order was placed at, not today's setting.
     */
    public function capDiscount(Order $order, string $subtotal): void
    {
        $discount = (string) $order->discount_amount;
        $spent = (int) $order->points_redeemed;

        if ($spent < 1 || bccomp($discount, $subtotal, 2) <= 0) {
            return;
        }

        $redemption = RewardRedemption::query()
            ->where('order_id', $order->id)
            ->where('type', RedemptionType::Discount)
            ->where('status', RedemptionStatus::Reserved)
            ->lockForUpdate()
            ->first();

        if ($redemption === null) {
            return;
        }

        $value = bcdiv($discount, (string) $spent, 2);
        $points = max(0, (int) bcdiv($subtotal, $value, 0));

        User::withTrashed()->lockForUpdate()->find($redemption->user_id);
        $this->record($redemption->user_id, $order, $spent - $points, PointTransactionType::Return);
        $redemption->update(['points' => $points]);
        $this->notificationService->queuePointsNotice($redemption->user_id, 'points_returned', $spent - $points, $order);
        $order->update([
            'points_redeemed' => $points,
            'discount_amount' => bcmul((string) $points, $value, 2),
        ]);
    }

    /**
     * Brings the ledger in line with the order: a delivered order holds its points,
     * any other holds none. Safe to call repeatedly; only the difference is written.
     */
    public function syncOrderEarnings(Order $order, bool $deleting = false): void
    {
        DB::transaction(function () use ($order, $deleting): void {
            $rows = $this->earningRows($order->id);
            $userId = $rows->first()?->user_id ?? $order->user_id;

            if ($userId === null) {
                return;
            }

            // Serialises a shop's orders so the first order bonus cannot be given twice.
            $user = User::withTrashed()->lockForUpdate()->find($userId);
            $rows = $this->earningRows($order->id);
            $net = (int) $rows->sum('points');

            if ($deleting || $order->order_status !== OrderStatus::Delivered) {
                $this->record($userId, $order, -$net, PointTransactionType::Reversal);

                return;
            }

            // Switching the program off or revoking a shop does not take back points.
            if (! $this->settingsService->pointsEnabled()
                || $order->account_type !== AccountType::Shop
                || $user === null
                || $user->trashed()
                || ! $this->isEligible($user)) {
                return;
            }

            $earn = $this->pointsForAmount($order);
            $bonus = $this->bonusDue($order, $rows);
            $difference = $earn + $bonus - $net;

            if ($difference < 0) {
                $this->record($userId, $order, $difference, PointTransactionType::Reversal);

                return;
            }

            $earned = $difference;

            if ($net === 0 && $bonus > 0) {
                $this->record($userId, $order, $bonus, PointTransactionType::Bonus);
                $difference -= $bonus;
            }

            $this->record($userId, $order, $difference, PointTransactionType::Earn);
            $this->notificationService->queuePointsNotice($userId, 'points_earned', $earned, $order);
        });
    }

    /** Points this order currently holds from earning; zero once reversed. */
    public function earnedForOrder(Order $order): int
    {
        return (int) $this->earningRows($order->id)->sum('points');
    }

    /**
     * @return Collection<int, PointTransaction>
     */
    private function earningRows(int $orderId): Collection
    {
        return PointTransaction::query()
            ->where('order_id', $orderId)
            ->whereIn('type', self::EARNING_TYPES)
            ->orderBy('id')
            ->get();
    }

    private function pointsForAmount(Order $order): int
    {
        return $this->pointsForValue(bcsub((string) $order->subtotal, (string) $order->discount_amount, 2));
    }

    private function pointsForValue(string $amount): int
    {
        $rate = $this->settingsService->pointsRupeesPerPoint();

        if ($rate < 1 || bccomp($amount, '0', 2) <= 0) {
            return 0;
        }

        return (int) bcdiv($amount, (string) $rate, 0);
    }

    /**
     * @param  Collection<int, PointTransaction>  $rows  this order's earning rows
     */
    private function bonusDue(Order $order, Collection $rows): int
    {
        // Already held by this order: keep the amount that was given.
        $held = $this->heldBonus($rows);

        if ($held > 0) {
            return $held;
        }

        // An order that already holds points was decided when it was delivered.
        if ((int) $rows->sum('points') !== 0
            || bccomp((string) $order->subtotal, (string) $this->settingsService->pointsBonusMinOrder(), 2) < 0) {
            return 0;
        }

        // A locking read: a plain one can miss a bonus committed while waiting for the user lock.
        $heldElsewhere = PointTransaction::query()
            ->where('user_id', $order->user_id)
            ->whereIn('type', self::EARNING_TYPES)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->whereNotNull('order_id')
            ->groupBy('order_id')
            ->contains(fn (Collection $orderRows): bool => $this->heldBonus($orderRows) > 0);

        return $heldElsewhere ? 0 : max(0, $this->settingsService->pointsFirstOrderBonus());
    }

    /**
     * A reversal takes back everything, so only a bonus written after the last one counts.
     *
     * @param  Collection<int, PointTransaction>  $rows  one order's earning rows, oldest first
     */
    private function heldBonus(Collection $rows): int
    {
        $lastReversal = $rows->where('type', PointTransactionType::Reversal)->last()?->id ?? 0;

        return (int) $rows->where('type', PointTransactionType::Bonus)
            ->where('id', '>', $lastReversal)
            ->sum('points');
    }

    /**
     * Active rewards, leaving out those whose product is out of stock.
     *
     * @return Collection<int, Reward>
     */
    private function availableRewards(): Collection
    {
        return Reward::query()
            ->with('product')
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->filter(fn (Reward $reward): bool => $reward->product_id === null || (int) $reward->product?->stock_quantity > 0)
            ->toBase()
            ->values();
    }

    /** Whole points that fit inside an amount; the discount never exceeds the items total. */
    private function pointsCovering(string $subtotal, int $value): int
    {
        return $value < 1 ? 0 : (int) bcdiv($subtotal, (string) $value, 0);
    }

    private function refuse(string $message, string $code, int $status = Response::HTTP_UNPROCESSABLE_ENTITY): never
    {
        throw new BusinessException($message, $status, errorCode: $code);
    }

    private function record(int $userId, Order $order, int $points, PointTransactionType $type): void
    {
        if ($points === 0) {
            return;
        }

        PointTransaction::query()->create([
            'user_id' => $userId,
            'order_id' => $order->id,
            'points' => $points,
            'type' => $type,
            'note' => sprintf('Order %s', $order->order_number),
        ]);
    }
}
