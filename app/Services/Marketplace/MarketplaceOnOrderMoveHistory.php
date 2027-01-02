<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceOnOrderMove;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Support\OmnichannelChannelOrderDetailUrl;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\LostConnectionDetector;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * History of reserved units ({@see MarketplaceOnOrderMove}): one line for every take and give-back
 * that {@see MarketplaceOnOrderQtyMover} does.
 *
 * History only. Nothing here changes warehouse_item.quantity, on_order or a reservation, and nothing
 * reads a line to decide stock. A line is written inside the mover's own database transaction, after
 * the stock row and the reservation row are locked, so its numbers were true at that moment:
 *
 * - quantity_before / quantity_after: warehouse_item.quantity of the stock row.
 * - held_before / held_after: units this order line holds out of quantity (its qty_moved).
 *
 * warehouse_item.on_order is NOT on a line: it is still recalculated from the reservations after each
 * change ({@see MarketplaceOnOrderLedgerSync}) and also counts units an order wants but could not take.
 * The units all orders hold in one gudang are derived when the history is shown
 * ({@see pageForItem()}), walking back from the reservations as they are now.
 *
 * Writing a line never takes a lock on another table and never reads with a lock, so it cannot add a
 * new way for two processes to wait on each other.
 */
class MarketplaceOnOrderMoveHistory
{
    public const TABLE = 'marketplace_on_order_moves';

    private static ?bool $tableReady = null;

    /** @var list<array{reason: string, transaction_id: ?int}> */
    private static array $context = [];

    public static function flushCache(): void
    {
        self::$tableReady = null;
        self::$context = [];
    }

    public function ready(): bool
    {
        // Cache only a positive answer: a long-running worker must notice the table after migrate.
        if (self::$tableReady !== true) {
            self::$tableReady = Schema::hasTable(self::TABLE);
        }

        return self::$tableReady === true;
    }

