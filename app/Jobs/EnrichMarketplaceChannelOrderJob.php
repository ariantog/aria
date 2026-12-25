<?php

namespace App\Jobs;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\OmnichannelOrdersPageRefreshService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Post-ingest marketplace order detail → normalized warehouse keys on marketplace_channel_orders.
 */
class EnrichMarketplaceChannelOrderJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    private static int $handlingDepth = 0;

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

    public static function isHandlingInProcess(): bool
    {
        return self::$handlingDepth > 0;
    }

    public function handle(OmnichannelOrdersPageRefreshService $pageRefresh): void
    {
        $channel = strtolower(trim($this->channel));
        $orderRef = trim($this->orderRef);
        if ($orderRef === '') {
            return;
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return;
        }

        self::$handlingDepth++;
        try {
            try {
                $pageRefresh->enrichAfterIngest($order);
            } catch (Throwable $e) {
                // enrichAfterIngest is non-throwing; guard nested failures for sync-queue webhook tests.
            }
        } finally {
            self::$handlingDepth--;
        }
    }
}
