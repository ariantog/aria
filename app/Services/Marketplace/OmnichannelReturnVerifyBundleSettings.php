<?php

namespace App\Services\Marketplace;

/**
 * Return marketplace listing auto-sync was removed — manual push on Returns only.
 * Verify always posts RETURN stock; listing deduct is never automatic (webhook or post-verify).
 */
class OmnichannelReturnVerifyBundleSettings
{
    public function bundleEnabled(): bool
    {
        return false;
    }

    public function webhookReturnListingEnabled(): bool
    {
        return false;
    }

    public function postVerifyListingEnabled(): bool
    {
        return false;
    }

    public function autoListingEnabled(): bool
    {
        return false;
    }
}