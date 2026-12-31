<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\WarehouseItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Switchover tooling for "reserve moves quantity" ({@see MarketplaceOnOrderQtyMover}).
 *
 * - plan / convert: reservations made under the old rule (qty_moved < qty) take their units out of
 *   warehouse_item.quantity, one row at a time under the stock row lock. A row that is already
 *   converted has nothing left to take, so running it twice changes nothing.
 * - revert: every moved unit goes back to quantity (exact undo, driven by qty_moved).
 * - check: invariants that stay true while staff keep working — never a comparison of totals
 *   against an earlier snapshot, because sales, cancels and transfers move stock in between.
 *
 * Rows whose order already posted its SELL, or was cancelled before leaving the warehouse, are
 * leftovers: they are listed (and optionally cleaned with the existing release services), never converted.
 */
class OmnichannelOnOrderQtyConversionService
{
    public const ACTION_CONVERT = 'convert';

    public const ACTION_ALREADY = 'already_moved';

    public const ACTION_STALE_POSTED = 'stale_sell_posted';

    public const ACTION_STALE_CANCELLED = 'stale_cancelled';

    public const ACTION_SKIP_NOT_PHYSICAL = 'skip_not_physical_or_service';

    public const LOG_DIR = 'omnichannel/on-order-qty';

    public function __construct(
        private MarketplaceOnOrderQtyMover $mover,
        private OmnichannelOnOrderQtyMoveSettings $settings,
        private MarketplaceSellPostGuard $sellPostGuard,
        private OmnichannelPostSellEligibility $sellEligibility,
        private MarketplaceOnOrderCancelRelease $cancelRelease,
        private OmnichannelOnOrderStaleReservationRelease $staleRelease,
        private OmnichannelOnOrderReconcileService $reconcile,
    ) {}

    public function ready(): bool
    {
        return $this->mover->columnReady();
    }

    public function switchEnabled(): bool
    {
        return $this->settings->enabled();
    }

