<?php

namespace App\Observers;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceSellPostGuard;
use App\Services\Marketplace\OmnichannelDashboardCacheBuster;
use App\Services\Marketplace\OmnichannelPostSellStatsStore;
use Illuminate\Support\Facades\Schema;

class MarketplaceChannelOrderObserver
{
    public function __construct(
        private OmnichannelPostSellStatsStore $postSellStats,
        private OmnichannelDashboardCacheBuster $cacheBuster,
        private MarketplaceSellPostGuard $sellPostGuard,
    ) {}

    public function saving(MarketplaceChannelOrder $order): void
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'expected_sell_invoice')) {
            return;
        }

        $invoice = $this->sellPostGuard->resolveNativeInvoice($order);
        $order->expected_sell_invoice = $invoice !== '' ? $invoice : null;
    }

    public function saved(MarketplaceChannelOrder $order): void
    {
        $original = $order->getOriginal();
        $this->postSellStats->recordOrderChange($order, $order->wasRecentlyCreated ? null : $original);

        if ($order->wasRecentlyCreated || $this->opsBucketStatsInputsChanged($order, $original)) {
            $this->cacheBuster->bumpOpsBucketVersion();
        }
    }

    /**
     * @param  array<string, mixed>  $original
     */
    private function opsBucketStatsInputsChanged(MarketplaceChannelOrder $order, array $original): bool
    {
        $watch = [
            'order_status',
            'commerce_platform',
            'channel',
            'aria_warehouse_id',
            'awb_printed_at',
            'awb_document_ready_at',
            'posted_transaction_id',
        ];

        foreach ($watch as $column) {
            if (! array_key_exists($column, $original)) {
                continue;
            }
            if ($order->getAttribute($column) != $original[$column]) {
                return true;
            }
        }

        return false;
    }

    public function deleted(MarketplaceChannelOrder $order): void
    {
        $this->postSellStats->recordOrderRemoved($order->getAttributes());
        $this->cacheBuster->bumpOpsBucketVersion();
    }
}