<?php

namespace App\Http\Resources;

use App\Models\Cart;
use App\Services\OfferPricingService;
use App\Services\OrderTotalsCalculator;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Cart */
class CartResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $lineTotals = [];

        if ($this->relationLoaded('items')) {
            foreach ($this->items as $item) {
                $lineTotals[] = [
                    'line_total' => bcmul($item->product ? app(OfferPricingService::class)->price($item->product)['unit_price'] : (string) $item->price, (string) $item->quantity, 2),
                ];
            }
        }

        $totals = app(OrderTotalsCalculator::class)->fromLineTotals($lineTotals);

        return [
            'id' => $this->id,
            'items' => CartItemResource::collection($this->whenLoaded('items')),
            'items_count' => $this->whenCounted('items'),
            'subtotal' => $totals['subtotal'],
            'delivery_charges' => $totals['delivery_charges'],
            'tax_percent' => $totals['tax_percent'],
            'tax_amount' => $totals['tax_amount'],
            'grand_total' => $totals['grand_total'],
            'free_delivery_applied' => $totals['free_delivery_applied'],
            'free_delivery_min_amount' => $totals['free_delivery_min_amount'],
        ];
    }
}