    /**
     * Dry-run view of every open reservation: what a conversion would do, simulated per stock row
     * so two orders cannot both be promised the same last unit.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function plan(?int $warehouseId = null, ?int $itemId = null, ?int $limit = null): Collection
    {
        $rows = collect();
        if (! $this->ready()) {
            return $rows;
        }

        $simulatedShelf = [];
        $orderCache = [];
        $physicalCache = [];
        $itemCache = [];

        foreach ($this->reservationQuery($warehouseId, $itemId)->cursor() as $reservation) {
            if ($limit !== null && $rows->count() >= $limit) {
                break;
            }

            $whId = (int) $reservation->warehouse_id;
            $itId = (int) $reservation->item_id;
            $qty = max(0.0, (float) $reservation->qty);
            $moved = max(0.0, (float) $reservation->qty_moved);
            $want = round($qty - $moved, 2);
            $pairKey = $whId.':'.$itId;

            $item = $itemCache[$itId] ??= Item::query()->find($itId);
            $physical = $physicalCache[$whId] ??= Addrbook::withTrashed()
                ->whereKey($whId)
                ->where('type', Addrbook::TYPE_WAREHOUSE)
                ->exists();

            $orderKey = $reservation->channel.'|'.$reservation->order_ref;
            if (! array_key_exists($orderKey, $orderCache)) {
                $orderCache[$orderKey] = MarketplaceChannelOrder::query()
                    ->where('channel', (string) $reservation->channel)
                    ->where('order_ref', (string) $reservation->order_ref)
                    ->first();
            }
            $order = $orderCache[$orderKey];

            if (! array_key_exists($pairKey, $simulatedShelf)) {
                $simulatedShelf[$pairKey] = (float) (WarehouseItem::query()
                    ->where('warehouse_id', $whId)
                    ->where('item_id', $itId)
                    ->value('quantity') ?? 0);
            }

            $action = self::ACTION_CONVERT;
            $take = 0.0;
            if (! $physical || $item === null || ! $item->tracksInventory()) {
                $action = self::ACTION_SKIP_NOT_PHYSICAL;
            } elseif ($order !== null && $this->sellPostGuard->nativeAlreadyPosted($order)) {
                $action = self::ACTION_STALE_POSTED;
            } elseif ($order !== null
                && $this->sellEligibility->orderIsCancelled($order)
                && ! $this->cancelRelease->shouldSkipCancelRelease($order)) {
                $action = self::ACTION_STALE_CANCELLED;
            } elseif ($want <= MarketplaceOnOrderQtyMover::EPSILON) {
                $action = self::ACTION_ALREADY;
            } else {
                $take = round(min($want, max(0.0, $simulatedShelf[$pairKey])), 2);
                $simulatedShelf[$pairKey] -= $take;
            }

            $rows->push([
                'reservation_id' => (int) $reservation->id,
                'channel' => (string) $reservation->channel,
                'order_ref' => (string) $reservation->order_ref,
                'order_status' => $order?->order_status,
                'warehouse_id' => $whId,
                'item_id' => $itId,
                'sku' => $item?->code,
                'qty' => $qty,
                'qty_moved' => $moved,
                'action' => $action,
                'would_take' => $take,
                'short' => $action === self::ACTION_CONVERT ? round($want - $take, 2) : 0.0,
            ]);
        }

        return $rows;
    }

    /**
     * Convert planned rows for real. Each row is re-read and moved under the stock row lock, so
     * orders that posted or cancelled since the plan simply have nothing (or no row) left to take.
     *
     * @return array{converted: int, units_taken: float, short_rows: int, units_short: float, stale_cleaned: int, log_path: ?string, lines: list<array<string, mixed>>}
     */
    public function convert(?int $warehouseId = null, ?int $itemId = null, ?int $limit = null, bool $cleanStale = false): array
    {
        $stats = [
            'converted' => 0,
            'units_taken' => 0.0,
            'short_rows' => 0,
            'units_short' => 0.0,
            'stale_cleaned' => 0,
            'log_path' => null,
            'lines' => [],
        ];

        foreach ($this->plan($warehouseId, $itemId, $limit) as $planned) {
            if (in_array($planned['action'], [self::ACTION_STALE_POSTED, self::ACTION_STALE_CANCELLED], true)) {
                if ($cleanStale && $this->cleanStaleRow($planned)) {
                    $stats['stale_cleaned']++;
                    $stats['lines'][] = $this->logLine($planned, 'stale_cleaned', null);
                }

                continue;
            }

            if ($planned['action'] !== self::ACTION_CONVERT) {
                continue;
            }

            $reservation = MarketplaceOnOrderReservation::query()->find($planned['reservation_id']);
            if ($reservation === null) {
                continue;
            }

            $detail = $this->mover->topUpDetailed($reservation);
            $fresh = $reservation->fresh();
            $shortNow = $fresh !== null
                ? round(max(0.0, (float) $fresh->qty - (float) $fresh->qty_moved), 2)
                : 0.0;

            if ($detail['taken'] > MarketplaceOnOrderQtyMover::EPSILON) {
                $stats['converted']++;
                $stats['units_taken'] += $detail['taken'];
            }
            if ($shortNow > MarketplaceOnOrderQtyMover::EPSILON) {
                $stats['short_rows']++;
                $stats['units_short'] += $shortNow;
                // Show "Stok kurang" on the order list for this order.
                app(MarketplaceChannelOrderWorkflowResolver::class)
                    ->refreshByOrderRef((string) $planned['channel'], (string) $planned['order_ref']);
            }

            if ($detail['taken'] > MarketplaceOnOrderQtyMover::EPSILON || $shortNow > MarketplaceOnOrderQtyMover::EPSILON) {
                $stats['lines'][] = $this->logLine($planned, 'convert', $detail + ['short_after' => $shortNow]);
            }
        }

        $stats['log_path'] = $this->writeLog('convert', $stats['lines']);

        return $stats;
    }

