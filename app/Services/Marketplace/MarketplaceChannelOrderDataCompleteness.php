<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Illuminate\Database\Eloquent\Builder;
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

    /**
     * SQL prefilter for cron / batch scans — matches obvious gaps before {@see isDataComplete()}.
     */
    public function incompleteOrdersQuery(Builder $query): Builder
    {
        return $query->where(function (Builder $q): void {
            $hasClause = false;

            if (Schema::hasColumn('marketplace_channel_orders', 'aria_warehouse_id')) {
                $q->orWhere(function (Builder $w): void {
                    $w->whereNull('aria_warehouse_id')->orWhere('aria_warehouse_id', 0);
                });
                $hasClause = true;
            }

            if (Schema::hasColumn('marketplace_channel_orders', 'detail_enriched_at')) {
                $q->orWhereNull('detail_enriched_at');
                $hasClause = true;
            }

            if (Schema::hasColumn('marketplace_channel_orders', 'shipping_agent')) {
                $q->orWhere(function (Builder $w): void {
                    $w->whereNull('shipping_agent')->orWhere('shipping_agent', '');
                });
                $hasClause = true;
            }

            if (Schema::hasColumn('marketplace_channel_orders', 'commerce_platform')) {
                $q->orWhere(function (Builder $w): void {
                    $w->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                        ->where(function (Builder $t): void {
                            $t->whereNull('commerce_platform')->orWhere('commerce_platform', '');
                        });
                });
                $hasClause = true;
            }

            if (! $hasClause) {
                $q->whereRaw('1 = 0');
            }
        });
    }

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
            && $this->warehousePersist->orderNeedsShippingAgentHydration($order)) {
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
            if ($this->isIncompleteForRefresh($order)) {
                $ids[] = (int) $order->id;
            }
        }

        return $ids;
    }

    /**
     * Column checks first; line presence only when enrich timestamp still null (avoids shadow/webhook N+1).
     */
    private function isIncompleteForRefresh(MarketplaceChannelOrder $order): bool
    {
        $channel = strtolower((string) $order->channel);

        if (! in_array($channel, [
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        ], true)) {
            return false;
        }

        if ($this->warehousePersist->orderNeedsWarehouseHydration($order)) {
            return true;
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK
            && Schema::hasColumn('marketplace_channel_orders', 'commerce_platform')
            && ! filled($order->commerce_platform)) {
            return true;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'shipping_agent')
            && $this->warehousePersist->orderNeedsShippingAgentHydration($order)) {
            return true;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'detail_enriched_at')
            && $order->detail_enriched_at === null) {
            return true;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'detail_enriched_at')
            && $order->detail_enriched_at !== null) {
            return false;
        }

        return $this->lineResolver->persistedLinesForOrder($order) === [];
    }
}