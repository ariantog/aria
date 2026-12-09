<?php

namespace App\Services\Marketplace;

/**
 * Fulfillment toggles for Jubelio + TikTok listing follow-up after FLEXI staging MOVE.
 *
 * When unset in DB, falls back to env (default off for both).
 */
class OmnichannelFlexiStagingMovePostSyncSettings
{
    public function __construct(
        private OmnichannelSettingStore $settings,
    ) {}

    public function jubelioEnabled(): bool
    {
        $fromStore = $this->storedToggle(OmnichannelSettingStore::KEY_FLEXI_STAGING_MOVE_SYNC_JUBELIO);
        if ($fromStore !== null) {
            return $fromStore;
        }

        return (bool) config('marketplace.flexi.staging_move_sync_jubelio', false);
    }

    public function tiktokEnabled(): bool
    {
        $fromStore = $this->storedToggle(OmnichannelSettingStore::KEY_FLEXI_STAGING_MOVE_SYNC_TIKTOK);
        if ($fromStore !== null) {
            return $fromStore;
        }

        return (bool) config('marketplace.flexi.staging_move_sync_tiktok', false);
    }

    private function storedToggle(string $key): ?bool
    {
        if (! $this->settings->tableExists()) {
            return null;
        }

        $raw = $this->settings->getString($key, null);
        if ($raw === null || $raw === '') {
            return null;
        }

        return $raw === '1';
    }
}