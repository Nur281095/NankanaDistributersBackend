<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\OrderStatus;
use App\Enums\PointTransactionType;
use App\Enums\RedemptionStatus;
use App\Enums\RedemptionType;
use App\Models\Order;
use App\Models\PointTransaction;
use App\Models\RewardRedemption;
use Illuminate\Support\Carbon;

class LoyaltyReportService
{
    /**
     * Points by the date they were written to the ledger; money by the date orders were delivered.
     *
     * @return array{
     *     issued: int, redeemed: int, adjusted: int, outstanding: int,
     *     sales: float, discount: float, gift_cost: float,
     *     discount_percent: float, gift_cost_percent: float
     * }
     */
    public function summary(Carbon $start, Carbon $end): array
    {
        $byType = PointTransaction::query()
            ->whereBetween('created_at', [$start, $end])
            ->groupBy('type')
            ->selectRaw('type, SUM(points) as total')
            ->toBase()
            ->pluck('total', 'type');

        $sum = fn (PointTransactionType ...$types): int => (int) collect($types)
            ->sum(fn (PointTransactionType $type): int => (int) $byType->get($type->value, 0));

        $delivered = Order::query()
            ->where('account_type', AccountType::Shop)
            ->where('order_status', OrderStatus::Delivered)
            ->whereBetween('delivered_at', [$start, $end]);

        $sales = (float) (clone $delivered)->sum('subtotal');
        $discount = (float) (clone $delivered)->where('points_redeemed', '>', 0)->sum('discount_amount');

        // Gift cost uses the reward's current cost price.
        $giftCost = (float) RewardRedemption::query()
            ->join('rewards', 'rewards.id', '=', 'reward_redemptions.reward_id')
            ->where('reward_redemptions.type', RedemptionType::Gift)
            ->where('reward_redemptions.status', '!=', RedemptionStatus::Returned)
            ->whereIn('reward_redemptions.order_id', (clone $delivered)->select('id'))
            ->sum('rewards.cost_price');

        $percent = fn (float $amount): float => $sales > 0 ? round($amount / $sales * 100, 2) : 0.0;

        return [
            'issued' => $sum(PointTransactionType::Earn, PointTransactionType::Bonus, PointTransactionType::Reversal),
            'redeemed' => -$sum(PointTransactionType::Redeem, PointTransactionType::Return),
            'adjusted' => $sum(PointTransactionType::Adjust),
            // Everything still unspent at the end of the range, however old.
            'outstanding' => (int) PointTransaction::query()->where('created_at', '<=', $end)->sum('points'),
            'sales' => $sales,
            'discount' => $discount,
            'gift_cost' => $giftCost,
            'discount_percent' => $percent($discount),
            'gift_cost_percent' => $percent($giftCost),
        ];
    }
}