    /**
     * What a revert would give back (rows with qty_moved > 0).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function revertPlan(?int $warehouseId = null, ?int $itemId = null, ?int $limit = null): Collection
    {
        $rows = collect();
        if (! $this->ready()) {
            return $rows;
        }

        $query = $this->reservationQuery($warehouseId, $itemId)
            ->where('qty_moved', '>', MarketplaceOnOrderQtyMover::EPSILON);

        foreach ($query->cursor() as $reservation) {
            if ($limit !== null && $rows->count() >= $limit) {
                break;
            }

            $rows->push([
                'reservation_id' => (int) $reservation->id,
                'channel' => (string) $reservation->channel,
                'order_ref' => (string) $reservation->order_ref,
                'order_status' => null,
                'warehouse_id' => (int) $reservation->warehouse_id,
                'item_id' => (int) $reservation->item_id,
                'sku' => Item::query()->whereKey((int) $reservation->item_id)->value('code'),
                'qty' => (float) $reservation->qty,
                'qty_moved' => (float) $reservation->qty_moved,
                'action' => 'revert',
                'would_give_back' => (float) $reservation->qty_moved,
            ]);
        }

        return $rows;
    }

    /**
     * Give every moved unit back to quantity. Only sensible with the switch off (otherwise new
     * orders keep moving); the command enforces that.
     *
     * @return array{reverted: int, units_given_back: float, log_path: ?string, lines: list<array<string, mixed>>}
     */
    public function revert(?int $warehouseId = null, ?int $itemId = null, ?int $limit = null): array
    {
        $stats = ['reverted' => 0, 'units_given_back' => 0.0, 'log_path' => null, 'lines' => []];

        foreach ($this->revertPlan($warehouseId, $itemId, $limit) as $planned) {
            $reservation = MarketplaceOnOrderReservation::query()->find($planned['reservation_id']);
            if ($reservation === null) {
                continue;
            }

            $detail = DB::transaction(function () use ($reservation): array {
                $stock = WarehouseItem::query()
                    ->where('warehouse_id', (int) $reservation->warehouse_id)
                    ->where('item_id', (int) $reservation->item_id)
                    ->lockForUpdate()
                    ->first();
                $before = $stock !== null ? (float) $stock->quantity : null;
                $movedBefore = (float) DB::table('marketplace_on_order_reservations')
                    ->where('id', $reservation->getKey())
                    ->value('qty_moved');
                $given = $this->mover->giveBack($reservation, $movedBefore);

                return [
                    'taken' => -$given,
                    'quantity_before' => $before,
                    'quantity_after' => $before !== null ? $before + $given : $given,
                    'moved_before' => $movedBefore,
                    'moved_after' => round($movedBefore - $given, 2),
                ];
            });

            if (-$detail['taken'] > MarketplaceOnOrderQtyMover::EPSILON) {
                $stats['reverted']++;
                $stats['units_given_back'] += -$detail['taken'];
                $stats['lines'][] = $this->logLine($planned, 'revert', $detail);
            }
        }

        $stats['log_path'] = $this->writeLog('revert', $stats['lines']);

        return $stats;
    }

