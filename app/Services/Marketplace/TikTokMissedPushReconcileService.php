<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceMissedPushGap;
use App\Models\MarketplaceReconciledOrder;
use App\Models\MarketplaceWarehouseSync;
use App\Models\TiktokShopSync;
use App\Services\Marketplace\Contracts\MissedPushChannelReconciler;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * TikTok Shop and Tokopedia orders that TikTok has and Aria never stored (a webhook that never arrived).
 *
 * Reads each mapped shop's own order list (Get Order List, by creation time; Tokopedia orders of the shop
 * are in the same list) and compares it with marketplace_channel_orders. A missing order is brought in
 * through {@see TikTokOrderPullService}, the same steps as a webhook: event, order row, detail read and
 * reservation. Orders Aria already has are left alone; status changes are not replayed here.
 */
class TikTokMissedPushReconcileService implements MissedPushChannelReconciler
{
    /** Safety stop per shop: a page token that never ends must not keep the cron pass busy. */
    private const MAX_PAGES_PER_SHOP = 400;

    public function __construct(
        private TikTokShopOpenApiService $openApi,
        private TikTokOrderPullService $pull,
        private MarketplaceWebhookStatusPresenter $statusPresenter,
        private MarketplaceReconciledOrderRecorder $reconciledRecorder,
    ) {}

