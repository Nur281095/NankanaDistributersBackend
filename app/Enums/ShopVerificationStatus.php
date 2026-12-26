<?php

namespace App\Enums;

/**
 * Users hold: unverified, pending, verified, rejected, revoked.
 * Submissions (shop_verifications) hold: pending, approved, rejected, revoked.
 */
enum ShopVerificationStatus: string
{
    case Unverified = 'unverified';
    case Pending = 'pending';
    case Verified = 'verified';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Revoked = 'revoked';
}
