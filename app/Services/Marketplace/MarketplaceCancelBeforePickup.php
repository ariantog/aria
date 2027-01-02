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
 * through Returns → Verify. So does an order of which Aria cannot tell whether it left ({@see whyPersonDecides()}).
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
        private MarketplaceRemoteOrderReader $remoteOrderReader,
        private MarketplaceOrderShippedEvidence $shippedEvidence,
        private MarketplaceWebhookStatusPresenter $statusPresenter,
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
     * @param  bool  $pickupChecked  The caller has just asked the marketplace and stored a pickup time if there was one
     * @return array{posted: bool, error: ?string}
     */
    public function afterCancel(MarketplaceChannelOrder $order, ?string $previousStatus = null, bool $pickupChecked = false): array
    {
        try {
            $order = $order->fresh() ?? $order;
            if ($this->saleToReverse($order, $previousStatus) === null) {
                return ['posted' => false, 'error' => null];
            }

            $unclear = $this->whyPersonDecides($order, $previousStatus, $pickupChecked);
            if ($unclear !== null) {
                Log::warning('Cancelled with a SELL: no automatic RETURN, a person decides on the Returns page', [
                    'order_ref' => $order->order_ref,
                    'reason' => $unclear,
                ]);

                return ['posted' => false, 'error' => $unclear];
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

    /**
     * "Never reported shipped" can also mean that Aria missed it: pushes get lost, and orders from before the
     * omnichannel have no status at all. A RETURN goes out by itself only when Aria knew the order's status
     * before the cancel and the marketplace has no pickup time for it.
     */
    private function whyPersonDecides(MarketplaceChannelOrder $order, ?string $previousStatus, bool $pickupChecked): ?string
    {
        if (! $this->statusTellsSomething($order, $previousStatus) && ! $this->hasStatusHistory($order)) {
            return 'Aria tidak tahu status order ini sebelum batal. Cek barangnya, lalu proses di halaman Retur.';
        }

        if ($pickupChecked) {
            return null;
        }

        try {
            $remote = $this->remoteOrderReader->read($order);
        } catch (\Throwable) {
            $remote = MarketplaceRemoteOrderReader::NO_ANSWER;
        }

        if (! $remote['answered']) {
            return 'Marketplace tidak menjawab apakah kurir sudah mengambil paket. Cek barangnya, lalu proses di halaman Retur.';
        }

        if ($remote['picked_up_at'] !== null) {
            $this->shippedEvidence->rememberPickup($order, $remote['picked_up_at']);

            return 'Kurir sudah mengambil paket ('.$remote['picked_up_at']->format('d/m/Y H:i').'). Proses di halaman Retur setelah barang kembali.';
        }

        return null;
    }

    /** Aria heard a status of this order other than the cancel itself. */
    public function hasStatusHistory(MarketplaceChannelOrder $order): bool
    {
        return MarketplaceWebhookEvent::query()
            ->where('channel', $order->channel)
            ->where('order_ref', $order->order_ref)
            ->whereNotNull('order_status')
            ->distinct()
            ->pluck('order_status')
            ->contains(fn (?string $status): bool => $this->statusTellsSomething($order, $status));
    }

    private function statusTellsSomething(MarketplaceChannelOrder $order, ?string $status): bool
    {
        $status = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($status);

        return ! in_array($status, ['', 'UNKNOWN'], true)
            && ! $this->statusPresenter->isTerminalCancelledStatus((string) $order->channel, $status);
    }
}
