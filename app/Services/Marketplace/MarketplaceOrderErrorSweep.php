<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Support\MemoizedSchemaBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps the Error tab true for orders that nothing saves any more. error_status is written when an order is
 * saved, but stock arrives and a SELL is typed in under another invoice prefix without a save, and a deploy
 * can change the rules under every stored reason.
 *
 * It has no age limit, and the cron posts at any age (ari, 2027-01-02): an old order whose problem was fixed
 * becomes a candidate again here.
 *
 * Looks again at every order in the Error tab, and at every order that left the warehouse without a SELL.
 * Recomputes the stored flags only; never posts or moves stock.
 *
 * One look at one order asks "does this table / column exist" several hundred times. On MySQL each of those
 * is a query, so every run remembers the answers ({@see MemoizedSchemaBuilder}): the rows change here, the
 * schema does not.
 *
 * ari, 2027-01-02, with 300 orders in the tab that could already post: "a tool that actually checks those
 * errors, find the actual non-error orders that are wrongly posted as error and corrects it" and "prevent
 * this from happening again". So the cron looks at the whole list every run where it fits in the time
 * ({@see tick()}), a reason that no rule writes any more is dropped before anything else
 * ({@see RETIRED_REASONS}), and the Error tab has a button that does the same check ({@see recheckErrorTab()}).
 */
class MarketplaceOrderErrorSweep
{
    /**
     * Reasons that no rule writes any more: a SELL is only stopped by a cancel before the parcel left
     * (ari, 2027-01-02). Wherever one is still stored it is wrong, whatever wrote it (a row from before
     * the change, or a queue worker that still runs the code from before a deploy).
     */
    public const RETIRED_REASONS = [
        MarketplaceChannelOrderWorkflowStatus::ERROR_NOT_SCANNED,
        MarketplaceChannelOrderWorkflowStatus::ERROR_NOT_DOWNLOADED,
        MarketplaceChannelOrderWorkflowStatus::ERROR_SELL_MISSING,
    ];

    private const CURSOR_KEY = 'omnichannel.order_error_sweep.cursor';

    private const BUTTON_CURSOR_KEY = 'omnichannel.order_error_sweep.button_cursor';

    public function __construct(
        private OmnichannelPostSellOrderFlagsRefresher $flagsRefresher,
        private OmnichannelPostSellEligibility $eligibility,
        private MarketplaceChannelOrderWorkflowResolver $workflowResolver,
        private MarketplaceChannelOrderOpsBucket $opsBucket,
    ) {}

    /**
     * One cron tick: the orders with a retired reason first, then the next orders after the last tick,
     * starting over at the end of the list. Up to $limit orders in at most $seconds, so a list that fits is
     * looked at completely every run, and a long one after a deploy in a few runs.
     *
     * @return array{checked: int, changed: int}
     */
    public function tick(int $limit = 500, int $seconds = 20): array
    {
        return MemoizedSchemaBuilder::during(fn (): array => $this->runTick($limit, $seconds));
    }

    /** @return array{checked: int, changed: int} */
    private function runTick(int $limit, int $seconds): array
    {
        $stats = ['checked' => 0, 'changed' => 0];
        if (! $this->workflowResolver->columnsReady()) {
            return $stats;
        }

        $deadline = microtime(true) + $seconds;
        foreach ($this->dropRetiredReasons() as $id) {
            $stats['changed']++;
            // Not reached: the reason is gone already, and the order is in the list below (it left without a SELL).
            if (microtime(true) < $deadline) {
                $stats['checked']++;
                $this->recheck($id);
            }
        }

        $ids = $this->candidates()
            ->where('id', '>', (int) Cache::get(self::CURSOR_KEY, 0))
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');
        $cursor = 0; // Reached the end: the next tick starts over.

        foreach ($ids as $position => $id) {
            $stats['checked']++;
            $stats['changed'] += (int) $this->recheck((int) $id);
            if ($position + 1 === $limit || microtime(true) >= $deadline) {
                $cursor = (int) $id;
                break;
            }
        }
        Cache::forever(self::CURSOR_KEY, $cursor);

        return $stats;
    }

    /**
     * The "Cek ulang error" button: every order that is in the Error tab now, for at most $seconds. A click
     * that runs out of time says how many are left, and the next click goes on with those.
     *
     * @return array{checked: int, left_tab: int, not_reached: int, in_tab: int}
     */
    public function recheckErrorTab(int $seconds = 20): array
    {
        return MemoizedSchemaBuilder::during(fn (): array => $this->runRecheckErrorTab($seconds));
    }

    /** @return array{checked: int, left_tab: int, not_reached: int, in_tab: int} */
    private function runRecheckErrorTab(int $seconds): array
    {
        $result = ['checked' => 0, 'left_tab' => 0, 'not_reached' => 0, 'in_tab' => 0];
        if (! $this->workflowResolver->columnsReady()) {
            return $result;
        }

        $deadline = microtime(true) + $seconds;
        $inTab = fn (): int => MarketplaceChannelOrder::query()->whereRaw($this->opsBucket->errorTabPredicateSql())->count();
        $before = $inTab();

        // Read before the retired reasons are dropped, so no order is in both lists.
        $tabIds = MarketplaceChannelOrder::query()
            ->whereRaw($this->opsBucket->errorTabPredicateSql())
            ->whereNotIn('error_status', self::RETIRED_REASONS)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id);
        $retiredIds = $this->dropRetiredReasons();

