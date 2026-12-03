<?php

namespace App\Services\Marketplace;

use App\Models\Jubeliosync;
use App\Models\Transaction;
use App\Services\JubelioStockCheckService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OmnichannelOnOrderJubelioAuditService
{
    public const QTY_EPSILON = 0.0001;

    public function __construct(
        private JubelioStockCheckService $stockCheckService,
    ) {}

    /**
     * @return list<Jubeliosync>
     */
    public function syncedWarehouses(?int $warehouseId = null): array
    {
        $syncs = $this->stockCheckService->syncedWarehouses();

        if ($warehouseId !== null && $warehouseId > 0) {
            $syncs = array_values(array_filter(
                $syncs,
                fn (Jubeliosync $sync) => (int) $sync->warehouse_id === $warehouseId,
            ));
        }

        return $syncs;
    }

    /**
     * @return array{sql: string, bindings: list<mixed>}
     */
    public function warehousePairsBaseQuerySql(?int $warehouseId = null): array
    {
        $query = $this->warehousePairsQuery($warehouseId);

        return [
            'sql' => $query->toSql(),
            'bindings' => $query->getBindings(),
        ];
    }

    /**
     * @return array{sql: string, bindings: list<mixed>}
     */
    public function reservationSumQuerySql(): array
    {
        if (! Schema::hasTable('marketplace_on_order_reservations')) {
            return [
                'sql' => '-- marketplace_on_order_reservations (table missing)',
                'bindings' => [],
            ];
        }

        $query = $this->reservationSumQuery();

        return [
            'sql' => $query->toSql(),
            'bindings' => $query->getBindings(),
        ];
    }

    /**
     * @return Collection<int, object{
     *     item_id: int,
     *     warehouse_id: int,
     *     item_code: string,
     *     jubelio_item_id: int,
     *     warehouse_name: string,
     *     aria_physical: float,
     *     aria_on_order: float,
     *     reservations_sum: float,
     *     reservations_vs_on_order_diff: float,
     *     stale_reservation_qty: float,
     *     jubelio_on_hand: ?float,
     *     jubelio_on_order: ?float,
     *     jubelio_available: ?float,
     *     aria_vs_jubelio_on_order_diff: ?float,
     *     highlight: bool,
     *     highlight_reasons: list<string>,
     * }>
     */
    public function buildRows(
        ?int $warehouseId = null,
        ?int $limit = null,
        bool $withJubelioApi = false,
        ?callable $fetchStocksIndexed = null,
    ): Collection {
        $syncs = $this->syncedWarehouses($warehouseId);
        if ($syncs === []) {
            return collect();
        }

        $warehouseIds = array_map(fn (Jubeliosync $s) => (int) $s->warehouse_id, $syncs);
        $pairs = $this->fetchWarehousePairs($warehouseIds, $limit);
        if ($pairs->isEmpty()) {
            return collect();
        }

        $reservationSums = $this->reservationSumByPair();
        $staleSums = $this->staleReservationSumByPair();

        $syncByWarehouse = collect($syncs)->keyBy('warehouse_id');

        $jubelioQtyByItemAndWarehouse = [];
        if ($withJubelioApi && $fetchStocksIndexed !== null) {
            $jubelioQtyByItemAndWarehouse = $this->resolveJubelioQuantitiesForPairs(
                $pairs,
                $syncByWarehouse,
                $fetchStocksIndexed,
            );
        }

        $rows = collect();

        foreach ($pairs as $pair) {
            $itemId = (int) $pair->item_id;
            $whId = (int) $pair->warehouse_id;
            $key = $itemId.':'.$whId;

            $ariaPhysical = (float) ($pair->aria_physical ?? 0);
            $ariaOnOrder = (float) ($pair->aria_on_order ?? 0);
            $reservationsSum = (float) ($reservationSums[$key] ?? 0);
            $staleQty = (float) ($staleSums[$key] ?? 0);
            $resDiff = $reservationsSum - $ariaOnOrder;

            $jubelio = $jubelioQtyByItemAndWarehouse[$key] ?? null;
            $jubOnOrder = $jubelio['on_order'] ?? null;
            $jubOnHand = $jubelio['on_hand'] ?? null;
            $jubAvailable = $jubelio['available'] ?? null;
            $ariaJubDiff = $jubOnOrder !== null ? $ariaOnOrder - $jubOnOrder : null;

            $reasons = [];
            if ($ariaJubDiff !== null && abs($ariaJubDiff) > self::QTY_EPSILON) {
                $reasons[] = 'aria_jubelio_on_order';
            }
            if (abs($resDiff) > self::QTY_EPSILON) {
                $reasons[] = 'reservations_vs_on_order';
            }
            if ($staleQty > self::QTY_EPSILON) {
                $reasons[] = 'stale_reservation';
            }

            $highlight = $reasons !== [];

            $sync = $syncByWarehouse->get($whId);

            $rows->push((object) [
                'item_id' => $itemId,
                'warehouse_id' => $whId,
                'item_code' => (string) ($pair->item_code ?? ''),
                'jubelio_item_id' => (int) ($pair->jubelio_item_id ?? 0),
                'warehouse_name' => (string) ($pair->warehouse_name ?? ($sync->jubelio_location_name ?? '')),
                'aria_physical' => $ariaPhysical,
                'aria_on_order' => $ariaOnOrder,
                'reservations_sum' => $reservationsSum,
                'reservations_vs_on_order_diff' => $resDiff,
                'stale_reservation_qty' => $staleQty,
                'jubelio_on_hand' => $jubOnHand,
                'jubelio_on_order' => $jubOnOrder,
                'jubelio_available' => $jubAvailable,
                'aria_vs_jubelio_on_order_diff' => $ariaJubDiff,
                'highlight' => $highlight,
                'highlight_reasons' => $reasons,
            ]);
        }

        return $rows->filter(fn ($row) => $row->highlight)->values();
    }

    /**
     * Rows where warehouse_item.on_order ≠ SUM(marketplace_on_order_reservations.qty) (ledger is source of truth for repair).
     *
     * @return Collection<int, object{
     *     item_id: int,
     *     warehouse_id: int,
     *     item_code: string,
     *     warehouse_name: string,
     *     aria_on_order: float,
     *     reservations_sum: float,
     *     delta: float,
     * }>
     */
    public function buildOnOrderLedgerMismatchRows(
        ?int $warehouseId = null,
        ?int $itemId = null,
        ?int $limit = null,
    ): Collection {
        return $this->buildRows($warehouseId, $limit, false, null)
            ->filter(function ($row) use ($itemId) {
                if (! in_array('reservations_vs_on_order', $row->highlight_reasons ?? [], true)) {
                    return false;
                }
                if ($itemId !== null && $itemId > 0 && (int) $row->item_id !== $itemId) {
                    return false;
                }

                return true;
            })
            ->map(fn ($row) => (object) [
                'item_id' => (int) $row->item_id,
                'warehouse_id' => (int) $row->warehouse_id,
                'item_code' => (string) $row->item_code,
                'warehouse_name' => (string) $row->warehouse_name,
                'aria_on_order' => (float) $row->aria_on_order,
                'reservations_sum' => (float) $row->reservations_sum,
                'delta' => (float) $row->reservations_vs_on_order_diff,
            ])
            ->values();
    }

    /**
     * Compare on_order / reservation state for SKUs touched by the last N native marketplace SELL posts.
     *
     * @return array{
     *     recent_native_posts: int,
     *     order_refs: list<string>,
     *     sql: string,
     *     bindings: list<mixed>,
     * }
     */
    public function recentNativePostsQuerySql(int $recentPosts): array
    {
        $query = $this->recentNativePostedOrdersQuery($recentPosts);

        return [
            'recent_native_posts' => $recentPosts,
            'order_refs' => [],
            'sql' => $query->toSql(),
            'bindings' => $query->getBindings(),
        ];
    }

    /**
     * @return Collection<int, object{
     *     item_id: int,
     *     warehouse_id: int,
     *     item_code: string,
     *     jubelio_item_id: int,
     *     warehouse_name: string,
     *     current_on_order: float,
     *     reservation_sum: float,
     *     stale_from_recent_posts_qty: float,
     *     delta: float,
     *     highlight: bool,
     *     highlight_reasons: list<string>,
     * }>
     */
    public function buildRecentNativePostRows(
        int $recentPosts = 500,
        ?int $warehouseId = null,
    ): Collection {
        if (! Schema::hasTable('marketplace_channel_orders')
            || ! Schema::hasTable('marketplace_on_order_reservations')) {
            return collect();
        }

        $recentPosts = max(1, $recentPosts);
        $recentOrders = $this->recentNativePostedOrdersQuery($recentPosts)->get();
        if ($recentOrders->isEmpty()) {
            return collect();
        }

        $orderKeys = $recentOrders->map(fn ($row) => [
            'channel' => (string) $row->channel,
            'order_ref' => (string) $row->order_ref,
        ])->all();

        $staleByPair = $this->staleReservationSumForOrderKeys($orderKeys, $warehouseId);
        $txnPairKeys = $this->pairKeysFromRecentSellTransactions($recentOrders, $warehouseId);
        $allPairKeys = array_values(array_unique(array_merge(
            array_keys($staleByPair),
            $txnPairKeys,
        )));
        if ($allPairKeys === []) {
            return collect();
        }

        $reservationSums = $this->reservationSumByPair();
        $pairMeta = $this->fetchPairMetaForKeys($allPairKeys, $warehouseId);

        $rows = collect();
        foreach ($allPairKeys as $key) {
            $staleQty = (float) ($staleByPair[$key] ?? 0);
            [$itemId, $whId] = array_map('intval', explode(':', $key, 2));
            $meta = $pairMeta[$key] ?? null;
            if ($meta === null) {
                continue;
            }

            $currentOnOrder = (float) ($meta->current_on_order ?? 0);
            $reservationSum = (float) ($reservationSums[$key] ?? 0);
            $delta = $currentOnOrder - $reservationSum;

            $reasons = [];
            if (abs($delta) > self::QTY_EPSILON) {
                $reasons[] = 'ledger_vs_column';
            }
            if ($staleQty > self::QTY_EPSILON) {
                $reasons[] = 'stale_after_native_post';
            }

            $rows->push((object) [
                'item_id' => $itemId,
                'warehouse_id' => $whId,
                'item_code' => (string) ($meta->item_code ?? ''),
                'jubelio_item_id' => (int) ($meta->jubelio_item_id ?? 0),
                'warehouse_name' => (string) ($meta->warehouse_name ?? ''),
                'current_on_order' => $currentOnOrder,
                'reservation_sum' => $reservationSum,
                'stale_from_recent_posts_qty' => $staleQty,
                'delta' => $delta,
                'highlight' => $reasons !== [],
                'highlight_reasons' => $reasons,
            ]);
        }

        return $rows->filter(fn ($row) => $row->highlight)->values();
    }

    private function recentNativePostedOrdersQuery(int $limit): Builder
    {
        $query = DB::table('marketplace_channel_orders as o')
            ->join('transactions as t', function ($join) {
                $join->on('t.id', '=', 'o.posted_transaction_id')
                    ->where('t.type', '=', Transaction::TYPE_SELL)
                    ->where('t.submit_type', '=', Transaction::SUBMIT_TYPE_MARKETPLACE);
            })
            ->where('o.posted_transaction_id', '>', 0)
            ->select([
                'o.channel',
                'o.order_ref',
                'o.posted_transaction_id',
                'o.posted_at',
                't.date as transaction_date',
            ]);

        if (Schema::hasColumn('marketplace_channel_orders', 'native_marketplace_posted')) {
            $query->where('o.native_marketplace_posted', true);
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'posted_at')) {
            $query->orderByDesc('o.posted_at');
        }
        $query->orderByDesc('o.posted_transaction_id');

        return $query->limit($limit);
    }

    /**
     * @param  list<array{channel: string, order_ref: string}>  $orderKeys
     * @return array<string, float>
     */
    private function staleReservationSumForOrderKeys(array $orderKeys, ?int $warehouseId): array
    {
        if ($orderKeys === []) {
            return [];
        }

        $query = DB::table('marketplace_on_order_reservations as r')
            ->select([
                'r.warehouse_id',
                'r.item_id',
                DB::raw('SUM(r.qty) as stale_qty'),
            ])
            ->where(function ($outer) use ($orderKeys) {
                foreach ($orderKeys as $key) {
                    $outer->orWhere(function ($q) use ($key) {
                        $q->where('r.channel', $key['channel'])
                            ->where('r.order_ref', $key['order_ref']);
                    });
                }
            })
            ->groupBy('r.warehouse_id', 'r.item_id');

        if ($warehouseId !== null && $warehouseId > 0) {
            $query->where('r.warehouse_id', $warehouseId);
        }

        $out = [];
        foreach ($query->get() as $row) {
            $pairKey = (int) $row->item_id.':'.(int) $row->warehouse_id;
            $out[$pairKey] = (float) ($row->stale_qty ?? 0);
        }

        return $out;
    }

    /**
     * @param  Collection<int, object>  $recentOrders
     * @return list<string>
     */
    private function pairKeysFromRecentSellTransactions(Collection $recentOrders, ?int $warehouseId): array
    {
        $txnIds = $recentOrders
            ->pluck('posted_transaction_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($txnIds === [] || ! Schema::hasTable('transaction_details')) {
            return [];
        }

        $query = DB::table('transaction_details as td')
            ->join('transactions as t', 't.id', '=', 'td.transaction_id')
            ->whereIn('td.transaction_id', $txnIds)
            ->where('t.type', Transaction::TYPE_SELL)
            ->where('t.submit_type', Transaction::SUBMIT_TYPE_MARKETPLACE)
            ->select(['td.item_id', 't.sender_id as warehouse_id'])
            ->distinct();

        if ($warehouseId !== null && $warehouseId > 0) {
            $query->where('t.sender_id', $warehouseId);
        }

        $keys = [];
        foreach ($query->get() as $row) {
            $keys[] = (int) $row->item_id.':'.(int) $row->warehouse_id;
        }

        return $keys;
    }

    /**
     * @param  list<string>  $pairKeys item_id:warehouse_id
     * @return array<string, object{item_code: string, jubelio_item_id: int, warehouse_name: string, current_on_order: float}>
     */
    private function fetchPairMetaForKeys(array $pairKeys, ?int $warehouseId): array
    {
        if ($pairKeys === []) {
            return [];
        }

        $itemIds = [];
        $warehouseIds = [];
        foreach ($pairKeys as $key) {
            [$itemId, $whId] = array_map('intval', explode(':', $key, 2));
            $itemIds[$itemId] = true;
            $warehouseIds[$whId] = true;
        }

        $query = DB::table('warehouse_item as wi')
            ->join('items', 'items.id', '=', 'wi.item_id')
            ->join('customers as wh', 'wh.id', '=', 'wi.warehouse_id')
            ->whereIn('wi.item_id', array_keys($itemIds))
            ->whereIn('wi.warehouse_id', array_keys($warehouseIds));

        if (Schema::hasColumn('warehouse_item', 'on_order')) {
            $query->addSelect('wi.on_order as current_on_order');
        } else {
            $query->selectRaw('0 as current_on_order');
        }

        $query->addSelect([
            'wi.item_id',
            'wi.warehouse_id',
            'items.code as item_code',
            'items.jubelio_item_id',
            'wh.name as warehouse_name',
        ]);

        if ($warehouseId !== null && $warehouseId > 0) {
            $query->where('wi.warehouse_id', $warehouseId);
        }

        $out = [];
        foreach ($query->get() as $row) {
            $key = (int) $row->item_id.':'.(int) $row->warehouse_id;
            if (! in_array($key, $pairKeys, true)) {
                continue;
            }
            $out[$key] = $row;
        }

        return $out;
    }

    private function warehousePairsQuery(?int $warehouseId = null): Builder
    {
        $query = DB::table('warehouse_item')
            ->join('items', 'items.id', '=', 'warehouse_item.item_id')
            ->join('customers as wh', 'wh.id', '=', 'warehouse_item.warehouse_id')
            ->where('items.jubelio_item_id', '>', 0)
            ->select([
                'warehouse_item.item_id',
                'warehouse_item.warehouse_id',
                'items.code as item_code',
                'items.jubelio_item_id',
                'wh.name as warehouse_name',
                'warehouse_item.quantity as aria_physical',
            ]);

        if (Schema::hasColumn('warehouse_item', 'on_order')) {
            $query->addSelect('warehouse_item.on_order as aria_on_order');
        } else {
            $query->selectRaw('0 as aria_on_order');
        }

        if ($warehouseId !== null && $warehouseId > 0) {
            $query->where('warehouse_item.warehouse_id', $warehouseId);
        }

        return $query->orderBy('warehouse_item.warehouse_id')->orderBy('warehouse_item.item_id');
    }

    /**
     * @param  list<int>  $warehouseIds
     */
    private function fetchWarehousePairs(array $warehouseIds, ?int $limit): Collection
    {
        if ($warehouseIds === []) {
            return collect();
        }

        $query = $this->warehousePairsQuery(null)
            ->whereIn('warehouse_item.warehouse_id', $warehouseIds);

        if ($limit !== null && $limit > 0) {
            $query->limit($limit);
        }

        return $query->get();
    }

    private function reservationSumQuery(): Builder
    {
        return DB::table('marketplace_on_order_reservations')
            ->select([
                'warehouse_id',
                'item_id',
                DB::raw('SUM(qty) as reservations_sum'),
            ])
            ->groupBy('warehouse_id', 'item_id');
    }

    /**
     * @return array<string, float>
     */
    private function reservationSumByPair(): array
    {
        if (! Schema::hasTable('marketplace_on_order_reservations')) {
            return [];
        }

        $out = [];
        foreach ($this->reservationSumQuery()->get() as $row) {
            $key = (int) $row->item_id.':'.(int) $row->warehouse_id;
            $out[$key] = (float) ($row->reservations_sum ?? 0);
        }

        return $out;
    }

    /**
     * @return array<string, float>
     */
    private function staleReservationSumByPair(): array
    {
        if (! Schema::hasTable('marketplace_on_order_reservations')
            || ! Schema::hasTable('marketplace_channel_orders')) {
            return [];
        }

        $query = DB::table('marketplace_on_order_reservations as r')
            ->join('marketplace_channel_orders as o', function ($join) {
                $join->on('o.channel', '=', 'r.channel')
                    ->on('o.order_ref', '=', 'r.order_ref');
            })
            ->where(function ($q) {
                $q->where('o.posted_transaction_id', '>', 0);
                if (Schema::hasColumn('marketplace_channel_orders', 'posted_at')) {
                    $q->orWhereNotNull('o.posted_at');
                }
            })
            ->select([
                'r.warehouse_id',
                'r.item_id',
                DB::raw('SUM(r.qty) as stale_qty'),
            ])
            ->groupBy('r.warehouse_id', 'r.item_id');

        $out = [];
        foreach ($query->get() as $row) {
            $key = (int) $row->item_id.':'.(int) $row->warehouse_id;
            $out[$key] = (float) ($row->stale_qty ?? 0);
        }

        return $out;
    }

    /**
     * @param  Collection<int, object>  $pairs
     * @param  Collection<int|string, Jubeliosync>  $syncByWarehouse
     * @param  callable(list<int|string>): array<int|string, array<string, mixed>>  $fetchStocksIndexed
     * @return array<string, array{on_hand: float, on_order: float, available: float}>
     */
    private function resolveJubelioQuantitiesForPairs(
        Collection $pairs,
        Collection $syncByWarehouse,
        callable $fetchStocksIndexed,
    ): array {
        $jubelioIds = $pairs->pluck('jubelio_item_id')->unique()->filter()->values()->all();
        if ($jubelioIds === []) {
            return [];
        }

        $stocksByJubelioId = $fetchStocksIndexed($jubelioIds);
        $out = [];

        foreach ($pairs as $pair) {
            $whId = (int) $pair->warehouse_id;
            $jubelioItemId = (int) ($pair->jubelio_item_id ?? 0);
            if ($jubelioItemId <= 0) {
                continue;
            }

            $sync = $syncByWarehouse->get($whId);
            if ($sync === null) {
                continue;
            }

            $locationStock = $this->stockCheckService->locationStockFor(
                $stocksByJubelioId[$jubelioItemId] ?? null,
                (int) $sync->jubelio_location_id,
            );
            if ($locationStock === null) {
                continue;
            }

            $quantities = $this->stockCheckService->resolveLocationQuantities($locationStock);
            $key = (int) $pair->item_id.':'.$whId;
            $out[$key] = [
                'on_hand' => $quantities['on_hand'],
                'on_order' => $quantities['on_order'],
                'available' => $quantities['available'],
            ];
        }

        return $out;
    }
}