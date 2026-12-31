<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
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
        private MarketplaceChannelOrderWorkflowResolver $workflowResolver,
        private OmnichannelFlexiSellWarehouseResolver $flexiSellWarehouseResolver,
        private MarketplaceOrderShippedEvidence $shippedEvidence,
    ) {}

    /**
     * Terminal cancel must not release on_order when stock already left via native SELL (RETURN owns
     * reversal), or when the parcel left (handoff, AWB scan, or the marketplace reported it shipped) but
     * SELL is still missing — the reservation stays until SELL posts.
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

        return $this->orderPastCourierHandoffWithoutNativeSell($order)
            || ($this->shippedEvidence->reportedShipped($order, $previousStatus)
                && $this->flexiSellWarehouseResolver->flexiShopIdForOrder($order) === 0);
    }

    private function orderPastCourierHandoffWithoutNativeSell(MarketplaceChannelOrder $order): bool
    {
        if ($this->opsBucket->orderReadyToShipCleared($order)) {
            return true;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at')
            && $order->awb_scanned_at !== null) {
            return true;
        }

        if ($this->workflowResolver->orderEnteredSiapKirim($order)) {
            return true;
        }

        if (! Schema::hasColumn('marketplace_channel_orders', 'workflow_status')) {
            return false;
        }

        $workflow = (string) ($order->workflow_status ?? '');

        return in_array($workflow, [
            MarketplaceChannelOrderWorkflowStatus::READY_TO_SHIP,
            MarketplaceChannelOrderWorkflowStatus::IN_TRANSIT,
            MarketplaceChannelOrderWorkflowStatus::COMPLETED,
        ], true);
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
                $reservation->delete();
            }

            if ($this->ledgerSync->ready()) {
                foreach ($pairs as $pair) {
                    $this->ledgerSync->syncPair($pair['warehouse_id'], $pair['item_id']);
                }
            }

            if (Schema::hasTable('marketplace_on_order_pending_lines')) {
                MarketplaceOnOrderPendingLine::query()
                    ->where('channel', $channel)
                    ->where('order_ref', $orderRef)
                    ->whereNull('resolved_at')
                    ->update(['resolved_at' => now()]);
            }
        });

        foreach ($releasedByWarehouse as $whId => $ids) {
            $releasedByWarehouse[$whId] = array_values(array_unique($ids));
        }

        $this->crossChannelHook->afterReleasedReservations($channel, $orderRef, $releasedByWarehouse);
    }
}
