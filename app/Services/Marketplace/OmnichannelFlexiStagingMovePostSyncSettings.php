<?php

namespace App\Services\Marketplace;

/**
 * Fulfillment toggles for Jubelio + TikTok listing follow-up after FLEXI staging MOVE.
 *
 * Values live only in {@see OmnichannelSettingStore} (UI save). Unset key = off.
 */
class OmnichannelFlexiStagingMovePostSyncSettings
{
    public function __construct(
        private OmnichannelSettingStore $settings,
    ) {}

    public function jubelioEnabled(): bool
    {
        if (! $this->settings->tableExists()) {
            return false;
        }

        return $this->settings->getString(
            OmnichannelSettingStore::KEY_FLEXI_STAGING_MOVE_SYNC_JUBELIO,
            '0',
        ) === '1';
    }

    public function tiktokEnabled(): bool
    {
        if (! $this->settings->tableExists()) {
            return false;
        }

        return $this->settings->getString(
            OmnichannelSettingStore::KEY_FLEXI_STAGING_MOVE_SYNC_TIKTOK,
            '0',
        ) === '1';
    }
}