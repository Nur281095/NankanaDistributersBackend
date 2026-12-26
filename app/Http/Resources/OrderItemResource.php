<?php

namespace App\Http\Resources;

use App\Models\OrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin OrderItem */
class OrderItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'product_name' => $this->product_name,
            'sku_code' => $this->sku_code,
            'unit' => $this->unit ?? $this->product?->unit,
            'quantity' => $this->quantity,
            'unit_price' => $this->unit_price,
            'original_unit_price' => $this->original_unit_price,
            'unit_savings' => $this->unit_savings,
            'offer_title' => $this->offer_title_snapshot,
            'total_price' => $this->total_price,
            'is_out_of_stock' => (bool) $this->is_out_of_stock,
            // Always expose current product image for mobile order UIs.
            'image' => $this->product?->image,
        ];
    }
}
