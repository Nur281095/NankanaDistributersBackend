<?php

namespace App\Jobs;

use App\Enums\PriceAudience;
use App\Enums\UserStatus;
use App\Jobs\Concerns\UsesPushQueue;
use App\Models\Offer;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\OfferService;
use App\Services\PriceAudienceResolver;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class AnnounceOfferJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;
    use UsesPushQueue;

    private const BATCH_SIZE = 150;

    public int $tries = 3;

    public int $uniqueFor = 300;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public int $offerId)
    {
        $this->usePushQueue();
    }

    public function uniqueId(): string
    {
        return (string) $this->offerId;
    }

    public function handle(OfferService $offers, NotificationService $notifications, PriceAudienceResolver $audiences): void
    {
        DB::transaction(function () use ($offers, $notifications, $audiences): void {
            $offer = Offer::query()->lockForUpdate()->find($this->offerId);
            if ($offer === null || $offer->announced_at !== null
                || ! $offers->isCurrentlyActive($offer) || ! $offers->eligibleProducts($offer, PriceAudience::Shop)->exists()) {
                return;
            }

            $startedAt = $offer->announcement_started_at ?? now();
            $recipients = User::query()->where('status', UserStatus::Active)
                ->where('offer_notifications_opted_in_at', '<=', $startedAt)
                ->where('id', '>', $offer->announcement_cursor)
                ->orderBy('id')->limit(self::BATCH_SIZE)->get(['id', 'account_type', 'shop_verification_status']);

            foreach ($recipients as $user) {
                if ($offer->isVisibleTo($audiences->resolve($user))) {
                    $notifications->queueOfferAnnouncement($offer, $user);
                }
            }

            $done = $recipients->count() < self::BATCH_SIZE;
            $offer->forceFill([
                'announcement_started_at' => $startedAt,
                'announcement_cursor' => $recipients->last()?->id ?? $offer->announcement_cursor,
                'announced_at' => $done ? now() : null,
            ])->save();

            if (! $done) {
                self::dispatch($offer->id)->afterCommit();
            }
        });
    }
}