    /**
     * Invariants that hold at any moment, whatever staff are doing meanwhile.
     *
     * @return array{ok: bool, rows_checked: int, units_moved: float, problems: list<array<string, mixed>>, notes: list<array<string, mixed>>}
     */
    public function check(?int $warehouseId = null, ?int $itemId = null): array
    {
        $problems = [];
        $notes = [];
        $rowsChecked = 0;
        $unitsMoved = 0.0;

        if (! $this->ready()) {
            return [
                'ok' => false,
                'rows_checked' => 0,
                'units_moved' => 0.0,
                'problems' => [['type' => 'column_missing', 'detail' => 'qty_moved column missing — run php artisan migrate.']],
                'notes' => [],
            ];
        }

        // 1. Per row: 0 <= qty_moved <= qty. Leftovers and not-yet-converted rows.
        foreach ($this->plan($warehouseId, $itemId) as $row) {
            $rowsChecked++;
            $unitsMoved += (float) $row['qty_moved'];

            if ($row['qty_moved'] > $row['qty'] + MarketplaceOnOrderQtyMover::EPSILON) {
                $problems[] = ['type' => 'moved_more_than_reserved'] + $row;

                continue;
            }

            if (in_array($row['action'], [self::ACTION_STALE_POSTED, self::ACTION_STALE_CANCELLED], true)) {
                $problems[] = ['type' => $row['action']] + $row;

                continue;
            }

            if ($row['action'] === self::ACTION_CONVERT) {
                $entry = [
                    'type' => $row['would_take'] > MarketplaceOnOrderQtyMover::EPSILON ? 'not_converted' : 'short_stock',
                ] + $row;
                // A short reservation is a real-world shortage, not a conversion fault.
                if ($entry['type'] === 'not_converted' && $this->switchEnabled()) {
                    $problems[] = $entry;
                } else {
                    $notes[] = $entry;
                }
            }
        }

        // 1b. A reservation sits in the gudang of its order (the order's gudang is locked; the
        // reservation follows it). Rows of already posted orders are reported as leftovers above.
        $misplaced = DB::table('marketplace_on_order_reservations as r')
            ->join('marketplace_channel_orders as o', function ($join): void {
                $join->on('o.channel', '=', 'r.channel')->on('o.order_ref', '=', 'r.order_ref');
            })
            ->where('o.aria_warehouse_id', '>', 0)
            ->whereColumn('o.aria_warehouse_id', '!=', 'r.warehouse_id')
            ->where(function ($q): void {
                $q->whereNull('o.posted_transaction_id')->orWhere('o.posted_transaction_id', '<=', 0);
            })
            ->when($warehouseId !== null, fn ($q) => $q->where('r.warehouse_id', $warehouseId))
            ->when($itemId !== null, fn ($q) => $q->where('r.item_id', $itemId))
            ->get(['r.id', 'r.channel', 'r.order_ref', 'r.warehouse_id', 'r.item_id', 'r.qty', 'r.qty_moved', 'o.aria_warehouse_id']);
        foreach ($misplaced as $row) {
            $problems[] = [
                'type' => 'reservation_not_in_order_warehouse',
                'reservation_id' => (int) $row->id,
                'channel' => (string) $row->channel,
                'order_ref' => (string) $row->order_ref,
                'warehouse_id' => (int) $row->warehouse_id,
                'order_warehouse_id' => (int) $row->aria_warehouse_id,
                'item_id' => (int) $row->item_id,
                'qty' => (float) $row->qty,
                'qty_moved' => (float) $row->qty_moved,
            ];
        }

        // 2. Per gudang + item: on_order equals the active ledger (existing drift report).
        if ($this->reconcile->ready()) {
            foreach ($this->reconcile->buildDriftRows($warehouseId, $itemId) as $drift) {
                $problems[] = ['type' => 'on_order_differs_from_ledger'] + (array) $drift;
            }
        }

        // 3. Per gudang + item: moved units never exceed on_order, quantity never negative.
        $pairs = DB::table('marketplace_on_order_reservations as r')
            ->join((new Addrbook)->getTable().' as a', 'a.id', '=', 'r.warehouse_id')
            ->leftJoin('warehouse_item as wi', function ($join): void {
                $join->on('wi.warehouse_id', '=', 'r.warehouse_id')->on('wi.item_id', '=', 'r.item_id');
            })
            ->where('a.type', Addrbook::TYPE_WAREHOUSE)
            ->when($warehouseId !== null, fn ($q) => $q->where('r.warehouse_id', $warehouseId))
            ->when($itemId !== null, fn ($q) => $q->where('r.item_id', $itemId))
            ->groupBy('r.warehouse_id', 'r.item_id', 'wi.quantity', 'wi.on_order')
            ->get([
                'r.warehouse_id',
                'r.item_id',
                'wi.quantity',
                'wi.on_order',
                DB::raw('SUM(r.qty_moved) as moved_sum'),
            ]);

        foreach ($pairs as $pair) {
            $moved = (float) $pair->moved_sum;
            if ($moved > (float) ($pair->on_order ?? 0) + MarketplaceOnOrderQtyMover::EPSILON) {
                $problems[] = [
                    'type' => 'moved_more_than_on_order',
                    'warehouse_id' => (int) $pair->warehouse_id,
                    'item_id' => (int) $pair->item_id,
                    'on_order' => (float) ($pair->on_order ?? 0),
                    'moved_sum' => $moved,
                ];
            }
            if ((float) ($pair->quantity ?? 0) < -MarketplaceOnOrderQtyMover::EPSILON) {
                $problems[] = [
                    'type' => 'negative_quantity',
                    'warehouse_id' => (int) $pair->warehouse_id,
                    'item_id' => (int) $pair->item_id,
                    'quantity' => (float) $pair->quantity,
                ];
            }
        }

        return [
            'ok' => $problems === [],
            'rows_checked' => $rowsChecked,
            'units_moved' => round($unitsMoved, 2),
            'problems' => $problems,
            'notes' => $notes,
        ];
    }

