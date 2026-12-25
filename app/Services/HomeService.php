<?php

namespace App\Services;

use App\Enums\HomeLinkType;
use App\Enums\HomeSectionType;
use App\Enums\OrderStatus;
use App\Enums\PriceAudience;
use App\Enums\ProductCollectionSource;
use App\Exceptions\BusinessException;
use App\Models\Brand;
use App\Models\Company;
use App\Models\HomeSection;
use App\Models\HomeSliderSlide;
use App\Models\Offer;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class HomeService
{
    public const DEFAULT_PRODUCT_LIMIT = 10;

    public const MAX_PRODUCT_LIMIT = 50;

    /**
     * @return list<array<string, mixed>>
     */
    public function buildHomeFeed(): array
    {
        $sections = $this->feedSections()->active()->orderBy('sort_order')->orderBy('id')->get();

        return $sections
            ->map(fn (HomeSection $section): ?array => $this->serializeSection($section))
            ->filter()
            ->values()
            ->all();
    }

    private function feedSections(): Builder
    {
        return HomeSection::query()->with([
            'slider.slides' => fn ($query) => $query->where('is_active', true)->orderBy('sort_order')->orderBy('id'),
            'banner',
            'products' => fn ($query) => $query->active()
                ->visibleTo($this->audience())
                ->whereHas('brand', fn ($brand) => $brand->active())
                ->whereHas('company', fn ($company) => $company->active())
                ->with(['brand' => fn ($query) => $query->active()])
                ->orderBy('products.id'),
        ]);
    }

    /** @param list<int>|null $itemIds Null restores automatic ranking. */
    public function saveSectionOrder(int $sectionId, string $revision, ?array $itemIds): void
    {
        DB::transaction(function () use ($sectionId, $revision, $itemIds): void {
            $section = HomeSection::query()->active()->lockForUpdate()->findOrFail($sectionId);
            $manual = $section->type === HomeSectionType::ProductCollection
                && $section->product_source === ProductCollectionSource::Manual;
            $slider = in_array($section->type, [HomeSectionType::Slider, HomeSectionType::PromoSlider], true);
            $positions = null;

            if ($manual) {
                $positions = DB::table('home_section_products')->where('home_section_id', $sectionId)
                    ->orderBy('sort_order')->orderBy('product_id')->lockForUpdate()->pluck('product_id');
            } elseif ($slider) {
                $positions = HomeSliderSlide::query()->where('home_slider_id', $section->slider?->id)
                    ->orderBy('sort_order')->orderBy('id')->lockForUpdate()->pluck('id');
            }

            $current = $this->serializeSection($this->feedSections()->findOrFail($sectionId));
            if (! isset($current['order_revision'])) {
                throw new BusinessException('This section cannot be reordered.');
            }
            if ($current['order_revision'] !== $revision) {
                throw new BusinessException('This section changed. Reload it before editing again.', Response::HTTP_CONFLICT);
            }

            if ($itemIds === null) {
                if ($positions !== null) {
                    throw new BusinessException('This section does not use automatic ordering.');
                }
            } else {
                $visibleIds = array_column($slider ? $current['data']['slides'] : $current['data']['products'], 'id');
                if (count($visibleIds) !== count($itemIds) || array_diff($visibleIds, $itemIds) !== []) {
                    throw new BusinessException('Reorder only the items already shown in this section.');
                }

                if ($positions !== null) {
                    $this->reorderVisibleItems($section, $positions, $itemIds, $manual);

                    return;
                }
            }

            $settings = $section->settings ?? [];
            if ($itemIds === null) {
                unset($settings['mobile_product_order']);
            } else {
                $settings['mobile_product_order'] = ['source' => $section->product_source->value, 'ids' => $itemIds];
            }
            $section->update(['settings' => $settings]);
        }, attempts: 3);
    }

    private function reorderVisibleItems(HomeSection $section, Collection $positions, array $itemIds, bool $manual): void
    {
        $visible = array_fill_keys($itemIds, true);
        $index = 0;
        foreach ($positions as $position => $id) {
            // Hidden items keep their slots. Only the visible items trade positions.
            $orderedId = isset($visible[$id]) ? $itemIds[$index++] : $id;
            if ($manual) {
                $section->products()->updateExistingPivot($orderedId, ['sort_order' => $position]);
            } else {
                HomeSliderSlide::query()->whereKey($orderedId)->update(['sort_order' => $position]);
            }
        }
    }

    private function orderRevision(HomeSection $section, array $ids, array $override = []): string
    {
        return hash('sha256', json_encode([$section->id, $section->type, $section->product_source, $ids, $override], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function serializeSection(HomeSection $section): ?array
    {
        return match ($section->type) {
            HomeSectionType::ProductCollection => $this->serializeProductCollection($section),
            HomeSectionType::Slider, HomeSectionType::PromoSlider => $this->serializeSlider($section),
            HomeSectionType::Banner => $this->serializeBanner($section),
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private function serializeProductCollection(HomeSection $section): ?array
    {
        if ($section->product_source === null) {
            return null;
        }

        $products = $this->resolveProducts($section);
        $override = $this->productOrderOverride($section);

        return [
            'id' => $section->id,
            'type' => $section->type->value,
            'title' => $section->title,
            'subtitle' => $section->subtitle,
            'order_revision' => $this->orderRevision($section, $products->pluck('id')->all(), $override),
            'has_order_override' => $override !== [],
            'sort_order' => $section->sort_order,
            'data' => [
                'source' => $section->product_source->value,
                'limit' => $this->productLimit($section),
                'products' => $products->map(fn (Product $product): array => $this->productCard($product))->values()->all(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function serializeSlider(HomeSection $section): ?array
    {
        $slider = $section->slider;

        if ($slider === null) {
            return null;
        }

        $slides = $slider->slides
            ->filter(fn (HomeSliderSlide $slide): bool => $slide->is_active && filled($slide->image))
            ->values();

        if ($slides->isEmpty()) {
            return null;
        }

        return [
            'id' => $section->id,
            'type' => $section->type->value,
            'title' => $section->title,
            'subtitle' => $section->subtitle,
            'order_revision' => $this->orderRevision($section, $slides->pluck('id')->all()),
            'sort_order' => $section->sort_order,
            'data' => [
                'autoplay' => $slider->autoplay,
                'interval_ms' => $slider->interval_ms,
                'slides' => $slides->map(fn (HomeSliderSlide $slide): array => [
                    'id' => $slide->id,
                    'image' => $slide->image,
                    'title' => $slide->title,
                    'subtitle' => $slide->subtitle,
                    'link' => $this->resolveLink($slide->link_type, $slide->link_value),
                    'sort_order' => $slide->sort_order,
                ])->all(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function serializeBanner(HomeSection $section): ?array
    {
        $banner = $section->banner;

        if ($banner === null || ! $banner->is_active || blank($banner->image)) {
            return null;
        }

        return [
            'id' => $section->id,
            'type' => $section->type->value,
            'title' => $section->title ?? $banner->title,
            'subtitle' => $section->subtitle,
            'sort_order' => $section->sort_order,
            'data' => [
                'id' => $banner->id,
                'image' => $banner->image,
                'title' => $banner->title,
                'link' => $this->resolveLink($banner->link_type, $banner->link_value),
            ],
        ];
    }

    /**
     * @return Collection<int, Product>
     */
    private function resolveProducts(HomeSection $section): Collection
    {
        $limit = $this->productLimit($section);

        if ($section->product_source === ProductCollectionSource::Manual) {
            return $section->products->take($limit)->values();
        }

        $query = match ($section->product_source) {
            ProductCollectionSource::NewArrivals => $this->baseProductQuery()
                ->newArrival()
                ->orderByDesc('created_at')
                ->orderByDesc('id'),
            ProductCollectionSource::OnSale => $this->baseProductQuery()
                ->onSale($this->audience())
                ->orderByDesc('updated_at')->orderBy('id'),
            ProductCollectionSource::Featured => $this->baseProductQuery()
                ->featured()
                ->orderBy('name')->orderBy('id'),
            ProductCollectionSource::TopSelling => $this->baseProductQuery()
                ->whereHas('orderItems', function ($query): void {
                    $query->where('is_out_of_stock', false)
                        ->whereHas('order', function ($orderQuery): void {
                            $orderQuery->whereNotIn('order_status', [
                                OrderStatus::Cancelled->value,
                                OrderStatus::OutOfStock->value,
                            ]);
                        });
                })
                ->withSum([
                    'orderItems as units_sold' => function ($query): void {
                        $query->where('is_out_of_stock', false)
                            ->whereHas('order', function ($orderQuery): void {
                                $orderQuery->whereNotIn('order_status', [
                                    OrderStatus::Cancelled->value,
                                    OrderStatus::OutOfStock->value,
                                ]);
                            });
                    },
                ], 'quantity')
                ->orderByRaw('COALESCE(units_sold, 0) DESC')
                ->orderBy('name')->orderBy('id'),
            default => null,
        };

        if ($query === null) {
            return collect();
        }

        $override = $this->productOrderOverride($section);
        if ($override === []) {
            return $query->limit($limit)->get();
        }

        $eligible = (clone $query)->whereKey($override)->get()->keyBy('id');
        $pinned = collect($override)->map(fn (int $id) => $eligible->get($id))->filter()->take($limit);
        $remaining = $limit - $pinned->count();
        if ($remaining === 0) {
            return $pinned->values();
        }

        return $pinned->concat($query->whereKeyNot($pinned->pluck('id')->all())->limit($remaining)->get())->values();
    }

    /** @return list<int> */
    private function productOrderOverride(HomeSection $section): array
    {
        $override = $section->settings['mobile_product_order'] ?? null;

        return $section->product_source !== ProductCollectionSource::Manual
            && ($override['source'] ?? null) === $section->product_source?->value
            ? ($override['ids'] ?? [])
            : [];
    }

    /**
     * @return Builder<Product>
     */
    private function baseProductQuery()
    {
        return Product::query()
            ->active()
            ->visibleTo($this->audience())
            ->whereHas('brand', fn ($query) => $query->active())
            ->whereHas('company', fn ($query) => $query->active())
            ->with(['brand' => fn ($query) => $query->active()]);
    }

    private function audience(): PriceAudience
    {
        return app(PriceAudienceResolver::class)->resolve();
    }

    private function productLimit(HomeSection $section): int
    {
        $limit = $section->product_limit ?? self::DEFAULT_PRODUCT_LIMIT;

        return max(1, min(self::MAX_PRODUCT_LIMIT, $limit));
    }

    /**
     * @return array<string, mixed>
     */
    private function productCard(Product $product): array
    {
        $pricing = app(OfferPricingService::class)->price($product);
        $hasSavings = bccomp($pricing['unit_savings'], '0', 2) > 0;

        return [
            'id' => $product->id,
            'company_id' => $product->company_id,
            'brand_id' => $product->brand_id,
            'name' => $product->name,
            'slug' => $product->slug,
            'sku_code' => $product->sku_code,
            'image' => $product->image,
            'regular_price' => $pricing['regular_price'],
            'sale_price' => $hasSavings ? $pricing['unit_price'] : null,
            'unit_savings' => $pricing['unit_savings'],
            'offer_id' => $pricing['offer_id'],
            'offer_title' => $pricing['offer_title'],
            'stock_quantity' => $product->stock_quantity,
            'in_stock' => $product->stock_quantity > 0,
            'unit' => $product->unit,
            'items_per_carton' => $product->items_per_carton,
            'pack_label' => $product->pack_label,
            'is_featured' => $product->is_featured,
            'is_on_sale' => $hasSavings,
            'is_new_arrival' => $product->is_new_arrival,
            'is_suggested' => $product->is_suggested,
            'brand' => $product->relationLoaded('brand') && $product->brand !== null
                ? [
                    'id' => $product->brand->id,
                    'name' => $product->brand->name,
                    'slug' => $product->brand->slug,
                ]
                : null,
        ];
    }

    /**
     * @return array{type: string, value: string|null, label: string|null}|null
     */
    private function resolveLink(HomeLinkType $linkType, ?string $linkValue): ?array
    {
        if ($linkType === HomeLinkType::None) {
            return null;
        }

        $value = trim((string) $linkValue);

        if ($value === '') {
            return null;
        }

        return match ($linkType) {
            HomeLinkType::Url => [
                'type' => $linkType->value,
                'value' => $value,
                'label' => null,
            ],
            HomeLinkType::Product => $this->linkPayload(
                $linkType,
                $value,
                Product::query()->active()->visibleTo($this->audience())->whereKey($value)->value('name'),
            ),
            HomeLinkType::Brand => $this->linkPayload(
                $linkType,
                $value,
                Brand::query()->active()->whereKey($value)->value('name'),
            ),
            HomeLinkType::Company => $this->linkPayload(
                $linkType,
                $value,
                Company::query()->active()->whereKey($value)->value('name'),
            ),
            HomeLinkType::Offer => $this->linkPayload(
                $linkType,
                $value,
                Offer::query()
                    ->activeOn(now(OfferService::TIMEZONE)->toDateString())
                    ->visibleTo($this->audience())
                    ->whereKey($value)
                    ->value('title'),
            ),
            HomeLinkType::None => null,
        };
    }

    /**
     * @return array{type: string, value: string, label: string|null}|null
     */
    private function linkPayload(HomeLinkType $type, string $value, mixed $label): ?array
    {
        if ($label === null) {
            return null;
        }

        return [
            'type' => $type->value,
            'value' => $value,
            'label' => (string) $label,
        ];
    }
}
