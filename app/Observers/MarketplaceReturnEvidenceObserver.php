<?php

namespace App\Observers;

use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderReturn;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWebhookEvent;
use App\Services\Marketplace\OmnichannelReturnQueueStatus;
use Illuminate\Database\Eloquent\Model;

/**
 * Whether an order waits in Returns → "Menunggu verifikasi" also depends on rows outside the order: its
 * webhook events, its shadow payload, the returns the marketplace reported and its stock reservations.
 * When one of those is written or removed, the order's stored Returns tab is worked out again
 * ({@see OmnichannelReturnQueueStatus}).
 *
 * Reads and writes that one stored column only: no stock, no reservation, no transaction. Never throws
 * into the write that triggered it.
 */
class MarketplaceReturnEvidenceObserver
{
    public function saved(Model $evidence): void
    {
        // A shadow is saved often (line summary, compare status); only its payload carries a return signal.
        if ($evidence instanceof MarketplaceOrderShadow
            && ! $evidence->wasRecentlyCreated
            && ! $evidence->wasChanged('channel_payload')) {
            return;
        }

        // A reservation counts by existing (a cancelled order that still holds units), not by its qty.
        if ($evidence instanceof MarketplaceOnOrderReservation
            && ! $evidence->wasRecentlyCreated
            && ! $evidence->wasChanged(['channel', 'order_ref'])) {
            return;
        }

        $this->refreshOrderOf($evidence);
    }

    public function deleted(Model $evidence): void
    {
        $this->refreshOrderOf($evidence);
    }

    private function refreshOrderOf(Model $evidence): void
    {
        try {
            [$channel, $orderRef] = match (true) {
                $evidence instanceof MarketplaceOrderShadow => [$evidence->channel, $evidence->external_order_sn],
                $evidence instanceof MarketplaceOrderReturn,
                $evidence instanceof MarketplaceWebhookEvent,
                $evidence instanceof MarketplaceOnOrderReservation => [$evidence->channel, $evidence->order_ref],
                default => [null, null],
            };

            if (! filled($channel) || ! filled($orderRef)) {
                return;
            }

            app(OmnichannelReturnQueueStatus::class)->refreshByOrderRef((string) $channel, (string) $orderRef);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
