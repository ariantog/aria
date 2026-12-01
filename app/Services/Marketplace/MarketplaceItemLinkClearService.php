<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use Illuminate\Support\Facades\Log;

class MarketplaceItemLinkClearService
{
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

        Item::query()
            ->whereKey($item->getKey())
            ->update($updates);

        foreach ($updates as $column => $value) {
            $item->{$column} = $value;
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