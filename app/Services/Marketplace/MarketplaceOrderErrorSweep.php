<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps the Error tab true for orders that nothing saves any more. error_status is written when an order is
 * saved, but stock arrives and a SELL is typed in under another invoice prefix without a save.
 *
 * It has no age limit, and the cron posts at any age (ari, 2027-01-02): an old order whose problem was fixed
 * becomes a candidate again here.
 *
 * Looks again at every order in the Error tab, and at every order that left the warehouse without a SELL.
 * Recomputes the stored flags only; never posts or moves stock.
 */
class MarketplaceOrderErrorSweep
{
    private const CURSOR_KEY = 'omnichannel.order_error_sweep.cursor';

    public function __construct(
        private OmnichannelPostSellOrderFlagsRefresher $flagsRefresher,
        private OmnichannelPostSellEligibility $eligibility,
        private MarketplaceChannelOrderWorkflowResolver $workflowResolver,
        private MarketplaceChannelOrderOpsBucket $opsBucket,
    ) {}

    /**
     * One cron tick: the next orders after the last tick, starting over at the end of the list.
     *
     * @return array{checked: int, changed: int}
     */
    public function tick(int $limit = 100, int $seconds = 15): array
    {
        $stats = ['checked' => 0, 'changed' => 0];
        if (! $this->workflowResolver->columnsReady()) {
            return $stats;
        }

        $deadline = microtime(true) + $seconds;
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
     * Everything at once, for the command.
     *
     * @return array{checked: int, changed: int}
     */
    public function all(): array
    {
        $stats = ['checked' => 0, 'changed' => 0];
        if (! $this->workflowResolver->columnsReady()) {
            return $stats;
        }

        $this->candidates()->select('id')->chunkById(200, function ($orders) use (&$stats): void {
            foreach ($orders as $order) {
                $stats['checked']++;
                $stats['changed'] += (int) $this->recheck((int) $order->id);
            }
        });

        return $stats;
    }

    private function recheck(int $id): bool
    {
        $order = MarketplaceChannelOrder::query()->find($id);
        if ($order === null || ! $this->flagsRefresher->refreshOrder($order)) {
            return false;
        }

        // The first pass may have moved the workflow stage, which the post-sell flags are read from.
        $this->flagsRefresher->refreshOrder($order);

        return true;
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
