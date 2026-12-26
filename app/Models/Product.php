<?php

namespace App\Models;

use App\Enums\CatalogStatus;
use App\Enums\OfferTargetType;
use App\Models\Concerns\CleansOfferTargets;
use App\Models\Concerns\CleansPublicMedia;
use App\Services\LowStockAlertService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'company_id',
    'brand_id',
    'name',
    'slug',
    'sku_code',
    'description',
    'image',
    'regular_price',
    'sale_price',
    'is_on_sale',
    'purchase_price',
    'stock_quantity',
    'low_stock_threshold',
    'unit',
    'items_per_carton',
    'pack_label',
    'status',
    'is_featured',
    'is_new_arrival',
    'is_suggested',
    'sort_order',
])]
class Product extends Model
{
    use CleansOfferTargets;
    use CleansPublicMedia;
    use HasFactory;
    use SoftDeletes;

    protected static function booted(): void
    {
        static::saving(function (Product $product): void {
            if (! $product->is_on_sale) {
                $product->sale_price = null;
            }

            if (blank($product->items_per_carton)) {
                $product->items_per_carton = null;
                $product->pack_label = null;

                return;
            }

            if (blank($product->pack_label)) {
                $product->pack_label = 'Carton';
            }
        });

        static::updated(function (Product $product): void {
            if (! $product->wasChanged(['stock_quantity', 'low_stock_threshold'])) {
                return;
            }

            app(LowStockAlertService::class)->checkIfEnteredLowStock(
                product: $product,
                previousQuantity: (int) $product->getOriginal('stock_quantity'),
                previousThreshold: (int) $product->getOriginal('low_stock_threshold'),
            );
        });

        static::forceDeleting(function (Product $product): void {
            $product->images()->get()->each->delete();
        });
    }

    /**
     * @return list<string>
     */
    protected function publicMediaAttributes(): array
    {
        return ['image'];
    }

    protected function offerTargetType(): OfferTargetType
    {
        return OfferTargetType::Product;
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Brand, $this>
     */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /**
     * @return HasMany<ProductImage, $this>
     */
    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class);
    }

    /**
     * @return HasMany<InventoryLog, $this>
     */
    public function inventoryLogs(): HasMany
    {
        return $this->hasMany(InventoryLog::class);
    }

    /**
     * @return HasMany<CartItem, $this>
     */
    public function cartItems(): HasMany
    {
        return $this->hasMany(CartItem::class);
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopeLowStock(Builder $query): Builder
    {
        return $query->whereColumn('stock_quantity', '<=', 'low_stock_threshold');
    }

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', CatalogStatus::Active);
    }

    /**
     * Products may belong to more than one merchandising collection at once.
     * Keep these scopes independent so enabling one flag never excludes another.
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopeNewArrival(Builder $query): Builder
    {
        return $query->where('is_new_arrival', true);
    }

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopeOnSale(Builder $query): Builder
    {
        return $query
            ->where('is_on_sale', true)
            ->whereNotNull('sale_price')
            ->whereColumn('sale_price', '<', 'regular_price');
    }

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopeFeatured(Builder $query): Builder
    {
        return $query->where('is_featured', true);
    }

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopeSuggested(Builder $query): Builder
    {
        return $query->where('is_suggested', true);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'regular_price' => 'decimal:2',
            'sale_price' => 'decimal:2',
            'purchase_price' => 'decimal:2',
            'stock_quantity' => 'integer',
            'low_stock_threshold' => 'integer',
            'items_per_carton' => 'integer',
            'sort_order' => 'integer',
            'is_on_sale' => 'boolean',
            'is_featured' => 'boolean',
            'is_new_arrival' => 'boolean',
            'is_suggested' => 'boolean',
            'status' => CatalogStatus::class,
        ];
    }

    public function isLowStock(): bool
    {
        return $this->stock_quantity <= $this->low_stock_threshold;
    }
}
