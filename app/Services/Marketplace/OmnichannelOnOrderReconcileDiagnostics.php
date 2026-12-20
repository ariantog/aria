<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\WarehouseItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only counters explaining reconcile "no drift" vs empty UI on_order.
 */
class OmnichannelOnOrderReconcileDiagnostics
{
    /** Max unposted orders scanned for open-order diagnostics (warehouse-scoped). */
    private const OPEN_ORDER_SCAN_CAP = 10_000;

    public function __construct(
        private MarketplaceOnOrderReserveEligibility $reserveEligibility,
        private OmnichannelOnOrderReconcileService $reconcile,
    ) {}

    /**
     * @return array<string, int|float|string|null>
     */
    public function summarize(?int $warehouseId = null, bool $includeOpenOrderCounts = true): array
    {
        $physicalIds = $this->physicalWarehouseIds($warehouseId);

        $ledgerRows = 0;
        $ledgerQtyRaw = 0.0;
        if (Schema::hasTable('marketplace_on_order_reservations')) {
            $ledgerQuery = DB::table('marketplace_on_order_reservations');
            if ($warehouseId !== null && $warehouseId > 0) {
                $ledgerQuery->where('warehouse_id', $warehouseId);
            } elseif ($physicalIds !== []) {
                $ledgerQuery->whereIn('warehouse_id', $physicalIds);
            }
            $ledgerRows = (int) $ledgerQuery->count();
            $ledgerQtyRaw = (float) ($ledgerQuery->sum('qty') ?? 0);
        }

        $activeLedgerQty = $this->reconcile->activeReservationQtyTotal($warehouseId);

        $onOrderSum = 0.0;
        $pairsOnOrder = 0;
        if ($physicalIds !== []) {
            $onOrderQuery = WarehouseItem::query()->forAvailableStock()->whereIn('warehouse_id', $physicalIds);
            if ($warehouseId !== null && $warehouseId > 0) {
                $onOrderQuery->where('warehouse_id', $warehouseId);
            }
            $onOrderSum = (float) ($onOrderQuery->sum('on_order') ?? 0);
            $pairsOnOrder = (int) (clone $onOrderQuery)->where('on_order', '>', 0)->count();
        }

        $openOrders = null;
        $openWithoutReservations = null;
        $openOrdersSkipped = false;
        $openOrdersCapReached = false;
        if ($includeOpenOrderCounts && Schema::hasTable('marketplace_channel_orders')) {
            [$openOrders, $openWithoutReservations, $openOrdersCapReached] = $this->countOpenChannelOrders($warehouseId);
        } elseif (! $includeOpenOrderCounts) {
            $openOrdersSkipped = true;
        } else {
            $openOrders = 0;
            $openWithoutReservations = 0;
        }

        return [
            'physical_warehouse_scope' => $warehouseId ?? 'all',
            'reservation_ledger_rows' => $ledgerRows,
            'reservation_qty_raw_sum' => $ledgerQtyRaw,
            'reservation_qty_active_sum' => $activeLedgerQty,
            'warehouse_item_on_order_sum' => $onOrderSum,
            'warehouse_item_pairs_on_order_gt_zero' => $pairsOnOrder,
            'open_channel_orders_awb_eligible' => $openOrders,
            'open_orders_without_reservation_rows' => $openWithoutReservations,
            'open_orders_diagnostic_skipped' => $openOrdersSkipped,
            'open_orders_scan_cap_reached' => $openOrdersCapReached,
            'items_list_sums' => 'SUM(warehouse_item.on_order) forAvailableStock — same physical scope as reconcile',
        ];
    }

    /**
     * @return list<int>
     */
    private function physicalWarehouseIds(?int $warehouseId): array
    {
        $query = \App\Models\Addrbook::query()->where('type', \App\Models\Addrbook::TYPE_WAREHOUSE);
        if ($warehouseId !== null && $warehouseId > 0) {
            $query->whereKey($warehouseId);
        }

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @return array{0: int, 1: int, 2: bool}
     */
    private function countOpenChannelOrders(?int $warehouseId): array
    {
        $query = MarketplaceChannelOrder::query()
            ->whereIn('channel', [
                MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
                MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            ])
            ->where('aria_warehouse_id', '>', 0);

        if ($warehouseId !== null && $warehouseId > 0) {
            $query->where('aria_warehouse_id', $warehouseId);
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            $query->where(function ($q) {
                $q->whereNull('posted_transaction_id')->orWhere('posted_transaction_id', '<=', 0);
            });
        }
        if (Schema::hasColumn('marketplace_channel_orders', 'posted_at')) {
            $query->whereNull('posted_at');
        }

        $reservationKeys = MarketplaceOnOrderReservation::query()
            ->select(['channel', 'order_ref'])
            ->distinct()
            ->get()
            ->mapWithKeys(fn ($row) => [$this->reservationLookupKey((string) $row->channel, (string) $row->order_ref) => true])
            ->all();

        $eligible = 0;
        $withoutReservations = 0;
        $scanned = 0;
        $capReached = false;

        foreach ($query->lazy(200) as $order) {
            if (++$scanned > self::OPEN_ORDER_SCAN_CAP) {
                $capReached = true;
                break;
            }

            if (! $order instanceof MarketplaceChannelOrder) {
                continue;
            }
            if (! $this->reserveEligibility->shouldReserve($order)) {
                continue;
            }

            $eligible++;

            $key = $this->reservationLookupKey((string) $order->channel, (string) $order->order_ref);
            if (! isset($reservationKeys[$key])) {
                $withoutReservations++;
            }
        }

        return [$eligible, $withoutReservations, $capReached];
    }

    private function reservationLookupKey(string $channel, string $orderRef): string
    {
        return $channel."\0".$orderRef;
    }
}