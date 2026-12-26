<?php

namespace App\Services;

use App\Enums\DiscountType;
use App\Enums\OfferTargetType;
use App\Models\Offer;
use App\Models\Product;

class OfferPricingService
{
    /** @return array{regular_price: string, unit_price: string, unit_savings: string, offer_id: ?int, offer_title: ?string} */
    public function price(Product $product): array
    {
        $regular = bcadd((string) $product->regular_price, '0', 2);
        $price = $regular;
        if ($product->is_on_sale && $product->sale_price !== null && bccomp((string) $product->sale_price, $price, 2) < 0) {
            $price = bcadd((string) $product->sale_price, '0', 2);
        }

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
        $offers = $offers->filter(fn (Offer $offer): bool => $offer->targets->isEmpty()
            || $offer->targets->contains(fn ($target): bool => match ($target->target_type) {
                OfferTargetType::Product => (int) $target->target_id === (int) $product->id,
                OfferTargetType::Brand => (int) $target->target_id === (int) $product->brand_id,
                OfferTargetType::Company => (int) $target->target_id === (int) $product->company_id,
            }));

        foreach ($offers as $offer) {
            $discount = $offer->discount_type === DiscountType::Percentage
                ? bcdiv(bcmul($regular, (string) $offer->discount_value, 6), '100', 4)
                : (string) $offer->discount_value;
            $candidate = bcsub($regular, $discount, 4);
            if (bccomp($candidate, '0', 4) < 0) {
                $candidate = '0';
            }
            // Round the final price half up to the nearest paisa.
            $candidate = bcdiv(bcadd(bcmul($candidate, '100', 4), '0.5', 0), '100', 2);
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
