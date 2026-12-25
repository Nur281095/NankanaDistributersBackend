<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'order_id',
    'product_id',
    'product_name',
    'sku_code',
    'unit',
    'quantity',
    'unit_price',
    'original_unit_price',
    'unit_savings',
    'offer_id_snapshot',
    'offer_title_snapshot',
    'total_price',
    'is_out_of_stock',
])]
class OrderItem extends Model
{
    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        // Keep image available for historical orders if a product is soft-deleted.
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price' => 'decimal:2',
            'original_unit_price' => 'decimal:2',
            'unit_savings' => 'decimal:2',
            'total_price' => 'decimal:2',
            'is_out_of_stock' => 'boolean',
        ];
    }
}
