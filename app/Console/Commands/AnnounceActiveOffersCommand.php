<?php

namespace App\Console\Commands;

use App\Jobs\AnnounceOfferJob;
use App\Models\Offer;
use App\Services\OfferService;
use Illuminate\Console\Command;

class AnnounceActiveOffersCommand extends Command
{
    protected $signature = 'offers:announce';

    protected $description = 'Queue active offers that have not finished their customer announcement';

    public function handle(): int
    {
        $offers = Offer::query()->activeOn(now(OfferService::TIMEZONE)->toDateString())
            ->whereNull('announced_at')->lazyById(150, 'id');

        foreach ($offers as $offer) {
            AnnounceOfferJob::dispatch($offer->id);
        }

        return self::SUCCESS;
    }
}
