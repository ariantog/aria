<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderPendingLine;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\Transaction;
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
    ) {}

    /**
     * Cancel must not claw back on_order when native SELL already consumed warehouse stock.
     */
    public function shouldSkipCancelRelease(MarketplaceChannelOrder $order): bool
    {
        if ($this->sellPostGuard->verifiedPostedSellTransactionId($order) !== null) {
            return true;
        }

        if ($this->sellPostGuard->nativeAlreadyPosted($order)) {
            return true;
        }

        return $this->orderInShippedWorkflowAfterNativeSell($order);
    }

    private function orderInShippedWorkflowAfterNativeSell(MarketplaceChannelOrder $order): bool
    {
        if (! Schema::hasTable('marketplace_channel_orders')
            || ! Schema::hasColumn('marketplace_channel_orders', 'workflow_status')) {
            return false;
        }

        $workflow = (string) ($order->workflow_status ?? '');
        if (! in_array($workflow, [
            MarketplaceChannelOrderWorkflowStatus::IN_TRANSIT,
            MarketplaceChannelOrderWorkflowStatus::COMPLETED,
        ], true)) {
            return false;
        }

        $postedId = (int) ($order->posted_transaction_id ?? 0);
        if ($postedId <= 0) {
            return false;
        }

        return Transaction::query()
            ->whereKey($postedId)
            ->where('type', Transaction::TYPE_SELL)
            ->exists();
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

    public function releaseForOrder(string $channel, string $orderRef): void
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

        if ($order !== null && $this->shouldSkipCancelRelease($order)) {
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
