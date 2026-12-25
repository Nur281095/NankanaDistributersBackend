<?php

namespace App\Models;

use App\Enums\CatalogStatus;
use App\Enums\DiscountType;
use App\Enums\PriceAudience;
use App\Models\Concerns\CleansPublicMedia;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'title',
    'description',
    'image',
    'discount_type',
    'discount_value',
    'start_date',
    'end_date',
    'status',
    'audience',
])]
class Offer extends Model
{
    use CleansPublicMedia;
    use SoftDeletes;

    /** @var array<string, mixed> */
    protected $attributes = ['audience' => 'both'];

    /**
     * @return list<string>
     */
    protected function publicMediaAttributes(): array
    {
        return ['image'];
    }

    /**
     * @return HasMany<OfferTarget, $this>
     */
    public function targets(): HasMany
    {
        return $this->hasMany(OfferTarget::class);
    }

    #[Scope]
    protected function activeOn(Builder $query, string $date): void
    {
        $query->where('status', CatalogStatus::Active)
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date);
    }

    #[Scope]
    protected function visibleTo(Builder $query, PriceAudience $audience): void
    {
        $query->whereIn('audience', ['both', $audience->value]);
    }

    public function isVisibleTo(PriceAudience $audience): bool
    {
        return in_array($this->audience, ['both', $audience->value], true);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'discount_type' => DiscountType::class,
            'discount_value' => 'decimal:2',
            'start_date' => 'date',
            'end_date' => 'date',
            'status' => CatalogStatus::class,
            'announcement_started_at' => 'datetime',
            'announcement_cursor' => 'integer',
            'announced_at' => 'datetime',
        ];
    }
}
