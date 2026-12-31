<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWebhookEvent;
use App\Models\Transaction;
use Illuminate\Support\Facades\Log;

/**
 * An order that was scanned, so the cron posted its SELL, and that the marketplace then cancelled before the
 * courier came (ari, 2026-12-31: 588043222046246805). The parcel is still in the gudang, so its unit goes
 * back at once: a RETURN undoes the SELL. Without a SELL {@see MarketplaceOnOrderCancelRelease} frees the
 * reservation instead.
 *
 * {@see MarketplaceOnOrderCancelRelease::parcelLeft()} decides. A parcel that left still comes back only
 * through Returns → Verify.
 */
class MarketplaceCancelBeforePickup
{
    public const NOTE = 'Otomatis: dibatalkan sebelum dijemput kurir.';

    public function __construct(
        private MarketplaceOnOrderCancelRelease $cancelRelease,
        private OmnichannelReturnOrderPoster $returnPoster,
        private OmnichannelPostReturnEligibility $returnEligibility,
        private OmnichannelPostSellEligibility $sellEligibility,
        private MarketplaceSellPostGuard $sellPostGuard,
        private OmnichannelFlexiSellWarehouseResolver $flexiSellWarehouseResolver,
        private OmnichannelOnOrderReserveCrossChannelHook $crossChannelHook,
    ) {}

    /** The order's SELL has to be undone: cancelled, never left, and no RETURN yet. */
    public function saleToReverse(MarketplaceChannelOrder $order, ?string $previousStatus = null): ?Transaction
    {
        if (! $this->sellEligibility->orderIsCancelled($order)
            || filled($order->return_dismissed_at ?? null)
            || $this->flexiSellWarehouseResolver->flexiShopIdForOrder($order) > 0
            || ! $this->sellPostGuard->nativeAlreadyPosted($order)
            || $this->cancelRelease->parcelLeft($order, $previousStatus)
            || $this->returnEligibility->alreadyPosted($order)) {
            return null;
        }

        return Transaction::query()
            ->where('type', Transaction::TYPE_SELL)
            ->where('invoice', $this->returnEligibility->resolveLinkedSellInvoice($order))
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Cancel push / reconcile. Never throws, a failed RETURN must not break the webhook; the order then stays
     * open on the Returns page and in omnichannel:return-cancelled-before-pickup.
     *
     * @return array{posted: bool, error: ?string}
     */
    public function afterCancel(MarketplaceChannelOrder $order, ?string $previousStatus = null): array
    {
        try {
            $order = $order->fresh() ?? $order;
            if ($this->saleToReverse($order, $previousStatus) === null) {
                return ['posted' => false, 'error' => null];
            }

            $result = $this->returnPoster->reverseSale($order, self::NOTE);
            Log::log($result['posted'] ? 'info' : 'warning', 'Cancelled before pickup: RETURN for the posted SELL', [
                'order_ref' => $order->order_ref,
                'return_id' => $result['return_id'],
                'error' => $result['error'],
            ]);
            if ($result['posted']) {
                $this->crossChannelHook->afterReleasedReservations(
                    (string) $order->channel,
                    (string) $order->order_ref,
                    [$result['warehouse_id'] => $result['item_ids']],
                );
            }

            return ['posted' => $result['posted'], 'error' => $result['error']];
        } catch (\Throwable $e) {
            Log::warning('Cancelled before pickup: RETURN failed', [
                'order_ref' => $order->order_ref,
                'error' => $e->getMessage(),
            ]);

            return ['posted' => false, 'error' => $e->getMessage()];
        }
    }

    /** Without any stored push, "never reported shipped" would only mean that Aria does not know. */
    public function hasStatusHistory(MarketplaceChannelOrder $order): bool
    {
        return MarketplaceWebhookEvent::query()
            ->where('channel', $order->channel)
            ->where('order_ref', $order->order_ref)
            ->whereNotNull('order_status')
            ->exists();
    }
}