        foreach ($retiredIds as $id) {
            // Not reached: the reason is gone already, and the cron looks at the order in its next run.
            if (microtime(true) >= $deadline) {
                break;
            }
            $this->recheck($id);
            $result['checked']++;
        }

        // Where the last click stopped comes first, the orders it did reach come last.
        $from = (int) Cache::get(self::BUTTON_CURSOR_KEY, 0);
        $ids = $tabIds->filter(fn (int $id): bool => $id > $from)
            ->concat($tabIds->filter(fn (int $id): bool => $id <= $from))
            ->values();
        $stoppedAt = 0;
        foreach ($ids as $position => $id) {
            if (microtime(true) >= $deadline) {
                $result['not_reached'] = $ids->count() - $position;
                break;
            }
            $this->recheck($id);
            $result['checked']++;
            $stoppedAt = $id;
        }
        Cache::forever(self::BUTTON_CURSOR_KEY, $result['not_reached'] > 0 ? $stoppedAt : 0);

        $result['in_tab'] = $inTab();
        $result['left_tab'] = max(0, $before - $result['in_tab']);

        return $result;
    }

    /**
     * Everything at once, for the command.
     *
     * @return array{checked: int, changed: int}
     */
    public function all(): array
    {
        return MemoizedSchemaBuilder::during(fn (): array => $this->runAll());
    }

    /** @return array{checked: int, changed: int} */
    private function runAll(): array
    {
        $stats = ['checked' => 0, 'changed' => 0];
        if (! $this->workflowResolver->columnsReady()) {
            return $stats;
        }

        foreach ($this->dropRetiredReasons() as $id) {
            $stats['checked']++;
            $stats['changed']++;
            $this->recheck($id);
        }

        $this->candidates()->select('id')->chunkById(200, function ($orders) use (&$stats): void {
            foreach ($orders as $order) {
                $stats['checked']++;
                $stats['changed'] += (int) $this->recheck((int) $order->id);
            }
        });

        return $stats;
    }

    /**
     * Takes every retired reason out of the table in one statement, so the tab is right at once, and says
     * which orders carried one: they are looked at first, because their other stored flags are as old.
     *
     * @return list<int>
     */
    private function dropRetiredReasons(): array
    {
        $ids = MarketplaceChannelOrder::query()
            ->whereIn('error_status', self::RETIRED_REASONS)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($ids !== []) {
            // No model event and no updated_at: nothing about the order changed, only a label that was wrong.
            MarketplaceChannelOrder::query()
                ->whereIn('error_status', self::RETIRED_REASONS)
                ->toBase()
                ->update(['error_status' => null, 'error_message' => null]);
        }

        return $ids;
    }

    private function recheck(int $id): bool
    {
        // Both passes read the lines of a TikTok order that left from TikTok: ask it once per order.
        return OmnichannelPostSellLineResolver::askingTikTokOncePerOrder(function () use ($id): bool {
            $order = MarketplaceChannelOrder::query()->find($id);
            if ($order === null || ! $this->flagsRefresher->refreshOrder($order)) {
                return false;
            }

            // The first pass may have moved the workflow stage, which the post-sell flags are read from.
            $this->flagsRefresher->refreshOrder($order);

            return true;
        });
    }

    /** @return Builder<MarketplaceChannelOrder> */
    private function candidates(): Builder
    {
        return MarketplaceChannelOrder::query()->where(function (Builder $outer): void {
            $outer->whereNotNull('error_status')
                ->orWhere(function (Builder $noSell): void {
                    $noSell->whereIn('channel', $this->eligibility->allowedChannels())
                        ->whereNull('ops_manually_finished_at')
                        ->where('has_sell_invoice', false)
                        ->where('native_marketplace_posted', false)
                        ->where(fn (Builder $q) => $q->whereNull('posted_transaction_id')->orWhere('posted_transaction_id', '<=', 0))
                        ->where(fn (Builder $q) => $this->constrainLeftWarehouse($q));
                })
                // Shopee returns with a posted SELL that still carry the Siap Proses tab from before they
                // were listed under Selesai. Once re-checked they no longer match.
                ->orWhere(function (Builder $staleReturn): void {
                    $staleReturn->whereRaw($this->opsBucket->shopeeReturnWithPostedSellPredicateSql())
                        ->whereNull('ops_manually_finished_at')
                        ->where(fn (Builder $q) => $q->whereNull('ops_bucket_code')
                            ->orWhere('ops_bucket_code', '!=', MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED));
                });
        });
    }

    /** @param  Builder<MarketplaceChannelOrder>  $query */
    private function constrainLeftWarehouse(Builder $query): void
    {
        $query->whereNotNull('ready_to_ship_cleared_at')
            ->orWhereNotNull('awb_scanned_at')
            ->orWhereIn('order_status', array_values(array_unique(array_merge(
                ...array_map(MarketplaceOrderShippedEvidence::shippedStatuses(...), $this->eligibility->allowedChannels()),
            ))))
            // Cancelled: only while units are still reserved, see cancelledAfterLeavingStillNeedsSell().
            ->orWhere(function (Builder $cancelled): void {
                $cancelled->whereIn('order_status', ['CANCEL', 'CANCELLED', 'CANCELED'])
                    ->whereExists(function ($reservation): void {
                        $reservation->from('marketplace_on_order_reservations as r')
                            ->whereColumn('r.channel', 'marketplace_channel_orders.channel')
                            ->whereColumn('r.order_ref', 'marketplace_channel_orders.order_ref');
                    });
            });
    }
}
