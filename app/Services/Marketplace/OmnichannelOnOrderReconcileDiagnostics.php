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
    /** @var list<string> */
    private const RESERVE_BUCKETS = ['unpaid', 'awaiting_shipment'];

    public function __construct(
        private MarketplaceWebhookStatusPresenter $statusPresenter,
        private OmnichannelOnOrderReconcileService $reconcile,
    ) {}

    /**
     * @return array<string, int|float|string|null>
     */
    public function summarize(?int $warehouseId = null): array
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

        $openOrders = 0;
        $openWithoutReservations = 0;
        if (Schema::hasTable('marketplace_channel_orders')) {
            [$openOrders, $openWithoutReservations] = $this->countOpenChannelOrders($warehouseId);
        }

        return [
            'physical_warehouse_scope' => $warehouseId ?? 'all',
            'reservation_ledger_rows' => $ledgerRows,
            'reservation_qty_raw_sum' => $ledgerQtyRaw,
            'reservation_qty_active_sum' => $activeLedgerQty,
            'warehouse_item_on_order_sum' => $onOrderSum,
            'warehouse_item_pairs_on_order_gt_zero' => $pairsOnOrder,
            'open_channel_orders_reserve_bucket' => $openOrders,
            'open_orders_without_reservation_rows' => $openWithoutReservations,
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
     * @return array{0: int, 1: int}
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

        $eligible = 0;
        $withoutReservations = 0;

        foreach ($query->select(['channel', 'order_ref', 'order_status', 'commerce_platform', 'aria_warehouse_id'])->cursor() as $row) {
            $bucket = $this->statusPresenter->normalizeBucket(
                (string) $row->channel,
                $row->commerce_platform ?? null,
                $row->order_status ?? null,
            );
            if (! in_array($bucket, self::RESERVE_BUCKETS, true)) {
                continue;
            }

            $eligible++;

            $has = MarketplaceOnOrderReservation::query()
                ->where('channel', $row->channel)
                ->where('order_ref', $row->order_ref)
                ->exists();

            if (! $has) {
                $withoutReservations++;
            }
        }

        return [$eligible, $withoutReservations];
    }
}