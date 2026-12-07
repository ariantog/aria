<?php

namespace App\Services\Marketplace;

/**
 * Ops toggle for return marketplace listing auto-sync only (not RETURN stock — Verify always posts stock).
 * Settings → Fulfillment is authoritative; env OMNICHANNEL_RETURN_LISTING_SYNC is legacy maintainer fallback.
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
     * Auto listing on return webhooks and/or post-verify push (all linked line SKUs).
     */
    public function autoListingEnabled(): bool
    {
        if ($this->bundleEnabled()) {
            return true;
        }

        return (bool) config('marketplace.listing_push.return_listing_sync', false);
    }
}