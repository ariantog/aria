<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\ItemMarketplaceLink;

class ItemMarketplaceLinkManageService
{
    public function __construct(
        private ItemMarketplaceLinkResolver $marketplaceLinkResolver,
        private MarketplaceItemLinkCollisionGuard $linkCollisionGuard,
        private OmnichannelPostSellOrderFlagsRefresher $postSellFlagsRefresher,
    ) {}

    /**
     * @return array{ok: bool, message?: string, link_id?: int}
     */
    public function createShopeeLink(
        Item $item,
        int $shopeeItemId,
        int $shopeeModelId,
        ?string $label = null,
        ?string $shopRef = null,
        bool $refreshPostSellFlags = true,
    ): array {
        if ($shopeeItemId <= 0 || $shopeeModelId <= 0) {
            return ['ok' => false, 'message' => 'Shopee item_id dan model_id wajib diisi.'];
        }

        $collision = $this->linkCollisionGuard->shopeePairOwnedByOtherItem($item, $shopeeItemId, $shopeeModelId);
        if ($collision !== null) {
            return ['ok' => false, 'message' => $collision];
        }

        $this->marketplaceLinkResolver->upsertShopeeLink($item, $shopeeItemId, $shopeeModelId, $shopRef, $label);
        $this->syncPrimaryShopeeColumns($item);

        $row = ItemMarketplaceLink::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('shopee_item_id', $shopeeItemId)
            ->where('shopee_model_id', $shopeeModelId)
            ->where('item_id', (int) $item->id)
            ->orderBy('id')
            ->first();

        if ($refreshPostSellFlags) {
            $this->refreshShopeeFlags($item);
        }

        return ['ok' => true, 'link_id' => $row !== null ? (int) $row->id : null];
    }

    /**
     * @return array{ok: bool, message?: string, link_id?: int}
     */
    public function createTikTokLink(
        Item $item,
        string $productId,
        string $skuId,
        ?string $label = null,
        ?string $shopRef = null,
        bool $refreshPostSellFlags = true,
    ): array {
        $productId = trim($productId);
        $skuId = trim($skuId);
        if ($productId === '' || $skuId === '') {
            return ['ok' => false, 'message' => 'TikTok product_id dan sku_id wajib diisi.'];
        }

        $collision = $this->linkCollisionGuard->tiktokPairOwnedByOtherItem($item, $productId, $skuId);
        if ($collision !== null) {
            return ['ok' => false, 'message' => $collision];
        }

        $this->marketplaceLinkResolver->upsertTikTokLink($item, $productId, $skuId, $shopRef, $label);
        $this->syncPrimaryTikTokColumns($item);

        $row = ItemMarketplaceLink::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('tiktok_shop_product_id', $productId)
            ->where('tiktok_shop_sku_id', $skuId)
            ->where('item_id', (int) $item->id)
            ->orderBy('id')
            ->first();

        if ($refreshPostSellFlags) {
            $this->refreshTikTokFlags($item);
        }

        return ['ok' => true, 'link_id' => $row !== null ? (int) $row->id : null];
    }

    public function refreshShopeePostSellFlags(Item $item): void
    {
        $this->refreshShopeeFlags($item);
    }

    public function refreshTikTokPostSellFlags(Item $item): void
    {
        $this->refreshTikTokFlags($item);
    }

    /**
     * @return array{ok: bool, message?: string, channel?: string}
     */
    public function deleteLink(Item $item, int $linkId): array
    {
        if (! $this->marketplaceLinkResolver->tableReady()) {
            return ['ok' => false, 'message' => 'Tabel link marketplace belum tersedia.'];
        }

        $row = ItemMarketplaceLink::query()
            ->where('item_id', (int) $item->id)
            ->whereKey($linkId)
            ->first();

        if ($row === null) {
            return ['ok' => false, 'message' => 'Baris link tidak ditemukan untuk SKU ini.'];
        }

        $channel = (string) $row->channel;
        $removedPair = $channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE
            ? [[
                'shopee_item_id' => (int) $row->shopee_item_id,
                'shopee_model_id' => (int) $row->shopee_model_id,
            ]]
            : [[
                'tiktok_shop_product_id' => (string) $row->tiktok_shop_product_id,
                'tiktok_shop_sku_id' => (string) $row->tiktok_shop_sku_id,
            ]];

        $row->delete();

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $this->syncPrimaryShopeeColumns($item);
            $this->postSellFlagsRefresher->refreshOrdersAffectedByRemovedLinks($item, $channel, $removedPair);
            $this->refreshShopeeFlags($item);
        } elseif ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $this->syncPrimaryTikTokColumns($item);
            $this->postSellFlagsRefresher->refreshOrdersAffectedByRemovedLinks($item, $channel, $removedPair);
            $this->refreshTikTokFlags($item);
        }

        return ['ok' => true, 'channel' => $channel];
    }

    public function deleteAllLinksForChannel(Item $item, string $channel): void
    {
        if (! $this->marketplaceLinkResolver->tableReady()) {
            return;
        }

        $channel = strtolower(trim($channel));
        if (! in_array($channel, [
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        ], true)) {
            return;
        }

        ItemMarketplaceLink::query()
            ->where('item_id', (int) $item->id)
            ->where('channel', $channel)
            ->delete();
    }

    public function syncPrimaryShopeeColumns(Item $item): void
    {
        if (! $this->marketplaceLinkResolver->tableReady()) {
            return;
        }

        $primary = ItemMarketplaceLink::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('item_id', (int) $item->id)
            ->where('shopee_item_id', '>', 0)
            ->where('shopee_model_id', '>', 0)
            ->orderBy('id')
            ->first();

        if ($primary !== null) {
            $item->shopee_item_id = (int) $primary->shopee_item_id;
            $item->shopee_model_id = (int) $primary->shopee_model_id;
        } else {
            $item->shopee_item_id = null;
            $item->shopee_model_id = null;
        }

        $item->save();
    }

    public function syncPrimaryTikTokColumns(Item $item): void
    {
        if (! $this->marketplaceLinkResolver->tableReady()) {
            return;
        }

        $primary = ItemMarketplaceLink::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('item_id', (int) $item->id)
            ->where('tiktok_shop_product_id', '!=', '')
            ->where('tiktok_shop_sku_id', '!=', '')
            ->orderBy('id')
            ->first();

        if ($primary !== null) {
            $item->tiktok_shop_product_id = (string) $primary->tiktok_shop_product_id;
            $item->tiktok_shop_sku_id = (string) $primary->tiktok_shop_sku_id;
        } else {
            $item->tiktok_shop_product_id = null;
            $item->tiktok_shop_sku_id = null;
        }

        $item->save();
    }

    private function refreshShopeeFlags(Item $item): void
    {
        $this->postSellFlagsRefresher->refreshOrdersAffectedByItemLinkChange($item, [
            'shopee_item_id',
            'shopee_model_id',
        ]);
    }

    private function refreshTikTokFlags(Item $item): void
    {
        $this->postSellFlagsRefresher->refreshOrdersAffectedByItemLinkChange($item, [
            'tiktok_shop_product_id',
            'tiktok_shop_sku_id',
        ]);
    }
}
