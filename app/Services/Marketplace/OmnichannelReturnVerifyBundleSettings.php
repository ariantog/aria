<?php

namespace App\Services\Marketplace;

/**
 * Ops toggle for post-verify return listing push (not RETURN stock — Verify always posts stock).
 * Shopee return webhooks never auto-correct listing (Shopee does not restock on return).
 * Settings → Fulfillment toggle gates post-verify push; legacy env gates post-verify only.
 */
class OmnichannelReturnVerifyBundleSettings
{
    public function __construct(
        private OmnichannelSettingStore $settings,
    ) {}

    public function bundleEnabled(): bool
    {
        if (! $this->settings->tableExists()) {
            return false;
        }

        return $this->settings->getString(
            OmnichannelSettingStore::KEY_RETURN_VERIFY_BUNDLE_POST_AND_LISTING,
            '0',
        ) === '1';
    }

    /**
     * Shopee TO_RETURN/CANCEL webhook listing deduct — permanently disabled.
     */
    public function webhookReturnListingEnabled(): bool
    {
        return false;
    }

    /**
     * Post-verify all-channel listing push (UI toggle or legacy env fallback).
     */
    public function postVerifyListingEnabled(): bool
    {
        if ($this->bundleEnabled()) {
            return true;
        }

        return (bool) config('marketplace.listing_push.return_listing_sync', false);
    }

    /**
     * Any automatic return listing path (post-verify only; not webhooks).
     */
    public function autoListingEnabled(): bool
    {
        return $this->postVerifyListingEnabled();
    }
}