    public function channel(): string
    {
        return MarketplaceWebhookRecorder::CHANNEL_TIKTOK;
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

        if ($this->openApi->isMock()) {
            return $summary;
        }

        if (! (bool) config('marketplace.webhook.unified_storage', false)) {
            $summary['errors'][] = 'TikTok: MARKETPLACE_WEBHOOK_UNIFIED_STORAGE=false, order tidak bisa disimpan.';

            return $summary;
        }

        $createdTo = time() - ($this->minAgeMinutes() * 60);
        $createdFrom = time() - ($this->windowDays($days) * 86_400);
        $onlyShopRef = $onlyShopRef !== null ? trim($onlyShopRef) : '';

        foreach ($this->mappedShopRefs() as $shopRef) {
            if ($onlyShopRef !== '' && $shopRef !== $onlyShopRef) {
                continue;
            }

            $summary['shops']++;
            $summary['shop_refs'][] = $shopRef;

            try {
                $this->reconcileShop($shopRef, $createdFrom, $createdTo, $ingestGaps, $summary);
            } catch (Throwable $e) {
                $summary['errors'][] = "Shop {$shopRef}: ".$e->getMessage();
            }
        }

        if ($summary['errors'] !== []) {
            Log::warning('TikTok missed-push reconcile completed with errors', [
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
     * @return array<string, mixed> {@see TikTokOrderPullService::pullAndIngestOrder()}
     */
    public function ingestGap(MarketplaceMissedPushGap $gap): array
    {
        $result = $this->pull->pullAndIngestOrder((string) $gap->shop_ref, (string) $gap->order_ref);

        if (($result['ingested'] ?? false) && $this->knownOrderRefs([(string) $gap->order_ref]) !== []) {
            $this->recordReconciledIngest(
                (string) $gap->shop_ref,
                (string) $gap->order_ref,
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
            channel: MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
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

    /**
     * @param  array<string, mixed>  $summary
     */
    private function reconcileShop(string $shopRef, int $createdFrom, int $createdTo, bool $ingestGaps, array &$summary): void
    {
        $shopCipher = (string) ($this->openApi->resolveShopCipherForOrderDetail(null, $shopRef) ?? '');
        if ($shopCipher === '') {
            $summary['errors'][] = "Shop {$shopRef}: shop_cipher tidak ditemukan.";

            return;
        }

        $pageToken = null;
        $seenTokens = [];
        $pages = 0;

        do {
            $response = $this->openApi->searchOrders(
                $shopCipher,
                ['create_time_ge' => $createdFrom, 'create_time_lt' => $createdTo],
                $this->pageSize(),
                $pageToken,
            );

            if ($response === null) {
                $error = $this->openApi->getLastOpenApiError();
                $summary['errors'][] = "Shop {$shopRef}: Get Order List gagal"
                    .(filled($error['message'] ?? null) ? ' ('.$error['message'].')' : '').'.';

                return;
            }

            $rows = $this->orderRows($response);
            if ($rows === []) {
                return;
            }

            $known = $this->knownOrderRefs(array_keys($rows));

            foreach ($rows as $orderRef => $row) {
                $summary['orders_seen']++;

                if (isset($known[$orderRef])) {
                    $this->closeGapIfOpen($orderRef, $shopRef);
                    $summary['skipped']++;

                    continue;
                }

                $this->handleMissingOrder($shopRef, $orderRef, $row, $ingestGaps, $summary);
            }

            $pages++;
            $pageToken = trim((string) ($response['data']['next_page_token'] ?? ''));
            if ($pageToken === '' || isset($seenTokens[$pageToken])) {
                break;
            }
            $seenTokens[$pageToken] = true;
        } while ($pages < self::MAX_PAGES_PER_SHOP);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $summary
     */
    private function handleMissingOrder(string $shopRef, string $orderRef, array $row, bool $ingestGaps, array &$summary): void
    {
        $status = strtoupper(trim((string) ($row['status'] ?? $row['order_status'] ?? '')));

        // A cancelled order that Aria never had holds no stock and needs nobody: it is not brought in.
        if ($this->statusIgnored($status)) {
            $summary['ignored']++;

            return;
        }

        $updateTime = is_numeric($row['update_time'] ?? null) ? (int) $row['update_time'] : 0;
        $platformUpdateAt = $updateTime > 0
            ? Carbon::createFromTimestamp($updateTime, config('app.timezone'))
            : null;
        $createTime = is_numeric($row['create_time'] ?? $row['order_create_time'] ?? null)
            ? (int) ($row['create_time'] ?? $row['order_create_time'])
            : 0;
        $platformCreatedAt = $createTime > 0
            ? Carbon::createFromTimestamp($createTime, config('app.timezone'))
            : null;

        if ($this->queueGap($shopRef, $orderRef, $status, $platformUpdateAt)) {
            $summary['gaps_queued']++;
        }

        $found = ['shop_ref' => $shopRef, 'order_ref' => $orderRef, 'order_status' => $status, 'outcome' => 'gap'];

        if ($ingestGaps && ! MarketplaceMissedPushReconcileService::takeIngestSlot($summary)) {
            $found['outcome'] = 'tunda';
        } elseif ($ingestGaps) {
            $ingest = $this->pull->pullAndIngestOrder($shopRef, $orderRef);

            if (($ingest['error'] ?? null) !== null) {
                $summary['errors'][] = "Shop {$shopRef} order {$orderRef}: ".$ingest['error'];
                $found['outcome'] = 'gagal';
            } elseif (($ingest['ingested'] ?? false) && $this->knownOrderRefs([$orderRef]) !== []) {
                $this->markGapIngested($orderRef);
                $this->recordReconciledIngest(
                    $shopRef,
                    $orderRef,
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

    /**
     * Shops with at least one platform warehouse mapped to an Aria gudang.
     *
     * @return list<string>
     */
    private function mappedShopRefs(): array
    {
        $refs = [];

        if (Schema::hasTable('marketplace_warehouse_syncs')) {
            $refs = MarketplaceWarehouseSync::query()
                ->where('channel', MarketplaceWarehouseSync::CHANNEL_TIKTOK)
                ->where('warehouse_id', '>', 0)
                ->where('shop_ref', '!=', '')
                ->distinct()
                ->pluck('shop_ref')
                ->all();
        }

        if (Schema::hasTable('tiktok_shop_syncs')) {
            $refs = array_merge($refs, TiktokShopSync::query()
                ->where('warehouse_id', '>', 0)
                ->where('shop_ref', '!=', '')
                ->pluck('shop_ref')
                ->all());
        }

        $refs = array_values(array_unique(array_filter(array_map(
            fn ($ref): string => trim((string) $ref),
            $refs,
        ), fn (string $ref): bool => $ref !== '')));
        sort($refs);

        return $refs;
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, array<string, mixed>> order id => order row
     */
    private function orderRows(array $response): array
    {
        $orders = $response['data']['orders'] ?? $response['data']['order_list'] ?? [];
        if (! is_array($orders)) {
            return [];
        }

        $rows = [];
        foreach ($orders as $row) {
            if (! is_array($row)) {
                continue;
            }

            $orderRef = trim((string) ($row['id'] ?? $row['order_id'] ?? ''));
            if ($orderRef !== '') {
                $rows[$orderRef] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param  list<string|int>  $orderRefs
     * @return array<string, true>
     */
    private function knownOrderRefs(array $orderRefs): array
    {
        if ($orderRefs === []) {
            return [];
        }

        return MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->whereIn('order_ref', array_map('strval', $orderRefs))
            ->pluck('order_ref')
            ->mapWithKeys(fn ($ref): array => [(string) $ref => true])
            ->all();
    }

    private function statusIgnored(string $status): bool
    {
        if ($status !== '' && $this->statusPresenter->isTerminalCancelledStatus(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, $status)) {
            return true;
        }

        $ignored = config('marketplace.missed_push_reconcile.tiktok.ignored_statuses', ['CANCELLED']);

        return in_array($status, array_map(
            fn ($value): string => strtoupper(trim((string) $value)),
            is_array($ignored) ? $ignored : [],
        ), true);
    }

    private function queueGap(string $shopRef, string $orderRef, string $status, ?Carbon $platformUpdateAt): bool
    {
        if (! Schema::hasTable('marketplace_missed_push_gaps')) {
            return false;
        }

        $gap = MarketplaceMissedPushGap::query()->firstOrNew([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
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
        $gap->order_status = $status !== '' ? $status : null;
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
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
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
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('order_ref', $orderRef)
            ->whereNull('ingested_at')
            ->update(['ingested_at' => now(), 'shop_ref' => $shopRef]);
    }

    private function windowDays(?int $days): int
    {
        $max = max(1, (int) config('marketplace.missed_push_reconcile.max_days', 30));
        $default = max(1, (int) config('marketplace.missed_push_reconcile.days', 14));

        return min($days !== null && $days > 0 ? $days : $default, $max);
    }

    /** A webhook for an order placed a moment ago may still be on its way. */
    private function minAgeMinutes(): int
    {
        return max(0, (int) config('marketplace.missed_push_reconcile.tiktok.min_age_minutes', 30));
    }

    private function pageSize(): int
    {
        return max(1, min(100, (int) config('marketplace.missed_push_reconcile.tiktok.page_size', 50)));
    }
}
