<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Support\MemoizedSchemaBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Stores on each order which tab of Omnichannel → Returns it is in, so the page reads one indexed column
 * (`marketplace_channel_orders.return_queue_status`) instead of looking through every order, its webhook
 * events and its shadow payload on each page load.
 *
 * NULL = not on the Returns page. "Menunggu verifikasi" is still decided by
 * {@see OmnichannelMarketplaceReturnWorkflow::pendingVerificationSignalQuery()}: this class only asks that
 * question for one order when something about it changes, and writes the answer down. The other three
 * values follow from the order's own columns.
 *
 * Writes this one derived column with a plain UPDATE (no model events, no stock, no transaction).
 */
class OmnichannelReturnQueueStatus
{
    public const TABLE = 'marketplace_channel_orders';

    public const COLUMN = 'return_queue_status';

    /** Orders with a push in the last days are looked at again by the cron sweep. */
    private const SWEEP_RECENT_DAYS = 3;

    public function __construct(
        private OmnichannelMarketplaceReturnWorkflow $workflow,
    ) {}

    public function columnReady(): bool
    {
        return Schema::hasTable(self::TABLE) && Schema::hasColumn(self::TABLE, self::COLUMN);
    }

    /**
     * The tab an order belongs in right now, worked out from the database.
     */
    public function resolve(MarketplaceChannelOrder $order): ?string
    {
        $handled = $this->handledStatus($order);
        if ($handled !== null) {
            return $handled;
        }

        if (! $order->exists) {
            return null;
        }

        return $this->workflow->pendingVerificationSignalQuery()->whereKey($order->getKey())->exists()
            ? OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION
            : null;
    }

