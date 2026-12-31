<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps asking Shopee for the rupiah escrow amount of completed FLEXI orders without a SELL, and posts the
 * SELL through {@see ShopeeFlexiEscrowSellPoster} once it is there. That can take weeks after COMPLETED and
 * Shopee sends no push for it, so there is no age limit.
 */
class ShopeeFlexiEscrowSellBatchService
{
    /** order id => unix time of its next turn. Losing it only means one extra round of checks. */
    private const NEXT_CHECK_CACHE_KEY = 'shopee-flexi-escrow-next-check';

    private const RECHECK_HOURS = 3;

    /** Orders the poster would refuse without asking Shopee (e.g. old order without a MOVE). */
    private const REFUSED_RECHECK_HOURS = 24;

    public function __construct(
        private ShopeeFlexiEscrowSellPoster $poster,
        private OmnichannelPostSellEligibility $eligibility,
        private OmnichannelFlexiSellWarehouseResolver $flexiShops,
        private OmnichannelPostSellOrderFlagsRefresher $flagsRefresher,
    ) {}

    /**
     * @param  int|null  $maxProcess  Orders asked at Shopee in this run (several API calls each)
     * @param  int|null  $maxSeconds  No new order is started after this many seconds
     * @return array{
     *   candidates: int,
     *   processed: int,
     *   posted: int,
     *   waiting: int,
     *   skipped: int,
     *   errors: int,
     *   error_samples: list<string>,
     * }
     */
    public function run(?int $onlyShopId = null, ?int $maxProcess = null, ?int $maxSeconds = null): array
    {
        $summary = [
            'candidates' => 0,
            'processed' => 0,
            'posted' => 0,
            'waiting' => 0,
            'skipped' => 0,
            'errors' => 0,
            'error_samples' => [],
        ];

        if (! $this->poster->enabled() || ! Schema::hasTable('marketplace_channel_orders')) {
            return $summary;
        }

        $shopRefs = $this->flexiShops->flexiShopRefs();
        if ($onlyShopId !== null && $onlyShopId > 0) {
            $shopRefs = array_values(array_intersect($shopRefs, [(string) $onlyShopId]));
        }
        if ($shopRefs === []) {
            return $summary;
        }

        $cap = max(1, $maxProcess ?? (int) config('marketplace.post_sell.batch_size', 25));
        $startedAt = microtime(true);

        $candidateIds = $this->candidateQuery($shopRefs)->orderByDesc('id')->pluck('id')->all();
        $summary['candidates'] = count($candidateIds);

        $nextCheck = (array) Cache::get(self::NEXT_CHECK_CACHE_KEY, []);
        if ($onlyShopId === null || $onlyShopId <= 0) {
            $nextCheck = array_intersect_key($nextCheck, array_flip($candidateIds));
        }

        foreach ($this->dueIds($candidateIds, $nextCheck) as $id) {
            if ($summary['processed'] >= $cap
                || ($maxSeconds !== null && microtime(true) - $startedAt >= $maxSeconds)) {
                break;
            }

            $order = MarketplaceChannelOrder::query()->find($id);
            if ($order === null) {
                continue;
            }

            $wait = $this->checkOrder($order, $summary);
            $nextCheck[$id] = now()->addHours($wait)->getTimestamp();
        }

        Cache::forever(self::NEXT_CHECK_CACHE_KEY, $nextCheck);

        if ($summary['processed'] > 0) {
            Log::info('Shopee FLEXI escrow sell batch finished', $summary);
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return int Hours until the next turn of this order
     */
    private function checkOrder(MarketplaceChannelOrder $order, array &$summary): int
    {
        $shopId = $this->flexiShops->flexiShopIdForOrder($order);
        $reason = $this->eligibility->flexiSaleReason($order);
        if ($reason !== OmnichannelPostSellEligibility::FLEXI_WAIT_ESCROW) {
            $summary['skipped']++;
            $this->flagsRefresher->refreshOrder($order);

            return self::REFUSED_RECHECK_HOURS;
        }

        $summary['processed']++;
        $result = $this->poster->postIfEligible($shopId, trim((string) $order->order_ref));

        if ($result['posted'] ?? false) {
            $summary['posted']++;

            return self::RECHECK_HOURS;
        }

        if ($result['waiting'] ?? false) {
            $summary['waiting']++;
        } elseif (($result['error'] ?? null) !== null) {
            $summary['errors']++;
            if (count($summary['error_samples']) < 5) {
                $summary['error_samples'][] = "{$order->order_ref}: {$result['error']}";
            }
        } else {
            $summary['skipped']++;
        }

        $this->flagsRefresher->refreshOrder($order->fresh() ?? $order);

        return self::RECHECK_HOURS;
    }

    /**
     * Never checked first (newest order first), then the ones that have waited longest for their turn.
     *
     * @param  list<int>  $candidateIds
     * @param  array<int, int>  $nextCheck
     * @return list<int>
     */
    private function dueIds(array $candidateIds, array $nextCheck): array
    {
        $now = now()->getTimestamp();

        return collect($candidateIds)
            ->filter(static fn (int $id): bool => ($nextCheck[$id] ?? 0) <= $now)
            ->sortBy(static fn (int $id): int => $nextCheck[$id] ?? 0)
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $shopRefs
     * @return Builder<MarketplaceChannelOrder>
     */
    private function candidateQuery(array $shopRefs): Builder
    {
        $query = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->whereRaw('UPPER(order_status) = ?', ['COMPLETED'])
            ->where(function (Builder $unposted): void {
                $unposted->whereNull('posted_transaction_id')
                    ->orWhere('posted_transaction_id', '<=', 0);
            })
            ->where(function (Builder $shop) use ($shopRefs): void {
                $shop->whereIn('shop_ref', $shopRefs);
                // The Indonesian shop can push the same order_sn last and take over the row.
                if (Schema::hasTable('marketplace_webhook_events')) {
                    $shop->orWhereExists(fn ($event) => $event->selectRaw('1')
                        ->from('marketplace_webhook_events')
                        ->whereColumn('marketplace_webhook_events.order_ref', 'marketplace_channel_orders.order_ref')
                        ->where('marketplace_webhook_events.channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                        ->whereIn('marketplace_webhook_events.shop_ref', $shopRefs));
                }
            });

        if (Schema::hasColumn('marketplace_channel_orders', 'has_sell_invoice')) {
            $query->where(function (Builder $noInvoice): void {
                $noInvoice->whereNull('has_sell_invoice')
                    ->orWhere('has_sell_invoice', false);
            });
        }

        foreach (['flexi_escrow_post_blocked_at', 'ops_manually_finished_at'] as $stoppedByOps) {
            if (Schema::hasColumn('marketplace_channel_orders', $stoppedByOps)) {
                $query->whereNull($stoppedByOps);
            }
        }

        return $query;
    }
}
