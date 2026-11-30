<?php

namespace App\Jobs;

use App\Services\Marketplace\MarketplaceChannelOrderDetailEnricher;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Post-ingest marketplace order detail → normalized warehouse keys on marketplace_channel_orders.
 */
class EnrichMarketplaceChannelOrderJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Avoid endless retries on permanent API failures (403, bad creds). */
    public int $tries = 1;

    public int $uniqueFor = 300;

    public function __construct(
        public string $channel,
        public string $orderRef,
    ) {}

    public function uniqueId(): string
    {
        return strtolower(trim($this->channel)).':'.trim($this->orderRef);
    }

    public function handle(MarketplaceChannelOrderDetailEnricher $enricher): void
    {
        $enricher->enrichByRefs($this->channel, $this->orderRef);
    }
}