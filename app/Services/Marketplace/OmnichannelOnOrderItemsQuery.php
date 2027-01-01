<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only list of marketplace on_order reservation rows (ledger).
 */
class OmnichannelOnOrderItemsQuery
{
    /** `payment` filter value: only stock held by orders that still wait for payment. */
    public const PAYMENT_UNPAID = 'unpaid';

    /**
     * @return array{
     *   channel: string,
     *   order_ref: string,
     *   sku: string,
     *   warehouse_id: int,
     *   payment: string,
     *   per_page: int,
     * }
     */
    public function parseFilters(\Illuminate\Http\Request $request): array
    {
        return [
            'channel' => strtolower(trim((string) $request->query('channel', 'all'))),
            'order_ref' => trim((string) $request->query('order_ref', '')),
            'sku' => trim((string) $request->query('sku', '')),
            'warehouse_id' => max(0, (int) $request->query('warehouse_id', 0)),
            'payment' => strtolower(trim((string) $request->query('payment', ''))) === self::PAYMENT_UNPAID
                ? self::PAYMENT_UNPAID
                : '',
            'per_page' => max(5, min(100, (int) $request->query('per_page', 50))),
        ];
    }

    /**
     * Same orders as the Belum Dibayar tab of Current orders: `UNPAID` on every channel.
     */
    public static function orderIsUnpaid(?string $orderStatus): bool
    {
        return MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($orderStatus) === 'UNPAID';
    }

