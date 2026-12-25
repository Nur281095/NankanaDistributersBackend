<?php

namespace App\Http\Resources;

use App\Models\Product;
use App\Services\OfferPricingService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Product */
class ProductResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $pricing = app(OfferPricingService::class)->price($this->resource);

        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'brand_id' => $this->brand_id,
            'name' => $this->name,
            'slug' => $this->slug,
            'sku_code' => $this->sku_code,
            'sort_order' => $this->sort_order,
            'image' => $this->image,
            'regular_price' => $pricing['regular_price'],
            'sale_price' => bccomp($pricing['unit_savings'], '0', 2) > 0 ? $pricing['unit_price'] : null,
            'is_on_sale' => bccomp($pricing['unit_savings'], '0', 2) > 0,
            'unit_savings' => $pricing['unit_savings'],
            'offer_id' => $pricing['offer_id'],
            'offer_title' => $pricing['offer_title'],
            'stock_quantity' => $this->stock_quantity,
            'in_stock' => $this->stock_quantity > 0,
            'unit' => $this->unit,
            'items_per_carton' => $this->items_per_carton,
            'pack_label' => $this->pack_label,
            'status' => $this->status?->value,
            'is_featured' => $this->is_featured,
            'is_new_arrival' => $this->is_new_arrival,
            'is_suggested' => $this->is_suggested,
            'brand' => BrandResource::make($this->whenLoaded('brand')),
            'company' => CompanyResource::make($this->whenLoaded('company')),
            'images' => ProductImageResource::collection($this->whenLoaded('images')),
        ];
    }
}
