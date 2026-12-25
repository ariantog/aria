<?php

namespace App\Services\Marketplace;

use App\Jobs\EnrichMarketplaceChannelOrderJob;
use App\Models\MarketplaceChannelOrder;
use Illuminate\Support\Facades\Bus;

/**
 * Queue background detail enrich after webhook/push ingest (never inline marketplace HTTP on push response).
 */
class OmnichannelChannelOrderEnrichDispatch
{
    public function __construct(
        private MarketplaceChannelOrderDataCompleteness $dataCompleteness,
    ) {}

    public function dispatchIfIncomplete(MarketplaceChannelOrder $order): void
    {
        $order->refresh();

        if (! in_array(strtolower((string) $order->channel), [
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        ], true)) {
            return;
        }

        if ($this->dataCompleteness->isDataComplete($order)) {
            return;
        }

        if (EnrichMarketplaceChannelOrderJob::isHandlingInProcess()) {
            return;
        }

        $job = new EnrichMarketplaceChannelOrderJob(
            (string) $order->channel,
            (string) $order->order_ref,
        );

        if (! app()->runningUnitTests() && ! app()->runningInConsole()) {
            Bus::dispatchAfterResponse($job);

            return;
        }

        Bus::dispatch($job);
    }
}