    /**
     * Recompute one order and store the answer when it changed. Never throws: a list flag must not stop a
     * webhook, a cron run or a stock move.
     */
    public function refreshOrder(MarketplaceChannelOrder $order): void
    {
        try {
            if (! $order->exists || ! $this->columnReady()) {
                return;
            }

            // The definition asks Schema::hasColumn() some twenty times: once is enough for one order.
            $status = MemoizedSchemaBuilder::during(fn (): ?string => $this->resolve($order));
            if ($status === $order->getAttribute(self::COLUMN)) {
                return;
            }

            $this->store([(int) $order->getKey()], $status);
            $order->setAttribute(self::COLUMN, $status);
            $order->syncOriginalAttribute(self::COLUMN);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function refreshByOrderRef(string $channel, string $orderRef): void
    {
        try {
            $channel = strtolower(trim($channel));
            $orderRef = trim($orderRef);
            if ($channel === '' || $orderRef === '' || ! $this->columnReady()) {
                return;
            }

            $order = MarketplaceChannelOrder::query()
                ->where('channel', $channel)
                ->where('order_ref', $orderRef)
                ->first();
            if ($order !== null) {
                $this->refreshOrder($order);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Safety net for changes that do not pass through a saved order (a bulk update, a released reservation,
     * pruned webhook events): looks again at every order waiting in "Menunggu verifikasi" and at every order
     * that had a push in the last days.
     *
     * @return array{checked: int, changed: int}
     */
    public function sweepRecent(): array
    {
        if (! $this->columnReady()) {
            return ['checked' => 0, 'changed' => 0];
        }

        $ids = MarketplaceChannelOrder::query()
            ->where(self::COLUMN, OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION)
            ->pluck('id')
            ->merge(
                MarketplaceChannelOrder::query()
                    ->where('last_event_at', '>=', Carbon::now()->subDays(self::SWEEP_RECENT_DAYS))
                    ->pluck('id'),
            )
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        return $this->recompute($ids);
    }

    /**
     * Every order, in one go. For the migration that adds the column, and for the command.
     *
     * @return array{checked: int, changed: int}
     */
    public function rebuildAll(): array
    {
        if (! $this->columnReady()) {
            return ['checked' => 0, 'changed' => 0];
        }

        return $this->recompute(null);
    }

    /**
     * @return array<string, int> status => number of orders, as stored now
     */
    public function storedCounts(): array
    {
        if (! $this->columnReady()) {
            return [];
        }

        return MarketplaceChannelOrder::query()
            ->whereNotNull(self::COLUMN)
            ->selectRaw(self::COLUMN.' AS status, COUNT(*) AS total')
            ->groupBy(self::COLUMN)
            ->toBase()
            ->pluck('total', 'status')
            ->map(static fn ($total): int => (int) $total)
            ->all();
    }

    /**
     * @param  list<int>|null  $ids  null = the whole table
     * @return array{checked: int, changed: int}
     */
    private function recompute(?array $ids): array
    {
        if ($ids === []) {
            return ['checked' => 0, 'changed' => 0];
        }

        return MemoizedSchemaBuilder::during(fn (): array => $this->recomputeChunks($ids));
    }

    /**
     * @param  list<int>|null  $ids
     * @return array{checked: int, changed: int}
     */
    private function recomputeChunks(?array $ids): array
    {
        $stored = [];
        $wanted = [];
        $checked = 0;

        foreach ($ids === null ? [null] : array_chunk($ids, 1000) as $chunk) {
            $scope = fn () => MarketplaceChannelOrder::query()
                ->when($chunk !== null, fn ($q) => $q->whereIn('id', $chunk));

            $checked += $chunk === null ? (int) $scope()->count() : count($chunk);

            foreach ($scope()->whereNotNull(self::COLUMN)->toBase()->pluck(self::COLUMN, 'id') as $id => $status) {
                $stored[(int) $id] = (string) $status;
            }

            $handled = $scope()
                ->where(function ($q): void {
                    $q->where('posted_return_transaction_id', '>', 0)
                        ->orWhereNotNull('return_dismissed_at')
                        ->orWhereNotNull('return_verified_at');
                })
                ->toBase()
                ->get(['id', 'posted_return_transaction_id', 'return_dismissed_at', 'return_verified_at']);
            foreach ($handled as $row) {
                $wanted[(int) $row->id] = $this->handledStatusFromColumns(
                    (int) $row->posted_return_transaction_id,
                    $row->return_dismissed_at !== null,
                    $row->return_verified_at !== null,
                );
            }

            $pending = $this->workflow->pendingVerificationSignalQuery()
                ->when($chunk !== null, fn ($q) => $q->whereIn('marketplace_channel_orders.id', $chunk))
                ->toBase()
                ->pluck('marketplace_channel_orders.id');
            foreach ($pending as $id) {
                $wanted[(int) $id] ??= OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION;
            }
        }

        $changes = [];
        foreach ($wanted as $id => $status) {
            if (($stored[$id] ?? null) !== $status) {
                $changes[$status][] = $id;
            }
        }
        foreach ($stored as $id => $status) {
            if (! isset($wanted[$id])) {
                $changes[''][] = $id;
            }
        }

        $changed = 0;
        foreach ($changes as $status => $changedIds) {
            $changed += count($changedIds);
            $this->store($changedIds, $status === '' ? null : (string) $status);
        }

        return ['checked' => $checked, 'changed' => $changed];
    }

    /**
     * Verified, skipped and posted follow from the order's own columns, in the order the page shows them.
     */
    private function handledStatus(MarketplaceChannelOrder $order): ?string
    {
        return $this->handledStatusFromColumns(
            (int) ($order->posted_return_transaction_id ?? 0),
            $order->return_dismissed_at !== null,
            $order->return_verified_at !== null,
        );
    }

    private function handledStatusFromColumns(int $postedReturnTransactionId, bool $dismissed, bool $verified): ?string
    {
        return match (true) {
            $postedReturnTransactionId > 0 => OmnichannelMarketplaceReturnWorkflow::STATUS_POSTED,
            $dismissed => OmnichannelMarketplaceReturnWorkflow::STATUS_DISMISSED,
            $verified => OmnichannelMarketplaceReturnWorkflow::STATUS_VERIFIED,
            default => null,
        };
    }

    /**
     * @param  list<int>  $ids
     */
    private function store(array $ids, ?string $status): void
    {
        foreach (array_chunk($ids, 1000) as $chunk) {
            MarketplaceChannelOrder::query()
                ->toBase()
                ->whereIn('id', $chunk)
                ->update([self::COLUMN => $status]);
        }
    }
}