    public function tableReady(): bool
    {
        return Schema::hasTable('marketplace_on_order_reservations');
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginate(array $filters): LengthAwarePaginator
    {
        $query = $this->baseQuery($filters);

        $select = [
            'r.id',
            'r.channel',
            'r.order_ref',
            'r.warehouse_id',
            'r.item_id',
            'r.qty',
            'r.created_at',
            'r.updated_at',
            'i.code as item_code',
            'i.name as item_name',
            'wh.name as warehouse_name',
        ];

        if (Schema::hasTable('marketplace_channel_orders')) {
            $select = array_merge($select, [
                'o.shop_ref',
                'o.order_status',
                'o.commerce_platform',
                'o.aria_warehouse_id',
            ]);
        }

        return $query
            ->select($select)
            ->orderByDesc('r.updated_at')
            ->orderByDesc('r.id')
            ->paginate($filters['per_page'])
            ->withQueryString();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{reservation_lines: int, total_qty: float, distinct_items: int, distinct_orders: int}
     */
    public function stats(array $filters): array
    {
        $base = $this->baseQuery($filters);

        $orderPairKey = DB::connection()->getDriverName() === 'sqlite'
            ? "r.channel || ':' || r.order_ref"
            : "CONCAT(r.channel, ':', r.order_ref)";

        $row = (clone $base)
            ->selectRaw('COUNT(*) as reservation_lines')
            ->selectRaw('COALESCE(SUM(r.qty), 0) as total_qty')
            ->selectRaw('COUNT(DISTINCT r.item_id) as distinct_items')
            ->selectRaw("COUNT(DISTINCT {$orderPairKey}) as distinct_orders")
            ->first();

        return [
            'reservation_lines' => (int) ($row->reservation_lines ?? 0),
            'total_qty' => (float) ($row->total_qty ?? 0),
            'distinct_items' => (int) ($row->distinct_items ?? 0),
            'distinct_orders' => (int) ($row->distinct_orders ?? 0),
        ];
    }

    /**
     * Reservation rows for the pills: all, and those of orders that still wait for payment. Follows every
     * filter except `payment` itself, so each pill shows what a click on it lists.
     *
     * @param  array<string, mixed>  $filters
     * @return array{all: int, unpaid: int}
     */
    public function paymentCounts(array $filters): array
    {
        $filters['payment'] = '';

        $row = $this->baseQuery($filters)
            ->selectRaw('COUNT(*) as all_lines')
            ->selectRaw('COALESCE(SUM(CASE WHEN '.$this->unpaidPredicateSql().' THEN 1 ELSE 0 END), 0) as unpaid_lines')
            ->first();

        return [
            'all' => (int) ($row->all_lines ?? 0),
            'unpaid' => (int) ($row->unpaid_lines ?? 0),
        ];
    }

    /**
     * @return list<array{id: int, label: string}>
     */
    public function warehouseFilterOptions(): array
    {
        if (! $this->tableReady()) {
            return [];
        }

        $ids = DB::table('marketplace_on_order_reservations')
            ->where('qty', '>', 0)
            ->distinct()
            ->orderBy('warehouse_id')
            ->pluck('warehouse_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->values()
            ->all();

        if ($ids === []) {
            return [];
        }

        $names = Addrbook::query()
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->pluck('name', 'id');

        $options = [];
        foreach ($ids as $id) {
            $name = trim((string) ($names[$id] ?? ''));
            $options[] = [
                'id' => $id,
                'label' => $name !== '' ? $name : 'Gudang #'.$id,
            ];
        }

        return $options;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function baseQuery(array $filters): Builder
    {
        $query = DB::table('marketplace_on_order_reservations as r')
            ->leftJoin('items as i', 'i.id', '=', 'r.item_id')
            ->leftJoin('customers as wh', 'wh.id', '=', 'r.warehouse_id')
            ->where('r.qty', '>', 0);

        if (Schema::hasTable('marketplace_channel_orders')) {
            $query->leftJoin('marketplace_channel_orders as o', function ($join) {
                $join->on('o.channel', '=', 'r.channel')
                    ->on('o.order_ref', '=', 'r.order_ref');
            });
        }

        $this->applyFilters($query, $filters);

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        $channel = (string) ($filters['channel'] ?? 'all');
        if ($channel === 'tokopedia' && Schema::hasTable('marketplace_channel_orders')) {
            $query->whereRaw('UPPER(COALESCE(o.commerce_platform, "")) = ?', ['TOKOPEDIA']);
        } elseif ($channel === 'tiktok') {
            $query->where('r.channel', 'tiktok');
            if (Schema::hasTable('marketplace_channel_orders')) {
                $query->where(function (Builder $inner) {
                    $inner->whereNull('o.commerce_platform')
                        ->orWhere('o.commerce_platform', '')
                        ->orWhereRaw('UPPER(o.commerce_platform) != ?', ['TOKOPEDIA']);
                });
            }
        } elseif (in_array($channel, ['shopee', 'tiktok'], true)) {
            $query->where('r.channel', $channel);
        }

        $orderRef = (string) ($filters['order_ref'] ?? '');
        if ($orderRef !== '') {
            $needle = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $orderRef).'%';
            $query->where('r.order_ref', 'like', $needle);
        }

        $sku = (string) ($filters['sku'] ?? '');
        if ($sku !== '') {
            $needle = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $sku).'%';
            $query->where(function (Builder $inner) use ($needle) {
                $inner->where('i.code', 'like', $needle)
                    ->orWhere('i.legacy_code', 'like', $needle);
                if (Schema::hasColumn('items', 'alias')) {
                    $inner->orWhere('i.alias', 'like', $needle);
                }
                $inner->orWhere('i.name', 'like', $needle);
            });
        }

        $warehouseId = (int) ($filters['warehouse_id'] ?? 0);
        if ($warehouseId > 0) {
            $query->where('r.warehouse_id', $warehouseId);
        }

        if (($filters['payment'] ?? '') === self::PAYMENT_UNPAID) {
            $query->whereRaw($this->unpaidPredicateSql());
        }
    }

    /** SQL twin of {@see orderIsUnpaid()}; false for every row while the orders table is missing. */
    private function unpaidPredicateSql(): string
    {
        return Schema::hasTable('marketplace_channel_orders')
            ? "UPPER(REPLACE(TRIM(COALESCE(o.order_status, '')), ' ', '_')) = 'UNPAID'"
            : '1 = 0';
    }
}
