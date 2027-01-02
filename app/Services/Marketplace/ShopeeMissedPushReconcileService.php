<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceMissedPushGap;
use App\Models\MarketplaceReconciledOrder;
use App\Models\MarketplaceWarehouseSync;
use App\Models\ShopeeFlexiShop;
use App\Models\Shopeesync;
use App\Services\Marketplace\Contracts\MissedPushChannelReconciler;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Detect Shopee orders visible on platform API with no marketplace_channel_orders row (missed push/webhook).
 * Ingests first-time gaps only — does not replay status updates for known orders.
 */
class ShopeeMissedPushReconcileService implements MissedPushChannelReconciler
{
    /** Shopee's get_order_list accepts at most this many days between time_from and time_to. */
    private const MAX_LIST_WINDOW_DAYS = 15;

    public function __construct(
        private ShopeeAdminOpenApiService $shopeeApi,
        private ShopeeOrderPollService $poll,
        private MarketplaceReconciledOrderRecorder $reconciledRecorder,
    ) {}

    public function channel(): string
    {
        return MarketplaceWebhookRecorder::CHANNEL_SHOPEE;
    }

    public function enabled(): bool
    {
        return MarketplaceMissedPushReconcileService::channelsEnabled();
    }

    public function reconcile(?string $onlyShopRef = null, ?int $days = null, bool $ingestGaps = true): array
    {
        $summary = MarketplaceMissedPushReconcileService::emptySummary();

        if (! $this->enabled() || ! Schema::hasTable('marketplace_channel_orders')) {
            return $summary;
        }

        $timeTo = time();
        $timeFrom = $timeTo - ($this->windowDays($days) * 86_400);
        $statuses = $this->actionableStatuses();
        $onlyShopId = is_numeric($onlyShopRef) ? (int) $onlyShopRef : null;

        foreach ($this->shopIds() as $shopId) {
            if ($onlyShopRef !== null && trim($onlyShopRef) !== '' && $shopId !== $onlyShopId) {
                continue;
            }

            $summary['shops']++;
            $summary['shop_refs'][] = (string) $shopId;

            if (! $this->shopeeApi->hasShopAuthorizationFor($shopId)) {
                $summary['errors'][] = "Shop {$shopId}: belum diotorisasi di Shopee Admin OAuth.";

                continue;
            }

            // A network error from Shopee throws; the other shops are still checked.
            try {
                foreach ($statuses as $orderStatus) {
                    foreach ($this->listWindows($timeFrom, $timeTo) as [$windowFrom, $windowTo]) {
                        $this->reconcileShopStatus($shopId, $orderStatus, $windowFrom, $windowTo, $ingestGaps, $summary);
                    }
                }
            } catch (Throwable $e) {
                $summary['errors'][] = "Shop {$shopId}: ".$e->getMessage();
            }

            if (Schema::hasTable('shopee_syncs') && Schema::hasColumn('shopee_syncs', 'last_order_poll_at')) {
                Shopeesync::query()
                    ->where('shop_id', $shopId)
                    ->update(['last_order_poll_at' => now()]);
            }
        }

        if ($summary['errors'] !== []) {
            Log::warning('Shopee missed-push reconcile completed with errors', [
                'shops' => $summary['shops'],
                'orders_seen' => $summary['orders_seen'],
                'gaps_queued' => $summary['gaps_queued'],
                'ingested' => $summary['ingested'],
                'errors' => $summary['errors'],
            ]);
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function reconcileShopStatus(
        int $shopId,
        string $orderStatus,
        int $timeFrom,
        int $timeTo,
        bool $ingestGaps,
        array &$summary,
    ): void {
        $shopRef = (string) $shopId;
        $cursor = '';

        do {
            $listBody = $this->shopeeApi->getOrderList($shopId, [
                'time_range_field' => 'update_time',
                'time_from' => $timeFrom,
                'time_to' => $timeTo,
                'page_size' => 100,
                'cursor' => $cursor,
                'order_status' => $orderStatus,
            ]);

            if ($listBody === null) {
                $summary['errors'][] = "Shop {$shopId}: get_order_list gagal ({$orderStatus}).";

                return;
            }

            $response = $listBody['response'] ?? $listBody;
            if (! is_array($response)) {
                return;
            }

            $orderList = $response['order_list'] ?? [];
            if (! is_array($orderList)) {
                $orderList = [];
            }

            foreach ($orderList as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $orderSn = (string) ($row['order_sn'] ?? $row['ordersn'] ?? '');
                if ($orderSn === '') {
                    continue;
                }

                $summary['orders_seen']++;

                if ($this->orderExistsInAria($orderSn)) {
                    $this->closeGapIfOpen($orderSn, $shopRef);
                    $summary['skipped']++;

                    continue;
                }

                $status = (string) ($row['order_status'] ?? $orderStatus);
                $updateTime = isset($row['update_time']) ? (int) $row['update_time'] : null;
                $platformUpdateAt = $updateTime !== null && $updateTime > 0
                    ? Carbon::createFromTimestamp($updateTime, config('app.timezone'))
                    : null;
                $createTime = isset($row['create_time']) ? (int) $row['create_time'] : null;
                $platformCreatedAt = $createTime !== null && $createTime > 0
                    ? Carbon::createFromTimestamp($createTime, config('app.timezone'))
                    : null;

                if ($this->queueGap($shopRef, $orderSn, $status, $platformUpdateAt)) {
                    $summary['gaps_queued']++;
                }

                $found = ['shop_ref' => $shopRef, 'order_ref' => $orderSn, 'order_status' => $status, 'outcome' => 'gap'];

                if ($ingestGaps && ! MarketplaceMissedPushReconcileService::takeIngestSlot($summary)) {
                    $found['outcome'] = 'tunda';
                } elseif ($ingestGaps) {
                    $ingest = $this->poll->pullAndIngestOrder(
                        $shopId,
                        $orderSn,
                        $status,
                        $updateTime ?? $timeTo,
                    );

                    if (($ingest['error'] ?? null) !== null) {
                        $summary['errors'][] = "Shop {$shopId} order {$orderSn}: ".$ingest['error'];
                        $found['outcome'] = 'gagal';
                    } elseif ($ingest['ingested'] && $this->orderExistsInAria($orderSn)) {
                        $this->markGapIngested($orderSn);
                        $this->recordReconciledIngest(
                            $shopRef,
                            $orderSn,
                            $status,
                            $platformCreatedAt,
                            $platformUpdateAt,
                        );
                        $summary['ingested']++;
                        $found['outcome'] = 'ingest';
                    }
                }

                MarketplaceMissedPushReconcileService::rememberFound($summary, $found);
            }

            $more = (bool) ($response['more'] ?? false);
            $cursor = (string) ($response['next_cursor'] ?? '');
        } while ($more && $cursor !== '');
    }

    /**
     * Every Shopee shop Aria takes orders from, each once: shops with a mapped pickup gudang (one shop
     * can have several rows, one per gudang) and the FLEXI export shops, which have no row of their own
     * in the warehouse map.
     *
     * @return list<int>
     */
    private function shopIds(): array
    {
        $ids = [];

        if (Schema::hasTable('shopee_syncs')) {
            $ids = Shopeesync::query()
                ->where('shop_id', '>', 0)
                ->where('warehouse_id', '>', 0)
                ->distinct()
                ->pluck('shop_id')
                ->all();
        }

        if (Schema::hasTable('marketplace_warehouse_syncs')) {
            $ids = array_merge($ids, MarketplaceWarehouseSync::query()
                ->where('channel', MarketplaceWarehouseSync::CHANNEL_SHOPEE)
                ->where('warehouse_id', '>', 0)
                ->where('shop_ref', '!=', '')
                ->distinct()
                ->pluck('shop_ref')
                ->all());
        }

        if (Schema::hasTable('shopee_flexi_shops')) {
            $ids = array_merge($ids, ShopeeFlexiShop::query()
                ->where('shop_id', '>', 0)
                ->pluck('shop_id')
                ->all());
        }

        $ids = array_values(array_unique(array_filter(
            array_map(fn ($id): int => is_numeric($id) ? (int) $id : 0, $ids),
            fn (int $id): bool => $id > 0,
        )));
        sort($ids);

        return $ids;
    }

    /**
     * @return list<array{0: int, 1: int}> [time_from, time_to] pieces Shopee accepts, oldest first
     */
    private function listWindows(int $timeFrom, int $timeTo): array
    {
        $step = self::MAX_LIST_WINDOW_DAYS * 86_400;
        $windows = [];

        for ($from = $timeFrom; $from < $timeTo; $from += $step) {
            $windows[] = [$from, min($from + $step, $timeTo)];
        }

        return $windows;
    }

    public function ingestGap(MarketplaceMissedPushGap $gap): array
    {
        $shopId = (int) $gap->shop_ref;
        $orderSn = (string) $gap->order_ref;

        $result = $this->poll->pullAndIngestOrder(
            $shopId,
            $orderSn,
            $gap->order_status,
            $gap->platform_update_at?->getTimestamp(),
        );

        if (($result['ingested'] ?? false) && $this->orderExistsInAria($orderSn)) {
            $this->recordReconciledIngest(
                (string) $gap->shop_ref,
                $orderSn,
                $gap->order_status,
                null,
                $gap->platform_update_at,
                MarketplaceReconciledOrder::INGEST_VIA_MANUAL,
                $gap->id,
                $gap->detected_at,
            );
        }

        return $result;
    }

    /**
     * Dates read from a stored gap row are CarbonImmutable (Date::use in AppServiceProvider), dates built
     * from a marketplace timestamp are Carbon: accept both.
     */
    private function recordReconciledIngest(
        string $shopRef,
        string $orderRef,
        ?string $orderStatusAtDetect,
        ?CarbonInterface $platformCreatedAt,
        ?CarbonInterface $platformUpdateAt,
        ?string $ingestVia = null,
        ?int $missedPushGapId = null,
        ?CarbonInterface $detectedAt = null,
    ): void {
        $run = MarketplaceMissedPushReconcileRunHolder::current();

        $this->reconciledRecorder->recordSuccessfulIngest(
            channel: MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            shopRef: $shopRef,
            orderRef: $orderRef,
            ingestVia: $ingestVia ?? $run?->ingestVia ?? MarketplaceReconciledOrder::INGEST_VIA_CLI,
            platformCreatedAt: $platformCreatedAt,
            platformUpdateAt: $platformUpdateAt,
            orderStatusAtDetect: $orderStatusAtDetect,
            detectedAt: $detectedAt,
            missedPushGapId: $missedPushGapId,
            reconcileRunId: $run?->runId,
        );
    }

    private function orderExistsInAria(string $orderRef): bool
    {
        return MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderRef)
            ->exists();
    }

    private function queueGap(
        string $shopRef,
        string $orderRef,
        string $status,
        ?Carbon $platformUpdateAt,
    ): bool {
        if (! Schema::hasTable('marketplace_missed_push_gaps')) {
            return false;
        }

        $gap = MarketplaceMissedPushGap::query()->firstOrNew([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'order_ref' => $orderRef,
        ]);

        if ($gap->exists && $gap->ingested_at !== null) {
            return false;
        }

        $wasNew = ! $gap->exists;

        if ($wasNew) {
            $gap->detected_at = now();
        }

        $gap->shop_ref = $shopRef;
        $gap->order_status = $status;
        $gap->platform_update_at = $platformUpdateAt;
        $gap->save();

        return $wasNew;
    }

    private function markGapIngested(string $orderRef): void
    {
        if (! Schema::hasTable('marketplace_missed_push_gaps')) {
            return;
        }

        MarketplaceMissedPushGap::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderRef)
            ->whereNull('ingested_at')
            ->update(['ingested_at' => now()]);
    }

    private function closeGapIfOpen(string $orderRef, string $shopRef): void
    {
        if (! Schema::hasTable('marketplace_missed_push_gaps')) {
            return;
        }

        MarketplaceMissedPushGap::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderRef)
            ->whereNull('ingested_at')
            ->update([
                'ingested_at' => now(),
                'shop_ref' => $shopRef,
            ]);
    }

    private function windowDays(?int $days): int
    {
        $max = max(1, (int) config('marketplace.missed_push_reconcile.max_days', 30));
        $default = max(1, (int) config('marketplace.missed_push_reconcile.days', 14));

        if ($days !== null && $days > 0) {
            return min($days, $max);
        }

        return min($default, $max);
    }

    /**
     * @return list<string>
     */
    private function actionableStatuses(): array
    {
        $configured = config('marketplace.missed_push_reconcile.shopee.order_statuses', []);

        if (is_array($configured) && $configured !== []) {
            return array_values(array_filter(array_map('strval', $configured)));
        }

        return [
            'UNPAID',
            'READY_TO_SHIP',
            'PROCESSED',
            'SHIPPED',
        ];
    }
}
