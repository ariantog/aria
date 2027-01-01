<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderPendingLine;
use App\Models\MarketplaceOnOrderReservation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Safety net for an open order that should hold stock and holds nothing: no reservation and no
 * "SKU belum link" record. That happens when the reserve step failed after the order detail was read
 * (the order then counts as complete, so the enrich job never comes back to it).
 *
 * The order is reserved from its stored item list, the same way as
 * `omnichannel:reconcile-on-order --backfill-reservations`. Without a stored item list the order is read
 * again from the marketplace, which reserves in the same step.
 */
class OmnichannelOnOrderMissingReservationRepair
{
    public const RESULT_RESERVED = 'reserved';

    public const RESULT_UNLINKED = 'unlinked';

    public const RESULT_NOT_REPAIRED = 'not_repaired';

    /** Younger orders are left to the arrival's own reserve step. */
    public const MIN_AGE_MINUTES = 10;

    public const MAX_AGE_DAYS = 30;

    /** An order that could not be repaired is not tried again for this long. */
    public const TRY_AGAIN_AFTER_HOURS = 6;

    private const SCAN_CAP = 300;

    public function __construct(
        private OmnichannelOnOrderReservationBackfillService $backfill,
        private MarketplaceOnOrderReserveEligibility $reserveEligibility,
        private OmnichannelFlexiSellWarehouseResolver $flexiResolver,
        private OmnichannelOnOrderReserveCrossChannelHook $crossChannelHook,
        private MarketplaceChannelOrderWorkflowResolver $workflowResolver,
        private OmnichannelOrdersPageRefreshService $pageRefresh,
    ) {}

    public function enabled(): bool
    {
        return $this->backfill->enabled() && Schema::hasTable('marketplace_on_order_pending_lines');
    }

    /**
     * Open orders that wait for payment or for shipping, with a gudang, no AWB and no sale, that hold
     * neither a reservation nor an open "SKU belum link" record. Newest first.
     *
     * @return Builder<MarketplaceChannelOrder>
     */
    public function candidateOrdersQuery(): Builder
    {
        $query = MarketplaceChannelOrder::query()
            ->where(function (Builder $q): void {
                $q->where(function (Builder $shopee): void {
                    $shopee->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                        ->whereIn('order_status', [
                            'UNPAID',
                            ...MarketplacePaidOrderRecheck::WAITING_STATUSES[MarketplaceWebhookRecorder::CHANNEL_SHOPEE],
                        ]);
                })->orWhere(function (Builder $tiktok): void {
                    $tiktok->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                        ->whereIn('order_status', [
                            'UNPAID',
                            'ON_HOLD',
                            ...MarketplacePaidOrderRecheck::WAITING_STATUSES[MarketplaceWebhookRecorder::CHANNEL_TIKTOK],
                        ]);
                });
            })
            ->where('aria_warehouse_id', '>', 0)
            ->whereNull('awb_printed_at')
            ->where('first_received_at', '<=', now()->subMinutes(self::MIN_AGE_MINUTES))
            ->where('first_received_at', '>=', now()->subDays(self::MAX_AGE_DAYS))
            // Implied by the line above (the last push is never older than the first); it is the indexed column.
            ->where('last_event_at', '>=', now()->subDays(self::MAX_AGE_DAYS))
            ->whereNotExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('marketplace_on_order_reservations as r')
                    ->whereColumn('r.channel', 'marketplace_channel_orders.channel')
                    ->whereColumn('r.order_ref', 'marketplace_channel_orders.order_ref');
            })
            ->whereNotExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('marketplace_on_order_pending_lines as p')
                    ->whereColumn('p.channel', 'marketplace_channel_orders.channel')
                    ->whereColumn('p.order_ref', 'marketplace_channel_orders.order_ref')
                    ->whereNull('p.resolved_at');
            });

        if (Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            $query->where(function (Builder $q): void {
                $q->whereNull('posted_transaction_id')->orWhere('posted_transaction_id', '<=', 0);
            });
        }
        if (Schema::hasColumn('marketplace_channel_orders', 'posted_at')) {
            $query->whereNull('posted_at');
        }

        // FLEXI export shops never hold on_order: their stock moves at Minta AWB.
        $flexiShopRefs = $this->flexiResolver->flexiShopRefs();
        if ($flexiShopRefs !== []) {
            $query->where(function (Builder $q) use ($flexiShopRefs): void {
                $q->whereNull('shop_ref')->orWhereNotIn('shop_ref', $flexiShopRefs);
            });
        }

        return $query->orderByDesc('last_event_at')->orderByDesc('id');
    }

    /**
     * @return array{checked: int, reserved: int, unlinked: int, not_repaired: int, lines: list<string>}
     */
    public function repair(int $limit): array
    {
        $stats = ['checked' => 0, 'reserved' => 0, 'unlinked' => 0, 'not_repaired' => 0, 'lines' => []];
        if (! $this->enabled()) {
            return $stats;
        }

        $limit = max(1, $limit);

        foreach ($this->candidateOrdersQuery()->limit(self::SCAN_CAP)->get() as $order) {
            if ($stats['checked'] >= $limit) {
                break;
            }

            if (Cache::has($this->triedRecentlyKey($order))) {
                continue;
            }

            if (! $this->reserveEligibility->shouldReserve($order)) {
                continue;
            }

            $result = $this->repairOrder($order);
            $stats['checked']++;
            $stats[$result]++;
            $stats['lines'][] = sprintf('%s / %s: %s', $order->channel, $order->order_ref, match ($result) {
                self::RESULT_RESERVED => 'reserved',
                self::RESULT_UNLINKED => 'SKU belum link, now in the Error tab',
                default => 'could not be reserved, next try in '.self::TRY_AGAIN_AFTER_HOURS.' hours',
            });
        }

        return $stats;
    }

    public function repairOrder(MarketplaceChannelOrder $order): string
    {
        $channel = strtolower((string) $order->channel);
        $orderRef = (string) $order->order_ref;

        try {
            $result = $this->backfill->backfillOrder($order, execute: true);

            if ($result['eligible'] && ! $result['has_lines']) {
                // No stored item list: read the order again, the detail read reserves in the same step.
                $this->pageRefresh->refreshOne($order);
            } elseif ($result['new_item_ids'] !== []) {
                $this->crossChannelHook->afterNewReservations(
                    $channel,
                    $orderRef,
                    (int) $order->aria_warehouse_id,
                    $result['new_item_ids'],
                );
            }
        } catch (Throwable $e) {
            Log::warning('Omnichannel missing reservation repair failed', [
                'channel' => $channel,
                'order_ref' => $orderRef,
                'message' => $e->getMessage(),
            ]);
        }

        $this->workflowResolver->refreshByOrderRef($channel, $orderRef);

        if (MarketplaceOnOrderReservation::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->exists()) {
            Log::info('Omnichannel missing reservation repaired', ['channel' => $channel, 'order_ref' => $orderRef]);

            return self::RESULT_RESERVED;
        }

        if (MarketplaceOnOrderPendingLine::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->whereNull('resolved_at')
            ->exists()) {
            return self::RESULT_UNLINKED;
        }

        Cache::put($this->triedRecentlyKey($order), true, now()->addHours(self::TRY_AGAIN_AFTER_HOURS));

        return self::RESULT_NOT_REPAIRED;
    }

    private function triedRecentlyKey(MarketplaceChannelOrder $order): string
    {
        return 'omnichannel:missing-reservation-repair:'.$order->id;
    }
}
