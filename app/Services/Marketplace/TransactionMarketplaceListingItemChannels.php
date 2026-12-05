<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\MarketplaceWarehouseSync;

/**
 * Which Shopee / TikTok channels can receive a listing push for one SKU at one gudang.
 */
class TransactionMarketplaceListingItemChannels
{
    public function __construct(
        private MarketplaceListingPushTargetResolver $targets,
    ) {}

    /**
     * @return list<string> Lowercase channel ids (shopee, tiktok).
     */
    public function pushableChannelsForItem(Item $item, int $warehouseId): array
    {
        if ($warehouseId <= 0) {
            return [];
        }

        $channels = [];
        foreach ($this->targets->targetsForWarehouse($warehouseId) as $target) {
            $channel = strtolower((string) ($target['channel'] ?? ''));
            if ($channel === '' || in_array($channel, $channels, true)) {
                continue;
            }
            if (! $this->itemLinkedOnChannel($item, $channel)) {
                continue;
            }
            $channels[] = $channel;
        }

        return $channels;
    }

    public function itemHasAnyPushableChannel(Item $item, int $warehouseId): bool
    {
        return $this->pushableChannelsForItem($item, $warehouseId) !== [];
    }

    public function itemLinkedOnChannel(Item $item, string $channel): bool
    {
        return match (strtolower($channel)) {
            MarketplaceWarehouseSync::CHANNEL_SHOPEE => ! MarketplaceUnlinkedItemsService::isShopeeUnlinked($item),
            MarketplaceWarehouseSync::CHANNEL_TIKTOK => ! MarketplaceUnlinkedItemsService::isTikTokUnlinked($item),
            default => false,
        };
    }

    /**
     * @return string Human-readable skip reason when not linked on any mapped channel.
     */
    public function notLinkedReason(Item $item, int $warehouseId): string
    {
        $mapped = [];
        foreach ($this->targets->targetsForWarehouse($warehouseId) as $target) {
            $ch = strtolower((string) ($target['channel'] ?? ''));
            if ($ch !== '' && ! in_array($ch, $mapped, true)) {
                $mapped[] = $ch;
            }
        }

        if ($mapped === []) {
            return 'Tidak ada mapping marketplace untuk gudang ini.';
        }

        $parts = [];
        if (in_array(MarketplaceWarehouseSync::CHANNEL_SHOPEE, $mapped, true)
            && MarketplaceUnlinkedItemsService::isShopeeUnlinked($item)) {
            $parts[] = 'Shopee: belum link ('.implode(', ', MarketplaceUnlinkedItemsService::missingShopeeFields($item)).')';
        }
        if (in_array(MarketplaceWarehouseSync::CHANNEL_TIKTOK, $mapped, true)
            && MarketplaceUnlinkedItemsService::isTikTokUnlinked($item)) {
            $parts[] = 'TikTok: belum link ('.implode(', ', MarketplaceUnlinkedItemsService::missingTikTokFields($item)).')';
        }

        return $parts !== [] ? implode(' · ', $parts) : 'SKU tidak memiliki link marketplace pada channel yang terpetakan.';
    }
}