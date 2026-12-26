<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\ShopVerificationStatus;
use App\Models\ShopVerification;
use App\Services\ShopVerificationService;
use Illuminate\Console\Command;

class BackfillShopLocations extends Command
{
    protected $signature = 'delivery:backfill-shop-locations
        {--dry-run : List the addresses that would be filled, change nothing}';

    protected $description = 'Copy verified shop locations to default addresses that have none';

    public function handle(ShopVerificationService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $count = 0;

        ShopVerification::query()
            ->where('status', ShopVerificationStatus::Approved)
            ->whereHas('user', fn ($query) => $query->where('shop_verification_status', ShopVerificationStatus::Verified))
            ->chunkById(100, function ($verifications) use ($service, $dryRun, &$count): void {
                foreach ($verifications as $verification) {
                    $address = $service->copyLocationToDefaultAddress($verification, $dryRun);

                    if ($address !== null) {
                        $count++;
                        $this->line("User {$verification->user_id}: address {$address->id}");
                    }
                }
            });

        $this->info($dryRun ? "Would update {$count} address(es)." : "Updated {$count} address(es).");

        return self::SUCCESS;
    }
}
