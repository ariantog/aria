<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Safety net for orders that wait for payment. They hold stock from the moment they arrive and nobody works
 * on them, so a missed "payment expired" push would keep the units reserved for good, and a missed "paid"
 * push would leave a paid order in Belum Dibayar. Orders that still wait long after their last news are
 * read again from the marketplace: cancelled gives the units back, paid moves the order on.
 */
class MarketplaceUnpaidOrderRecheck
{
    public const RESULT_CANCELLED = 'cancelled';

    public const RESULT_PAID = 'paid';

    public const RESULT_STILL_UNPAID = 'unpaid';

    /** An order that is still unpaid at the marketplace is not asked about again for this long. */
    public const ASK_AGAIN_AFTER_HOURS = 2;

    /** Without news for this many days: still asked about, but after the others and only once a day. */
    public const OLD_AFTER_DAYS = 30;

    public const ASK_AGAIN_AFTER_HOURS_WHEN_OLD = 24;

    private const SCAN_CAP = 500;

    public function __construct(
        private OmnichannelBuyerCancelMarketplaceReconcile $marketplaceSync,
        private MarketplaceOnOrderReserveEligibility $reserveEligibility,
        private MarketplaceChannelOrderDetailEnricher $detailEnricher,
    ) {}

    /** Hours without news after which an unpaid order is read again (payment windows are about a day). */
    public function afterHours(): int
    {
        return max(1, (int) config('marketplace.on_order.unpaid_recheck_after_hours', 24));
    }

    /**
     * Oldest first, at any age: an unpaid order holds stock until somebody hears that it was cancelled.
     * `last_event_at` is the last push Aria received for the order, so an order that was paid or cancelled
     * in the normal way never shows up here.
     *
     * @return Builder<MarketplaceChannelOrder>
     */
    public function candidateOrdersQuery(): Builder
    {
        return MarketplaceChannelOrder::query()
            ->where(function (Builder $q): void {
                $q->where(function (Builder $shopee): void {
                    $shopee->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                        ->where('order_status', 'UNPAID');
                })->orWhere(function (Builder $tiktok): void {
                    $tiktok->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                        ->whereIn('order_status', ['UNPAID', 'ON_HOLD']);
                });
            })
            ->where('last_event_at', '<=', now()->subHours($this->afterHours()))
            ->orderBy('last_event_at')
            ->orderBy('id');
    }

    /**
     * @return array{checked: int, cancelled: int, paid: int, still_unpaid: int, lines: list<string>}
     */
    public function recheck(int $limit): array
    {
        $stats = ['checked' => 0, 'cancelled' => 0, 'paid' => 0, 'still_unpaid' => 0, 'lines' => []];
        $limit = max(1, $limit);

        foreach ($this->candidateOrders() as $order) {
            if ($stats['checked'] >= $limit) {
                break;
            }

            if (Cache::has($this->askedRecentlyKey($order))) {
                continue;
            }

            $result = $this->recheckOrder($order);
            $stats['checked']++;
            $stats[$result === self::RESULT_STILL_UNPAID ? 'still_unpaid' : $result]++;
            $stats['lines'][] = sprintf('%s / %s: %s', $order->channel, $order->order_ref, match ($result) {
                self::RESULT_CANCELLED => 'batal di marketplace, stok dikembalikan',
                self::RESULT_PAID => 'sudah dibayar, status disamakan',
                default => 'masih belum dibayar',
            });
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
        $channel = (string) $order->channel;

        if ($this->marketplaceSync->syncOrderFromMarketplace($order, logContext: 'unpaid recheck')) {
            return self::RESULT_CANCELLED;
        }

        $fresh = $order->fresh() ?? $order;
        if ($this->reserveEligibility->waitsForPayment($channel, $fresh->order_status)) {
            $old = $order->last_event_at?->lt(now()->subDays(self::OLD_AFTER_DAYS)) ?? false;
            Cache::put(
                $this->askedRecentlyKey($order),
                true,
                now()->addHours($old ? self::ASK_AGAIN_AFTER_HOURS_WHEN_OLD : self::ASK_AGAIN_AFTER_HOURS),
            );

            return self::RESULT_STILL_UNPAID;
        }

        // The "paid" push never arrived: load the rest of the order as well (and reserve, when it holds nothing yet).
        try {
            $this->detailEnricher->enrichOrder($fresh, forceRefresh: true);
        } catch (Throwable $e) {
            Log::warning('Unpaid order recheck: detail refresh after payment failed', [
                'channel' => $channel,
                'order_ref' => $order->order_ref,
                'message' => $e->getMessage(),
            ]);
        }

        return self::RESULT_PAID;
    }

    private function askedRecentlyKey(MarketplaceChannelOrder $order): string
    {
        return 'omnichannel:unpaid-recheck:'.$order->id;
    }
}
