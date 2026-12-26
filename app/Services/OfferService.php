<?php

namespace App\Services;

use App\Enums\CatalogStatus;
use App\Enums\DiscountType;
use App\Enums\OfferTargetType;
use App\Enums\PriceAudience;
use App\Enums\UserStatus;
use App\Exceptions\BusinessException;
use App\Jobs\AnnounceOfferJob;
use App\Models\Offer;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

class OfferService
{
    public const TIMEZONE = 'Asia/Karachi';

    /**
     * @param  array{
     *     discount_type?: DiscountType|string,
     *     discount_value?: float|int|string,
     *     start_date?: string|Carbon,
     *     end_date?: string|Carbon
     * }  $data
     */
    public function validate(array $data): void
    {
        $discountType = $data['discount_type'] instanceof DiscountType
            ? $data['discount_type']
            : DiscountType::from((string) $data['discount_type']);

        $discountValue = (float) ($data['discount_value'] ?? 0);

        if ($discountValue <= 0) {
            throw new BusinessException(
                'Discount value must be greater than zero.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        if ($discountType === DiscountType::Percentage && $discountValue > 100) {
            throw new BusinessException(
                'Percentage discount cannot exceed 100%.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $startDate = Carbon::parse($data['start_date'] ?? now());
        $endDate = Carbon::parse($data['end_date'] ?? now());

        if ($endDate->lt($startDate)) {
            throw new BusinessException(
                'Offer end date must be on or after the start date.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }
    }

    public function isCurrentlyActive(Offer $offer, ?Carbon $onDate = null): bool
    {
        if ($offer->status !== CatalogStatus::Active) {
            return false;
        }

        $date = ($onDate ?? now())->copy()->tz(self::TIMEZONE)->toDateString();

        return $date >= $offer->start_date->toDateString() && $date <= $offer->end_date->toDateString();
    }

    public function findAvailableOffer(int $id): Offer
    {
        return Offer::query()->activeOn(now(self::TIMEZONE)->toDateString())
            ->visibleTo(app(PriceAudienceResolver::class)->resolve())->find($id)
            ?? throw new BusinessException('This offer is no longer available.', Response::HTTP_NOT_FOUND);
    }

    /** @return Builder<Product> */
    public function eligibleProducts(Offer $offer, ?PriceAudience $audience = null): Builder
    {
        $query = Product::query()->active()
            ->visibleTo($audience ?? app(PriceAudienceResolver::class)->resolve())
            ->whereHas('brand', fn ($brand) => $brand->active())
            ->whereHas('company', fn ($company) => $company->active());

        if (! $offer->targets()->exists()) {
            return $query;
        }

        return $query->where(function (Builder $products) use ($offer): void {
            foreach (['id' => OfferTargetType::Product, 'brand_id' => OfferTargetType::Brand, 'company_id' => OfferTargetType::Company] as $column => $type) {
                $products->orWhereIn($column, $offer->targets()->where('target_type', $type)->select('target_id'));
            }
        });
    }

    public function maySendAnnouncement(int $userId, int $offerId): bool
    {
        $offer = Offer::query()->activeOn(now(self::TIMEZONE)->toDateString())->find($offerId);

        if ($offer?->announcement_started_at === null) {
            return false;
        }

        $user = User::query()->whereKey($userId)->where('status', UserStatus::Active)
            ->where('offer_notifications_opted_in_at', '<=', $offer->announcement_started_at)->first();

        return $user !== null && $offer->isVisibleTo(app(PriceAudienceResolver::class)->resolve($user));
    }

    public function queueAnnouncementIfActive(Offer $offer): void
    {
        if ($offer->announced_at === null && $this->isCurrentlyActive($offer)) {
            AnnounceOfferJob::dispatch($offer->id)->afterCommit();
        }
    }
}
