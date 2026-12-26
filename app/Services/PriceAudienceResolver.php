<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\PriceAudience;
use App\Enums\ShopVerificationStatus;
use App\Models\User;

class PriceAudienceResolver
{
    public function __construct(
        private readonly SettingsService $settingsService,
    ) {}

    /** Without a user, the optional bearer token of the request is used. */
    public function resolve(?User $user = null): PriceAudience
    {
        if (! $this->settingsService->isShopVerificationRequired()) {
            return PriceAudience::Shop;
        }

        $user ??= auth('sanctum')->user();

        return $user instanceof User
            && $user->account_type === AccountType::Shop
            && $user->shop_verification_status === ShopVerificationStatus::Verified
                ? PriceAudience::Shop
                : PriceAudience::Customer;
    }
}
