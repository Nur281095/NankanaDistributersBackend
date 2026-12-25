<?php

namespace App\Services;

use App\Enums\DiscountType;
use App\Enums\OfferTargetType;
use App\Enums\PriceAudience;
use App\Models\Offer;
use App\Models\Product;

class OfferPricingService
{
    public function __construct(
        private readonly PriceAudienceResolver $audienceResolver,
        private readonly SettingsService $settingsService,
    ) {}

    /**
     * For customers, regular_price and unit_price are customer values.
     *
     * @return array{regular_price: string, unit_price: string, unit_savings: string, offer_id: ?int, offer_title: ?string}
     */
    public function price(Product $product, ?PriceAudience $audience = null): array
    {
        $audience ??= $this->audienceResolver->resolve();

        $shopRegular = bcadd((string) $product->regular_price, '0', 2);
        $shopBase = $this->discounted($shopRegular, $product->is_on_sale ? $product->sale_price : null);
        $shop = $this->applyOffers($product, $shopRegular, $shopBase, PriceAudience::Shop);

        if ($audience === PriceAudience::Shop) {
            return $shop;
        }

        if ($product->customer_price !== null) {
            $regular = $this->atLeast(bcadd((string) $product->customer_price, '0', 2), $shopRegular);
            $base = $this->discounted($regular, $product->customer_sale_price);
        } else {
            // Hidden products (no markup either) are filtered out before pricing.
            $markup = $this->settingsService->customerMarkupPercent();
            $regular = $this->markedUp($shopRegular, $markup);
            $base = $this->markedUp($shopBase, $markup);
        }

        $customer = $this->applyOffers($product, $regular, $this->atLeast($base, $shopBase), PriceAudience::Customer);

        // A customer never pays less than a shop.
        if (bccomp($customer['unit_price'], $shop['unit_price'], 2) < 0) {
            $customer['unit_price'] = $shop['unit_price'];
            $customer['unit_savings'] = bcsub($regular, $shop['unit_price'], 2);

            if (bccomp($customer['unit_savings'], '0', 2) <= 0) {
                $customer['offer_id'] = $customer['offer_title'] = null;
            }
        }

        return $customer;
    }

    private function discounted(string $regular, mixed $sale): string
    {
        return $sale !== null && bccomp((string) $sale, $regular, 2) < 0
            ? bcadd((string) $sale, '0', 2)
            : $regular;
    }

    private function atLeast(string $price, string $floor): string
    {
        return bccomp($price, $floor, 2) < 0 ? $floor : $price;
    }

    private function markedUp(string $price, string $percent): string
    {
        return $this->roundPaisa(bcadd($price, bcdiv(bcmul($price, $percent, 6), '100', 6), 4));
    }

    /** Round half up to the nearest paisa. */
    private function roundPaisa(string $price): string
    {
        return bcdiv(bcadd(bcmul($price, '100', 4), '0.5', 1), '100', 2);
    }

    /** @return array{regular_price: string, unit_price: string, unit_savings: string, offer_id: ?int, offer_title: ?string} */
    private function applyOffers(Product $product, string $regular, string $price, PriceAudience $audience): array
    {
        $winner = null;
        // Fetch active offers and targets once per HTTP request, not once per product.
        $request = request();
        $offers = $request->attributes->get('_active_offer_pricing');
        if ($offers === null || app()->runningUnitTests()) {
            $offers = Offer::query()->activeOn(now(OfferService::TIMEZONE)->toDateString())
                ->with('targets')->orderBy('id')->get();
            if (! app()->runningUnitTests()) {
                $request->attributes->set('_active_offer_pricing', $offers);
            }
        }
        $offers = $offers->filter(fn (Offer $offer): bool => $offer->isVisibleTo($audience) && ($offer->targets->isEmpty()
            || $offer->targets->contains(fn ($target): bool => match ($target->target_type) {
                OfferTargetType::Product => (int) $target->target_id === (int) $product->id,
                OfferTargetType::Brand => (int) $target->target_id === (int) $product->brand_id,
                OfferTargetType::Company => (int) $target->target_id === (int) $product->company_id,
            })));

        foreach ($offers as $offer) {
            $discount = $offer->discount_type === DiscountType::Percentage
                ? bcdiv(bcmul($regular, (string) $offer->discount_value, 6), '100', 4)
                : (string) $offer->discount_value;
            $candidate = bcsub($regular, $discount, 4);
            if (bccomp($candidate, '0', 4) < 0) {
                $candidate = '0';
            }
            $candidate = $this->roundPaisa($candidate);
            if (bccomp($candidate, $price, 2) < 0) {
                $price = $candidate;
                $winner = $offer;
            }
        }

        return [
            'regular_price' => $regular,
            'unit_price' => $price,
            'unit_savings' => bcsub($regular, $price, 2),
            'offer_id' => $winner?->id,
            'offer_title' => $winner?->title,
        ];
    }
}
