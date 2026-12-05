<?php

namespace App\Services\Marketplace;

/**
 * Master toggle for on_order listing sync (domestic Shopee ID, TikTok, and FLEXI export).
 *
 * When {@see OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC} is set in DB,
 * that value controls both cross-channel and FLEXI listing follow-up.
 *
 * When unset: cross-channel defaults to env MARKETPLACE_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC (false);
 * FLEXI keeps env SHOPEE_FLEXI_ON_ORDER_LISTING_SYNC override (default true).
 */
class OmnichannelOnOrderListingSyncSettings
{
    public function crossChannelEnabled(): bool
    {
        $fromStore = $this->storedToggle();
        if ($fromStore !== null) {
            return $fromStore;
        }

        return (bool) config('marketplace.on_order.cross_channel_listing_sync', false);
    }

    public function flexiEnabled(): bool
    {
        $fromStore = $this->storedToggle();
        if ($fromStore !== null) {
            return $fromStore;
        }

        return (bool) config('marketplace.flexi.on_order_listing_sync', true);
    }

    public function __construct(
        private OmnichannelSettingStore $settings,
    ) {}

    private function storedToggle(): ?bool
    {
        if (! $this->settings->tableExists()) {
            return null;
        }

        $raw = $this->settings->getString(
            OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC,
            null,
        );
        if ($raw === null || $raw === '') {
            return null;
        }

        return $raw === '1';
    }
}