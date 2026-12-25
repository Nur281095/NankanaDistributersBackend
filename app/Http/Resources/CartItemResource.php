<?php

namespace App\Http\Resources;

use App\Models\CartItem;
use App\Services\OfferPricingService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CartItem */
class CartItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $pricing = $this->product ? app(OfferPricingService::class)->price($this->product) : null;
        $price = $pricing['unit_price'] ?? (string) $this->price;
        $lineTotal = bcmul($price, (string) $this->quantity, 2);

        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'quantity' => $this->quantity,
            'price' => $price,
            'original_unit_price' => $pricing['regular_price'] ?? null,
            'unit_savings' => $pricing['unit_savings'] ?? null,
            'line_total' => $lineTotal,
            'product' => ProductResource::make($this->whenLoaded('product')),
        ];
    }
}
