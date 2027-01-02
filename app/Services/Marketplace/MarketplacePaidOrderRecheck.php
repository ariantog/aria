<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Safety net for paid orders that wait to be shipped. Aria hears about a cancel or a pickup only through a
 * push, and a push is handled once: when it is lost, the order stays in Siap Proses and keeps its units
 * reserved. Orders that still wait long after their last news are read again from the marketplace:
 * cancelled gives the units back, any other new status moves the order on.
 *
 * The same idea as {@see MarketplaceUnpaidOrderRecheck}, for the statuses after payment.
 */
class MarketplacePaidOrderRecheck
{
    public const RESULT_CANCELLED = 'cancelled';

    public const RESULT_MOVED = 'moved';

    public const RESULT_UNCHANGED = 'unchanged';

    /** An order the marketplace still shows as waiting is not asked about again for this long. */
    public const ASK_AGAIN_AFTER_HOURS = 6;

    /** Without news for this many days: still asked about, but after the others and only once a day. */
    public const OLD_AFTER_DAYS = 30;

    public const ASK_AGAIN_AFTER_HOURS_WHEN_OLD = 24;

    /** @var array<string, list<string>> Paid, not yet handed to the courier as far as the marketplace says. */
    public const WAITING_STATUSES = [
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE => ['READY_TO_SHIP', 'PROCESSED', 'RETRY_SHIP'],
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK => ['AWAITING_SHIPMENT', 'AWAITING_COLLECTION'],
    ];

    private const SCAN_CAP = 500;

    public function __construct(
        private OmnichannelBuyerCancelMarketplaceReconcile $marketplaceSync,
        private MarketplaceChannelOrderDetailEnricher $detailEnricher,
        private OmnichannelDashboardCacheBuster $cacheBuster,
    ) {}

    /** Hours without news after which a paid order that still waits to ship is read again. */
    public function afterHours(): int
    {
        return max(1, (int) config('marketplace.on_order.paid_recheck_after_hours', 24));
    }

    /**
     * Oldest first, at any age. `last_event_at` is the last push Aria received for the order, so an order that moved on
     * in the normal way never shows up here.
     *
     * @return Builder<MarketplaceChannelOrder>
     */
    public function candidateOrdersQuery(): Builder
    {
        return MarketplaceChannelOrder::query()
            ->where(function (Builder $q): void {
                foreach (self::WAITING_STATUSES as $channel => $statuses) {
                    $q->orWhere(function (Builder $perChannel) use ($channel, $statuses): void {
                        $perChannel->where('channel', $channel)->whereIn('order_status', $statuses);
                    });
                }
            })
            ->where('last_event_at', '<=', now()->subHours($this->afterHours()))
            ->orderBy('last_event_at')
            ->orderBy('id');
    }

    /**
     * @return array{checked: int, cancelled: int, moved: int, unchanged: int, lines: list<string>}
     */
    public function recheck(int $limit): array
    {
        $stats = ['checked' => 0, 'cancelled' => 0, 'moved' => 0, 'unchanged' => 0, 'lines' => []];
        $limit = max(1, $limit);

        foreach ($this->candidateOrders() as $order) {
            if ($stats['checked'] >= $limit) {
                break;
            }

            if (Cache::has($this->askedRecentlyKey($order))) {
                continue;
            }

            $statusBefore = (string) $order->order_status;
            $result = $this->recheckOrder($order);
            $stats['checked']++;
            $stats[$result]++;

            // An order that is still waiting is the normal case: only changes are worth a line.
            if ($result !== self::RESULT_UNCHANGED) {
                $stats['lines'][] = sprintf('%s / %s: %s', $order->channel, $order->order_ref, match ($result) {
                    self::RESULT_CANCELLED => 'batal di marketplace, stok dikembalikan',
                    default => sprintf(
                        'status disamakan (%s → %s)',
                        $statusBefore,
                        (string) ($order->fresh()?->order_status ?? '?'),
                    ),
                });
            }
        }

        if ($stats['cancelled'] + $stats['moved'] > 0) {
            // The status was written without model events, so the tab counts are told here.
            $this->cacheBuster->bumpOpsBucketVersion();
        }

        return $stats;
    }

    /**
     * Recent orders before old ones, so a pile of old orders the marketplace no longer answers for cannot
     * use up a run.
     *
     * @return Collection<int, MarketplaceChannelOrder>
     */
    private function candidateOrders(): Collection
    {
        $oldBefore = now()->subDays(self::OLD_AFTER_DAYS);

        return $this->candidateOrdersQuery()->where('last_event_at', '>=', $oldBefore)->limit(self::SCAN_CAP)->get()
            ->concat($this->candidateOrdersQuery()->where('last_event_at', '<', $oldBefore)->limit(self::SCAN_CAP)->get());
    }

    public function recheckOrder(MarketplaceChannelOrder $order): string
    {
        $channel = strtolower((string) $order->channel);
        $statusBefore = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status);

        // A status that still means "waiting to ship" is no news, and it must not replace Aria's own: after an
        // AWB, Aria shows READY_TO_SHIP / AWAITING_COLLECTION while the marketplace may still say
        // PROCESSED / AWAITING_SHIPMENT.
        if ($this->marketplaceSync->syncOrderFromMarketplace(
            $order,
            logContext: 'paid recheck',
            keepAriaStatusFor: self::WAITING_STATUSES[$channel] ?? [],
        )) {
            return self::RESULT_CANCELLED;
        }

        $fresh = $order->fresh() ?? $order;
        $statusNow = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($fresh->order_status);

        if ($statusNow === $statusBefore) {
            // Still waiting at the marketplace, or the marketplace did not answer: ask again later.
            $old = $order->last_event_at?->lt(now()->subDays(self::OLD_AFTER_DAYS)) ?? false;
            Cache::put(
                $this->askedRecentlyKey($order),
                true,
                now()->addHours($old ? self::ASK_AGAIN_AFTER_HOURS_WHEN_OLD : self::ASK_AGAIN_AFTER_HOURS),
            );

            return self::RESULT_UNCHANGED;
        }

        Log::info('Paid order recheck: status moved on without a push', [
            'channel' => $channel,
            'order_ref' => $order->order_ref,
            'order_status_before' => $statusBefore,
            'order_status' => $statusNow,
        ]);

        // The push that carried this status never arrived: load what came with it (tracking number, courier).
        try {
            $this->detailEnricher->enrichOrder($fresh, forceRefresh: true);
        } catch (Throwable $e) {
            Log::warning('Paid order recheck: detail refresh after status change failed', [
                'channel' => $channel,
                'order_ref' => $order->order_ref,
                'message' => $e->getMessage(),
            ]);
        }

        return self::RESULT_MOVED;
    }

    private function askedRecentlyKey(MarketplaceChannelOrder $order): string
    {
        return 'omnichannel:paid-recheck:'.$order->id;
    }
}
