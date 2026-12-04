<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a channel order row has enough DB-backed ops data without another API refresh.
 */
class MarketplaceChannelOrderDataCompleteness
{
    public function __construct(
        private MarketplaceChannelOrderWarehousePersist $warehousePersist,
        private OmnichannelPostSellLineResolver $lineResolver,
    ) {}

    public function isDataComplete(MarketplaceChannelOrder $order): bool
    {
        $channel = strtolower((string) $order->channel);

        if (! in_array($channel, [
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        ], true)) {
            return true;
        }

        if ($this->warehousePersist->orderNeedsWarehouseHydration($order)) {
            return false;
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK
            && Schema::hasColumn('marketplace_channel_orders', 'commerce_platform')
            && ! filled($order->commerce_platform)) {
            return false;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'shipping_agent')
            && ! filled($order->shipping_agent)) {
            return false;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'detail_enriched_at')
            && $order->detail_enriched_at === null) {
            return false;
        }

        return $this->lineResolver->persistedLinesForOrder($order) !== [];
    }

    /**
     * @param  iterable<int, MarketplaceChannelOrder>  $orders
     * @return list<int>
     */
    public function incompleteOrderIds(iterable $orders): array
    {
        $ids = [];
        foreach ($orders as $order) {
            if (! $this->isDataComplete($order)) {
                $ids[] = (int) $order->id;
            }
        }

        return $ids;
    }
}