    /**
     * @param  array<string, mixed>  $planned
     */
    private function cleanStaleRow(array $planned): bool
    {
        $order = MarketplaceChannelOrder::query()
            ->where('channel', $planned['channel'])
            ->where('order_ref', $planned['order_ref'])
            ->first();
        if ($order === null) {
            return false;
        }

        if ($planned['action'] === self::ACTION_STALE_POSTED) {
            return (bool) ($this->staleRelease->releaseForPostedOrder($order)['released'] ?? false);
        }

        $this->cancelRelease->releaseForOrder((string) $planned['channel'], (string) $planned['order_ref']);

        return ! MarketplaceOnOrderReservation::query()->whereKey($planned['reservation_id'])->exists();
    }

    private function reservationQuery(?int $warehouseId, ?int $itemId)
    {
        return MarketplaceOnOrderReservation::query()
            ->when($warehouseId !== null && $warehouseId > 0, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->when($itemId !== null && $itemId > 0, fn ($q) => $q->where('item_id', $itemId))
            ->orderBy('warehouse_id')
            ->orderBy('item_id')
            ->orderBy('id');
    }

    /**
     * @param  array<string, mixed>  $planned
     * @param  array<string, mixed>|null  $detail
     * @return array<string, mixed>
     */
    private function logLine(array $planned, string $event, ?array $detail): array
    {
        return [
            'event' => $event,
            'reservation_id' => $planned['reservation_id'],
            'channel' => $planned['channel'],
            'order_ref' => $planned['order_ref'],
            'warehouse_id' => $planned['warehouse_id'],
            'item_id' => $planned['item_id'],
            'sku' => $planned['sku'],
            'reserved_qty' => $planned['qty'],
            'moved_before' => $detail['moved_before'] ?? $planned['qty_moved'],
            'moved_after' => $detail['moved_after'] ?? null,
            'quantity_before' => $detail['quantity_before'] ?? null,
            'quantity_after' => $detail['quantity_after'] ?? null,
            'units' => isset($detail['taken']) ? abs((float) $detail['taken']) : null,
            'short_after' => $detail['short_after'] ?? null,
        ];
    }

    /**
     * One CSV per run under storage/app: the before / after of every row touched, read under the
     * same lock as the move itself.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function writeLog(string $kind, array $lines): ?string
    {
        if ($lines === []) {
            return null;
        }

        $path = self::LOG_DIR.'/'.$kind.'-'.now()->format('Ymd-His').'-'.substr(bin2hex(random_bytes(3)), 0, 6).'.csv';
        $handle = fopen('php://temp', 'w+');
        fputcsv($handle, array_keys($lines[0]));
        foreach ($lines as $line) {
            fputcsv($handle, $line);
        }
        rewind($handle);
        Storage::disk('local')->put($path, stream_get_contents($handle));
        fclose($handle);

        return $path;
    }
}
