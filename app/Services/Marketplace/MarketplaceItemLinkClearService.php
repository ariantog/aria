<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use Illuminate\Support\Facades\Log;

class MarketplaceItemLinkClearService
{
    public function __construct(
        private ItemMarketplaceLinkManageService $marketplaceLinkManage,
        private OmnichannelPostSellOrderFlagsRefresher $postSellFlagsRefresher,
    ) {}

    public const CHANNEL_SHOPEE = 'shopee';

    public const CHANNEL_TIKTOK = 'tiktok';

    public const CHANNEL_JUBELIO = 'jubelio';

    /**
     * @return array{ok: bool, unchanged?: bool, message?: string, code?: string, channel?: string}
     */
    public function clear(Item $item, string $channel): array
    {
        $channel = strtolower(trim($channel));
        if (! in_array($channel, [self::CHANNEL_SHOPEE, self::CHANNEL_TIKTOK, self::CHANNEL_JUBELIO], true)) {
            return ['ok' => false, 'message' => 'Channel marketplace tidak valid.'];
        }

        $updates = $this->clearedColumnValues($channel);
        if ($updates === null) {
            return ['ok' => false, 'message' => 'Channel marketplace tidak valid.'];
        }

        if ($this->alreadyCleared($item, $channel)) {
            return [
                'ok' => true,
                'unchanged' => true,
                'code' => (string) $item->code,
                'channel' => $channel,
            ];
        }

        $removedPairs = [];
        if ($channel === self::CHANNEL_SHOPEE) {
            $removedPairs = app(ItemMarketplaceLinkResolver::class)->shopeePairsForItem($item);
        } elseif ($channel === self::CHANNEL_TIKTOK) {
            $removedPairs = app(ItemMarketplaceLinkResolver::class)->tiktokPairsForItem($item);
        }

        Item::query()
            ->whereKey($item->getKey())
            ->update($updates);

        foreach ($updates as $column => $value) {
            $item->{$column} = $value;
        }

        if (in_array($channel, [self::CHANNEL_SHOPEE, self::CHANNEL_TIKTOK], true)) {
            $this->marketplaceLinkManage->deleteAllLinksForChannel($item, $channel);
            $this->postSellFlagsRefresher->refreshOrdersAffectedByRemovedLinks($item, $channel, $removedPairs);
            if ($channel === self::CHANNEL_SHOPEE) {
                $this->postSellFlagsRefresher->refreshOrdersAffectedByItemLinkChange($item, [
                    'shopee_item_id',
                    'shopee_model_id',
                ]);
            } else {
                $this->postSellFlagsRefresher->refreshOrdersAffectedByItemLinkChange($item, [
                    'tiktok_shop_product_id',
                    'tiktok_shop_sku_id',
                ]);
            }
        }

        Log::info('marketplace_item_link_cleared', [
            'item_id' => $item->id,
            'item_code' => $item->code,
            'channel' => $channel,
        ]);

        return [
            'ok' => true,
            'code' => (string) $item->code,
            'channel' => $channel,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function clearedColumnValues(string $channel): ?array
    {
        return match ($channel) {
            self::CHANNEL_SHOPEE => [
                'shopee_item_id' => null,
                'shopee_model_id' => null,
            ],
            self::CHANNEL_TIKTOK => [
                'tiktok_shop_product_id' => null,
                'tiktok_shop_sku_id' => null,
            ],
            self::CHANNEL_JUBELIO => [
                'jubelio_item_id' => null,
            ],
            default => null,
        };
    }

    private function alreadyCleared(Item $item, string $channel): bool
    {
        return match ($channel) {
            self::CHANNEL_SHOPEE => MarketplaceUnlinkedItemsService::isShopeeUnlinked($item),
            self::CHANNEL_TIKTOK => MarketplaceUnlinkedItemsService::isTikTokUnlinked($item),
            self::CHANNEL_JUBELIO => (int) ($item->jubelio_item_id ?? 0) <= 0,
            default => true,
        };
    }

    public static function channelLabel(string $channel): string
    {
        return match ($channel) {
            self::CHANNEL_SHOPEE => 'Shopee',
            self::CHANNEL_TIKTOK => 'TikTok',
            self::CHANNEL_JUBELIO => 'Jubelio',
            default => ucfirst($channel),
        };
    }
}
