<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderMove;
use App\Models\MarketplaceOnOrderReservation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Remove leftover marketplace_on_order_reservations rows after native sell post.
 *
 * Deletes stale ledger rows then syncs warehouse_item.on_order from the active ledger.
 */
class OmnichannelOnOrderStaleReservationRelease
{
    public function __construct(
        private MarketplaceSellPostGuard $sellPostGuard,
        private MarketplaceOnOrderLedgerSync $ledgerSync,
    ) {}

    /**
     * @return array{released: bool, rows_deleted: int, qty_deleted: float, message: string}
     */
    public function releaseForPostedOrder(MarketplaceChannelOrder $order, ?int $itemId = null): array
    {
        if (! Schema::hasTable('marketplace_on_order_reservations')) {
            return [
                'released' => false,
                'rows_deleted' => 0,
                'qty_deleted' => 0.0,
                'message' => 'Tabel reservasi on_order belum tersedia.',
            ];
        }

        if (! $this->sellPostGuard->nativeAlreadyPosted($order)) {
            return [
                'released' => false,
                'rows_deleted' => 0,
                'qty_deleted' => 0.0,
                'message' => 'Order belum native-post — reservasi masih aktif.',
            ];
        }

        $channel = (string) $order->channel;
        $orderRef = (string) $order->order_ref;

        $query = MarketplaceOnOrderReservation::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef);

        if ($itemId !== null && $itemId > 0) {
            $query->where('item_id', $itemId);
        }

        $reservations = $query->get();
        if ($reservations->isEmpty()) {
            return [
                'released' => true,
                'rows_deleted' => 0,
                'qty_deleted' => 0.0,
                'message' => 'Tidak ada baris reservasi untuk order ini.',
            ];
        }

        $qtyDeleted = 0.0;
        $rowsDeleted = 0;

        DB::transaction(function () use ($reservations, &$qtyDeleted, &$rowsDeleted): void {
            $pairs = [];

            foreach ($reservations as $reservation) {
                $qtyDeleted += max(0.0, (float) $reservation->qty);
                $pairs[] = [
                    'warehouse_id' => (int) $reservation->warehouse_id,
                    'item_id' => (int) $reservation->item_id,
                ];
                MarketplaceOnOrderMoveHistory::within(
                    MarketplaceOnOrderMove::REASON_FINISHED,
                    fn () => $reservation->delete(),
                );
                $rowsDeleted++;
            }

            if ($this->ledgerSync->ready()) {
                foreach ($pairs as $pair) {
                    $this->ledgerSync->syncPair($pair['warehouse_id'], $pair['item_id']);
                }
            }
        });

        return [
            'released' => true,
            'rows_deleted' => $rowsDeleted,
            'qty_deleted' => $qtyDeleted,
            'message' => sprintf(
                'Menghapus %d baris reservasi usang (Σ qty %s) dan menyelaraskan on_order gudang.',
                $rowsDeleted,
                $this->fmtQty($qtyDeleted),
            ),
        ];
    }

    public function orderHasStaleReservations(MarketplaceChannelOrder $order): bool
    {
        if (! Schema::hasTable('marketplace_on_order_reservations')) {
            return false;
        }

        if (! $this->sellPostGuard->nativeAlreadyPosted($order)) {
            return false;
        }

        return MarketplaceOnOrderReservation::query()
            ->where('channel', (string) $order->channel)
            ->where('order_ref', (string) $order->order_ref)
            ->where('qty', '>', OmnichannelOnOrderJubelioAuditService::QTY_EPSILON)
            ->exists();
    }

    private function fmtQty(float $qty): string
    {
        if (abs($qty - round($qty)) < OmnichannelOnOrderJubelioAuditService::QTY_EPSILON) {
            return (string) (int) round($qty);
        }

        return rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.');
    }
}
