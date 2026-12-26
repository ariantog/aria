<?php

namespace App\Services\Marketplace;

/**
 * Master toggle for on_order listing sync (domestic Shopee ID, TikTok, and FLEXI export).
 *
 * Reads only {@see OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC} in DB.
 * Default off when unset, empty, or {@code '0'}; enabled only when explicitly {@code '1'}.
 * Same value controls cross-channel reserve hooks and Shopee FLEXI listing follow-up.
 */
class OmnichannelOnOrderListingSyncSettings
{
    public function crossChannelEnabled(): bool
    {
        return $this->masterListingSyncEnabled();
    }

    public function flexiEnabled(): bool
    {
        return $this->masterListingSyncEnabled();
    }

    /**
     * Hook 2: push sellable to other channels for old + new gudang after Shopee pickup realign.
     * Requires master {@see crossChannelEnabled()} and this DB toggle (default off when unset).
     */
    public function pickupRealignCrossChannelEnabled(): bool
    {
        if (! $this->crossChannelEnabled()) {
            return false;
        }

        if (! $this->settings->tableExists()) {
            return false;
        }

        return $this->settings->getString(
            OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC_SHOPEE_PICKUP_REALIGN,
            '0',
        ) === '1';
    }

    public function __construct(
        private OmnichannelSettingStore $settings,
    ) {}

    private function masterListingSyncEnabled(): bool
    {
        if (! $this->settings->tableExists()) {
            return false;
        }

        return $this->settings->getString(
            OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC,
            '0',
        ) === '1';
    }
}