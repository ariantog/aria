<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderMove;
use App\Models\MarketplaceOnOrderPendingLine;
use App\Models\MarketplaceOnOrderReservation;
use App\Services\WarehouseOnOrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Release warehouse_item.on_order when a channel order reaches terminal cancel.
 *
 * Consumes marketplace_on_order_reservations for the order ref (idempotent).
 */
class MarketplaceOnOrderCancelRelease
{
    public function __construct(
        private WarehouseOnOrderService $warehouseOnOrder,
        private MarketplaceOnOrderLedgerSync $ledgerSync,
        private OmnichannelOnOrderReserveCrossChannelHook $crossChannelHook,
        private MarketplaceSellPostGuard $sellPostGuard,
        private MarketplaceChannelOrderOpsBucket $opsBucket,
        private OmnichannelFlexiSellWarehouseResolver $flexiSellWarehouseResolver,
        private MarketplaceOrderShippedEvidence $shippedEvidence,
    ) {}

    /**
     * Terminal cancel must not release on_order when stock already left via native SELL (RETURN owns
     * reversal), or when the parcel left but SELL is still missing: the reservation stays until SELL posts.
     *
     * @param  string|null  $previousStatus  order_status before the cancel, when the caller knows it
     */
    public function shouldSkipCancelRelease(MarketplaceChannelOrder $order, ?string $previousStatus = null): bool
    {
        if ($this->flexiSellWarehouseResolver->isFlexiExportOrder($order)) {
            return false;
        }

        if ($this->sellPostGuard->verifiedPostedSellTransactionId($order) !== null) {
            return true;
        }

        if ($this->sellPostGuard->nativeAlreadyPosted($order)) {
            return true;
        }

        return $this->parcelLeft($order, $previousStatus);
    }

    /**
     * Did a cancelled order's parcel leave with the courier? Yes when somebody clicked "Sudah diserahkan
     * kurir", or when the marketplace ever reported it shipped. An AWB scan is not enough: ops scan while
     * packing, and the marketplace may cancel before the courier comes (ari, 2026-12-31).
     */
    public function parcelLeft(MarketplaceChannelOrder $order, ?string $previousStatus = null): bool
    {
        return $this->opsBucket->orderReadyToShipCleared($order)
            || ($this->shippedEvidence->reportedShipped($order, $previousStatus)
                && $this->flexiSellWarehouseResolver->flexiShopIdForOrder($order) === 0);
    }

    public function hasActiveReservations(string $channel, string $orderRef): bool
    {
        if (! Schema::hasTable('marketplace_on_order_reservations')) {
            return false;
        }

        $channel = strtolower(trim($channel));
        $orderRef = trim($orderRef);

        if ($channel === '' || $orderRef === '') {
            return false;
        }

        return MarketplaceOnOrderReservation::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->exists();
    }

    public function releaseForOrder(string $channel, string $orderRef, ?string $previousStatus = null): void
    {
        if (! Schema::hasTable('marketplace_on_order_reservations')
            || ! $this->warehouseOnOrder->columnAvailable()) {
            return;
        }

        $channel = strtolower(trim($channel));
        $orderRef = trim($orderRef);
        if ($channel === '' || $orderRef === '') {
            return;
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order !== null && $this->shouldSkipCancelRelease($order, $previousStatus)) {
            return;
        }

        $reservations = MarketplaceOnOrderReservation::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->get();

        if ($reservations->isEmpty()) {
            // Nothing was reserved (no SKU of the order is linked): the order is over, so its
            // "SKU belum link" records close too. Linking the SKU later must not act on it.
            $this->closeOpenPendingLines($channel, $orderRef);

            return;
        }

        $releasedByWarehouse = [];

        DB::transaction(function () use ($reservations, $channel, $orderRef, &$releasedByWarehouse): void {
            $pairs = [];

            foreach ($reservations as $reservation) {
                $whId = (int) $reservation->warehouse_id;
                $itemId = (int) $reservation->item_id;
                $pairs[] = [
                    'warehouse_id' => $whId,
                    'item_id' => $itemId,
                ];
                if ($whId > 0 && $itemId > 0) {
                    $releasedByWarehouse[$whId][] = $itemId;
                }
                MarketplaceOnOrderMoveHistory::within(
                    MarketplaceOnOrderMove::REASON_CANCELLED,
                    fn () => $reservation->delete(),
                );
            }

            if ($this->ledgerSync->ready()) {
                foreach ($pairs as $pair) {
                    $this->ledgerSync->syncPair($pair['warehouse_id'], $pair['item_id']);
                }
            }

            $this->closeOpenPendingLines($channel, $orderRef);
        });

        foreach ($releasedByWarehouse as $whId => $ids) {
            $releasedByWarehouse[$whId] = array_values(array_unique($ids));
        }

        $this->crossChannelHook->afterReleasedReservations($channel, $orderRef, $releasedByWarehouse);
    }

    private function closeOpenPendingLines(string $channel, string $orderRef): void
    {
        if (! Schema::hasTable('marketplace_on_order_pending_lines')) {
            return;
        }

        MarketplaceOnOrderPendingLine::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->whereNull('resolved_at')
            ->update(['resolved_at' => now()]);
    }
}
