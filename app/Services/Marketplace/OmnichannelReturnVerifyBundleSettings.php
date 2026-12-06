<?php

namespace App\Services\Marketplace;

/**
 * Opt-in: after Returns Verify, post RETURN then manual all-channel listing push.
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
}