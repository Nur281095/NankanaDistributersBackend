<?php

namespace App\Http\Resources;

use App\Enums\RedemptionType;
use App\Models\Order;
use App\Services\LoyaltyService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Order */
class OrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $canCancel = $this->cancellation_deadline !== null
            && now()->lessThanOrEqualTo($this->cancellation_deadline)
            && $this->order_status?->value === 'received';

        $this->resource->loadMissing(['pointTransactions', 'redemptions']);

        return [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'is_guest' => $this->is_guest,
            'customer_name' => $this->customer_name,
            'customer_phone' => $this->customer_phone,
            'customer_email' => $this->customer_email,
            'delivery_address' => $this->delivery_address,
            'city' => $this->city,
            'area' => $this->area,
            'subtotal' => $this->subtotal,
            'delivery_charges' => $this->delivery_charges,
            'discount_amount' => $this->discount_amount,
            'points_earned' => (int) $this->pointTransactions->whereIn('type', LoyaltyService::EARNING_TYPES)->sum('points'),
            'points_redeemed' => (int) $this->points_redeemed,
            'gift_name' => $this->redemptions->firstWhere('type', RedemptionType::Gift)?->reward_name,
            'tax_percent' => $this->tax_percent,
            'tax_amount' => $this->tax_amount,
            'grand_total' => $this->grand_total,
            'refund_due' => $this->refund_due,
            'payment_method' => $this->payment_method?->value,
            'payment_status' => $this->payment_status?->value,
            'order_status' => $this->order_status?->value,
            'notes' => $this->notes,
            'cancellation_deadline' => $this->cancellation_deadline?->toIso8601String(),
            'can_cancel' => $canCancel,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'delivered_at' => $this->delivered_at?->toIso8601String(),
            'expected_delivery_date' => $this->expected_delivery_date?->toDateString(),
            'created_at' => $this->created_at?->toIso8601String(),
            'items' => OrderItemResource::collection($this->whenLoaded('items')),
            'items_count' => $this->whenCounted('items'),
            'status_logs' => OrderStatusLogResource::collection($this->whenLoaded('statusLogs')),
        ];
    }
}
