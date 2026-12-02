<?php

namespace App\Observers;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceChannelOrderPostSellFlags;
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
        private MarketplaceChannelOrderPostSellFlags $postSellFlags,
    ) {}

    public function saving(MarketplaceChannelOrder $order): void
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'expected_sell_invoice')) {
            return;
        }

        $invoice = $this->sellPostGuard->resolveNativeInvoice($order);
        $order->expected_sell_invoice = $invoice !== '' ? $invoice : null;

        $this->postSellFlags->applyToModel($order);
    }

    public function saved(MarketplaceChannelOrder $order): void
    {
        $original = $order->getOriginal();
        $this->postSellStats->recordOrderChange($order, $order->wasRecentlyCreated ? null : $original);
        $this->cacheBuster->bumpOpsBucketVersion();
    }

    public function deleted(MarketplaceChannelOrder $order): void
    {
        $this->postSellStats->recordOrderRemoved($order->getAttributes());
        $this->cacheBuster->bumpOpsBucketVersion();
    }
}