    /**
     * Run $callback; every line written meanwhile carries $reason (and the SELL it belongs to).
     * The innermost call wins, so a cancel inside a correction command is still a cancel.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function within(string $reason, callable $callback, ?int $transactionId = null): mixed
    {
        self::$context[] = [
            'reason' => $reason,
            'transaction_id' => $transactionId !== null && $transactionId > 0 ? $transactionId : null,
        ];

        try {
            return $callback();
        } finally {
            array_pop(self::$context);
        }
    }

    /**
     * One line for a take (units > 0) or a give-back (units < 0). Called by the mover only, inside its
     * transaction and under its locks.
     *
     * A line that cannot be written must never stop the stock move itself: the error is logged and the
     * check reports the missing line. A deadlock or a lost connection is different, the database has
     * already undone the whole transaction then, so that error goes on to the caller.
     */
    public function record(
        MarketplaceOnOrderReservation $reservation,
        int $warehouseId,
        int $itemId,
        float $units,
        ?float $quantityBefore,
        ?float $quantityAfter,
        float $heldBefore,
        float $heldAfter,
        string $defaultReason,
    ): void {
        if (abs($units) <= MarketplaceOnOrderQtyMover::EPSILON || ! $this->ready()) {
            return;
        }

        $context = self::$context === [] ? null : self::$context[count(self::$context) - 1];

        try {
            DB::table(self::TABLE)->insert([
                'reservation_id' => $reservation->getKey(),
                'channel' => strtolower(trim((string) $reservation->channel)),
                'order_ref' => trim((string) $reservation->order_ref),
                'warehouse_id' => $warehouseId,
                'item_id' => $itemId,
                'units' => round($units, 2),
                'reason' => $context['reason'] ?? $defaultReason,
                'quantity_before' => $quantityBefore === null ? null : round($quantityBefore, 2),
                'quantity_after' => $quantityAfter === null ? null : round($quantityAfter, 2),
                'held_before' => round($heldBefore, 2),
                'held_after' => round($heldAfter, 2),
                'transaction_id' => $context['transaction_id'] ?? null,
                'user_id' => $this->currentUserId(),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            if ((new ConcurrencyErrorDetector)->causedByConcurrencyError($e)
                || (new LostConnectionDetector)->causedByLostConnection($e)) {
                throw $e;
            }

            Log::error('Omnichannel on_order history: a line could not be written (the stock move itself went through)', [
                'reservation_id' => $reservation->getKey(),
                'channel' => $reservation->channel,
                'order_ref' => $reservation->order_ref,
                'warehouse_id' => $warehouseId,
                'item_id' => $itemId,
                'units' => $units,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Reservations that hold units but have no line yet (they took their units before the history
     * existed): one "opening" line each, so every held unit is in the history.
     *
     * Each reservation is read again under the same locks and in the same order as the mover (stock
     * row, then reservation row), so an order that is sold or cancelled at the same moment is either
     * seen before or after, never half. Running it twice writes nothing the second time.
     *
     * @return array{ready: bool, reservations: int, units: float, written: int, lines: list<array{reservation_id: int, channel: string, order_ref: string, warehouse_id: int, item_id: int, units: float}>}
     */
    public function writeOpeningLines(bool $execute, ?int $warehouseId = null, ?int $itemId = null): array
    {
        $result = ['ready' => $this->ready(), 'reservations' => 0, 'units' => 0.0, 'written' => 0, 'lines' => []];
        if (! $result['ready'] || ! app(MarketplaceOnOrderQtyMover::class)->columnReady()) {
            $result['ready'] = false;

            return $result;
        }

        $candidates = DB::table('marketplace_on_order_reservations as r')
            ->where('r.qty_moved', '>', 0)
            ->whereNotExists(fn ($q) => $q->from(self::TABLE.' as m')->whereColumn('m.reservation_id', 'r.id'))
            ->when($warehouseId !== null, fn ($q) => $q->where('r.warehouse_id', $warehouseId))
            ->when($itemId !== null, fn ($q) => $q->where('r.item_id', $itemId))
            ->orderBy('r.id')
            ->get(['r.id', 'r.channel', 'r.order_ref', 'r.warehouse_id', 'r.item_id', 'r.qty_moved']);

        foreach ($candidates as $candidate) {
            $line = [
                'reservation_id' => (int) $candidate->id,
                'channel' => (string) $candidate->channel,
                'order_ref' => (string) $candidate->order_ref,
                'warehouse_id' => (int) $candidate->warehouse_id,
                'item_id' => (int) $candidate->item_id,
                'units' => round((float) $candidate->qty_moved, 2),
            ];

            if ($execute) {
                $written = $this->writeOpeningLine((int) $candidate->id);
                if ($written === null) {
                    continue;
                }
                $line['units'] = $written;
                $result['written']++;
            }

            $result['reservations']++;
            $result['units'] += $line['units'];
            $result['lines'][] = $line;
        }

        $result['units'] = round($result['units'], 2);

        return $result;
    }

    /**
     * @return float|null Units on the opening line; null when there is nothing to open any more
     */
    private function writeOpeningLine(int $reservationId): ?float
    {
        $pair = DB::table('marketplace_on_order_reservations')
            ->where('id', $reservationId)
            ->first(['warehouse_id', 'item_id']);
        if ($pair === null) {
            return null;
        }

        return DB::transaction(function () use ($reservationId, $pair): ?float {
            $stock = WarehouseItem::query()
                ->where('warehouse_id', (int) $pair->warehouse_id)
                ->where('item_id', (int) $pair->item_id)
                ->lockForUpdate()
                ->first();

            $reservation = DB::table('marketplace_on_order_reservations')
                ->where('id', $reservationId)
                ->lockForUpdate()
                ->first(['id', 'channel', 'order_ref', 'warehouse_id', 'item_id', 'qty_moved']);
            if ($reservation === null
                || (int) $reservation->warehouse_id !== (int) $pair->warehouse_id
                || (int) $reservation->item_id !== (int) $pair->item_id) {
                return null;
            }

            $held = round(max(0.0, (float) $reservation->qty_moved), 2);
            if ($held <= MarketplaceOnOrderQtyMover::EPSILON
                || DB::table(self::TABLE)->where('reservation_id', $reservationId)->exists()) {
                return null;
            }

            $quantity = $stock === null ? null : round((float) $stock->quantity, 2);

            DB::table(self::TABLE)->insert([
                'reservation_id' => $reservationId,
                'channel' => strtolower(trim((string) $reservation->channel)),
                'order_ref' => trim((string) $reservation->order_ref),
                'warehouse_id' => (int) $reservation->warehouse_id,
                'item_id' => (int) $reservation->item_id,
                'units' => $held,
                'reason' => MarketplaceOnOrderMove::REASON_OPENING,
                // The opening moves nothing: quantity is the same before and after.
                'quantity_before' => $quantity,
                'quantity_after' => $quantity,
                'held_before' => 0,
                'held_after' => $held,
                'transaction_id' => null,
                'user_id' => $this->currentUserId(),
                'created_at' => now(),
            ]);

            return $held;
        });
    }

    /**
     * Does the history agree with the reservations? Read-only.
     *
     * Per reservation, in the order the lines were written:
     * - a line starts where the line before it ended (held_before = previous held_after);
     * - a line's units are the difference between its own before and after;
     * - the last line ends at the reservation's qty_moved now, or at 0 when the reservation is gone.
     * And every reservation that holds units has at least one line.
     *
     * Only lines of the last $days days are looked at (a reservation lives a few days), so an old
     * finding does not stay in the check for ever.
     *
     * @return array{ready: bool, lines_checked: int, problems: list<array<string, mixed>>}
     */
    public function check(?int $warehouseId = null, ?int $itemId = null, int $days = 14): array
    {
        if (! $this->ready()) {
            return ['ready' => false, 'lines_checked' => 0, 'problems' => []];
        }

        // One transaction = one snapshot: a reservation and its newest line are read as of the same moment.
        return DB::transaction(fn (): array => $this->checkInSnapshot($warehouseId, $itemId, $days));
    }

    /**
     * @return array{ready: bool, lines_checked: int, problems: list<array<string, mixed>>}
     */
    private function checkInSnapshot(?int $warehouseId, ?int $itemId, int $days): array
    {
        $problems = [];
        $since = now()->subDays(max(1, $days));

        // 1. A reservation that holds units but has no line.
        $unopened = DB::table('marketplace_on_order_reservations as r')
            ->where('r.qty_moved', '>', 0)
            ->whereNotExists(fn ($q) => $q->from(self::TABLE.' as m')->whereColumn('m.reservation_id', 'r.id'))
            ->when($warehouseId !== null, fn ($q) => $q->where('r.warehouse_id', $warehouseId))
            ->when($itemId !== null, fn ($q) => $q->where('r.item_id', $itemId))
            ->orderBy('r.id')
            ->get(['r.id', 'r.channel', 'r.order_ref', 'r.warehouse_id', 'r.item_id', 'r.qty_moved']);
        foreach ($unopened as $row) {
            $problems[] = [
                'type' => 'history_no_line',
                'reservation_id' => (int) $row->id,
                'channel' => (string) $row->channel,
                'order_ref' => (string) $row->order_ref,
                'warehouse_id' => (int) $row->warehouse_id,
                'item_id' => (int) $row->item_id,
                'qty_moved' => (float) $row->qty_moved,
            ];
        }

        // 2. The lines of each reservation that was touched in the window.
        $reservationIds = DB::table(self::TABLE)
            ->where('created_at', '>=', $since)
            ->whereNotNull('reservation_id')
            ->when($warehouseId !== null, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->when($itemId !== null, fn ($q) => $q->where('item_id', $itemId))
            ->distinct()
            ->pluck('reservation_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $linesChecked = 0;
        foreach (array_chunk($reservationIds, 500) as $chunk) {
            $heldNow = DB::table('marketplace_on_order_reservations')
                ->whereIn('id', $chunk)
                ->pluck('qty_moved', 'id');

            $lines = DB::table(self::TABLE)
                ->whereIn('reservation_id', $chunk)
                ->orderBy('reservation_id')
                ->orderBy('id')
                ->get(['id', 'reservation_id', 'channel', 'order_ref', 'warehouse_id', 'item_id', 'units', 'held_before', 'held_after']);

            $previous = null;
            foreach ($lines as $line) {
                $linesChecked++;
                $sameReservation = $previous !== null && (int) $previous->reservation_id === (int) $line->reservation_id;

                if ($previous !== null && ! $sameReservation) {
                    $this->checkLastLine($previous, $heldNow, $problems);
                }

                if (abs(((float) $line->held_after - (float) $line->held_before) - (float) $line->units) > MarketplaceOnOrderQtyMover::EPSILON) {
                    $problems[] = $this->lineProblem('history_line_units', $line, sprintf(
                        'baris #%d: unit %s, tetapi ditahan %s → %s',
                        $line->id,
                        $this->fmt($line->units),
                        $this->fmt($line->held_before),
                        $this->fmt($line->held_after),
                    ));
                }

                if ($sameReservation
                    && abs((float) $line->held_before - (float) $previous->held_after) > MarketplaceOnOrderQtyMover::EPSILON) {
                    $problems[] = $this->lineProblem('history_gap', $line, sprintf(
                        'baris #%d mulai dari %s, baris sebelumnya (#%d) berakhir di %s',
                        $line->id,
                        $this->fmt($line->held_before),
                        $previous->id,
                        $this->fmt($previous->held_after),
                    ));
                }

                $previous = $line;
            }

            if ($previous !== null) {
                $this->checkLastLine($previous, $heldNow, $problems);
            }
        }

        if ($problems !== []) {
            $skus = Item::query()
                ->whereIn('id', array_values(array_unique(array_column($problems, 'item_id'))))
                ->pluck('code', 'id');
            foreach ($problems as $i => $problem) {
                $problems[$i]['sku'] = (string) ($skus[$problem['item_id']] ?? '#'.$problem['item_id']);
            }
        }

        return ['ready' => true, 'lines_checked' => $linesChecked, 'problems' => $problems];
    }

    /**
     * @param  \Illuminate\Support\Collection<int|string, mixed>  $heldNow  reservation id => qty_moved
     * @param  list<array<string, mixed>>  $problems
     */
    private function checkLastLine(object $line, $heldNow, array &$problems): void
    {
        $exists = $heldNow->has((int) $line->reservation_id);
        $now = $exists ? (float) $heldNow[(int) $line->reservation_id] : 0.0;
        if (abs((float) $line->held_after - $now) <= MarketplaceOnOrderQtyMover::EPSILON) {
            return;
        }

        $problems[] = $this->lineProblem('history_differs_from_reservation', $line, sprintf(
            'baris terakhir (#%d) berakhir di %s, reservasi %s',
            $line->id,
            $this->fmt($line->held_after),
            $exists ? 'sekarang menahan '.$this->fmt($now) : 'sudah dihapus (seharusnya 0)',
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function lineProblem(string $type, object $line, string $detail): array
    {
        return [
            'type' => $type,
            'reservation_id' => (int) $line->reservation_id,
            'channel' => (string) $line->channel,
            'order_ref' => (string) $line->order_ref,
            'warehouse_id' => (int) $line->warehouse_id,
            'item_id' => (int) $line->item_id,
            'detail' => $detail,
        ];
    }

    /**
     * The history of one item for its detail page, newest first.
     *
     * Each line gets `stock_held_before` / `stock_held_after`: the units ALL orders held in that gudang.
     * They are not stored; they are walked back from the reservations as they are now, so they are right
     * as long as no line is missing (the check reports a missing line).
     *
     * @return LengthAwarePaginator<int, MarketplaceOnOrderMove>|null Null when the history table is not installed yet
     */
    public function pageForItem(int $itemId, bool $withOrderLinks, int $perPage = 20, string $pageName = 'history_page'): ?LengthAwarePaginator
    {
        if ($itemId <= 0 || ! $this->ready()) {
            return null;
        }

        $lines = MarketplaceOnOrderMove::query()
            ->where('item_id', $itemId)
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], $pageName);

        if ($lines->isEmpty()) {
            return $lines;
        }

        $warehouseIds = $lines->getCollection()->pluck('warehouse_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $newestId = (int) $lines->getCollection()->first()->id;

        // Units all orders hold now, per gudang ...
        $running = DB::table('marketplace_on_order_reservations')
            ->where('item_id', $itemId)
            ->whereIn('warehouse_id', $warehouseIds)
            ->groupBy('warehouse_id')
            ->selectRaw('warehouse_id, SUM(qty_moved) as held')
            ->pluck('held', 'warehouse_id')
            ->map(fn ($held) => (float) $held)
            ->all();

        // ... minus what happened after the newest line of this page.
        $newer = DB::table(self::TABLE)
            ->where('item_id', $itemId)
            ->where('id', '>', $newestId)
            ->whereIn('warehouse_id', $warehouseIds)
            ->groupBy('warehouse_id')
            ->selectRaw('warehouse_id, SUM(units) as units')
            ->pluck('units', 'warehouse_id');
        foreach ($newer as $id => $units) {
            $running[(int) $id] = ($running[(int) $id] ?? 0.0) - (float) $units;
        }

        $warehouses = Addrbook::withTrashed()->whereIn('id', $warehouseIds)->pluck('name', 'id');
        $users = User::query()
            ->whereIn('id', $lines->getCollection()->pluck('user_id')->filter()->unique()->values()->all())
            ->pluck('name', 'id');
        $platforms = $withOrderLinks ? $this->commercePlatforms($lines->getCollection()) : [];

        foreach ($lines->getCollection() as $line) {
            $wh = (int) $line->warehouse_id;
            $after = round($running[$wh] ?? 0.0, 2);
            $before = round($after - (float) $line->units, 2);
            $running[$wh] = $before;

            $channel = strtolower((string) $line->channel);
            $orderRef = (string) $line->order_ref;
            $platform = $platforms[$channel.'|'.$orderRef] ?? null;

            $line->setAttribute('stock_held_before', $before);
            $line->setAttribute('stock_held_after', $after);
            $line->setAttribute('warehouse_name', (string) ($warehouses[$wh] ?? '#'.$wh));
            $line->setAttribute('user_name', $line->user_id !== null ? (string) ($users[(int) $line->user_id] ?? '#'.$line->user_id) : null);
            $line->setAttribute('channel_label', match (true) {
                $channel === 'tiktok' && strtoupper((string) $platform) === 'TOKOPEDIA' => 'Tokopedia',
                $channel === 'tiktok' => 'TikTok',
                $channel === 'shopee' => 'Shopee',
                default => ucfirst($channel),
            });
            $line->setAttribute('order_url', $withOrderLinks && $orderRef !== ''
                ? OmnichannelChannelOrderDetailUrl::pageUrl($channel, $orderRef, $platform)
                : null);
        }

        return $lines;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, MarketplaceOnOrderMove>  $lines
     * @return array<string, ?string> "channel|order_ref" => commerce platform
     */
    private function commercePlatforms($lines): array
    {
        $refs = $lines->pluck('order_ref')->filter()->unique()->values()->all();
        if ($refs === [] || ! Schema::hasTable('marketplace_channel_orders')) {
            return [];
        }

        $platforms = [];
        foreach (DB::table('marketplace_channel_orders')->whereIn('order_ref', $refs)->get(['channel', 'order_ref', 'commerce_platform']) as $order) {
            $platforms[strtolower((string) $order->channel).'|'.$order->order_ref] = $order->commerce_platform;
        }

        return $platforms;
    }

    private function currentUserId(): ?int
    {
        try {
            $id = Auth::id();
        } catch (Throwable) {
            return null;
        }

        return is_numeric($id) ? (int) $id : null;
    }

    private function fmt(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }
}
