<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Ops-triggered refresh for Current orders list page (pagination scope only).
 * Shopee uses the same get_order_detail path as shadow compare refresh ({@see ShopeeOrderShadowRecorder::recordFromPush}).
 */
class OmnichannelOrdersPageRefreshService
{
    public function __construct(
        private MarketplaceChannelOrderWarehousePersist $warehousePersist,
        private MarketplaceChannelOrderDetailEnricher $detailEnricher,
        private ShopeeOrderShadowRecorder $shopeeShadowRecorder,
        private MarketplaceChannelOrderDataCompleteness $dataCompleteness,
        private OmnichannelPostSellOrderFlagsRefresher $postSellFlagsRefresher,
        private MarketplaceWebhookStatusPresenter $statusPresenter,
        private MarketplaceChannelOrderAwbPromoter $awbPromoter,
        private MarketplaceChannelOrderOpsBucket $opsBucket,
        private TikTokOrderReturnNotices $tikTokReturnNotices,
    ) {}

    /**
     * @param  EloquentCollection<int, MarketplaceChannelOrder>|Collection<int, MarketplaceChannelOrder>  $orders
     * @return array{refreshed: int, errors: int}
     */
    /**
     * @return array{refreshed: int, errors: int, skipped_complete: int}
     */
    public function refresh(EloquentCollection|Collection $orders, bool $refreshAll = false): array
    {
        $refreshed = 0;
        $errors = 0;
        $skippedComplete = 0;

        foreach ($orders as $order) {
            if (! $refreshAll && $this->dataCompleteness->isDataComplete($order)) {
                $skippedComplete++;

                continue;
            }
            try {
                $this->refreshOne($order);
                $refreshed++;
            } catch (Throwable $e) {
                $errors++;
                Log::warning('Omnichannel orders page refresh failed for row', [
                    'order_id' => $order->id,
                    'channel' => $order->channel,
                    'order_ref' => $order->order_ref,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return [
            'refreshed' => $refreshed,
            'errors' => $errors,
            'skipped_complete' => $skippedComplete,
        ];
    }

    public function refreshOne(MarketplaceChannelOrder $order): void
    {
        $channel = strtolower((string) $order->channel);

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $this->refreshShopeeShadowFromApi($order);
        }

        $this->warehousePersist->hydrateListPage(collect([$order]));
        $order->refresh();

        $this->detailEnricher->enrichOrder($order, forceRefresh: true);
        $order->refresh();

        $this->finishRefreshPipeline($order);
        $this->enqueueEnrichIfIncomplete($order);

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            // Get Order Detail says nothing about a return after delivery; TikTok's stored return notices do.
            $this->tikTokReturnNotices->syncOrderFromStoredNotices((string) $order->order_ref);
        }
    }

    /**
     * "Ambil data terbaru" on one order, with a message that says what it changed. "Diperbarui" alone looked
     * like nothing happened (ari, 2027-01-02), also when the marketplace had not answered.
     *
     * @return array{0: 'success'|'error', 1: string} flash key and text
     */
    public function refreshOneForUser(MarketplaceChannelOrder $order): array
    {
        $before = strtoupper(trim((string) $order->order_status));
        $hadError = filled($order->error_status ?? null);

        $this->refreshOne($order);

        $order = $order->fresh() ?? $order;
        if (filled($order->detail_enrich_error ?? null)) {
            return ['error', 'Marketplace tidak memberi data order ini, jadi tidak ada yang berubah: '.$order->detail_enrich_error];
        }

        $after = strtoupper(trim((string) $order->order_status));
        $message = 'Detail order diperbarui dari API marketplace. '
            .($after === $before ? "Status tetap {$after}." : "Status berubah: {$before} → {$after}.");
        if ($hadError) {
            $message .= blank($order->error_status ?? null)
                ? ' Error sudah hilang.'
                : ' Masih di tab Error: '.(MarketplaceChannelOrderWorkflowStatus::errorLabel((string) $order->error_status) ?? $order->error_status).'.';
        }

        return ['success', $message];
    }

    /**
     * After shadow/API writes: sync live status, recompute ops flags (no enrich queue — avoids sync-queue recursion).
     */
    public function finishRefreshPipeline(MarketplaceChannelOrder $order): void
    {
        $this->syncPlatformOrderStatusFromStoredDetail($order);
        $order->refresh();
        $this->promoteFulfillmentStatusAfterAwbProgress($order);
        $order->refresh();
        $this->postSellFlagsRefresher->refreshOrder($order);
    }

    /**
     * Hydrate channel order from an already-fresh Shopee shadow row (no second get_order_detail).
     */
    public function syncChannelOrderAfterShopeeShadow(string $orderRef): void
    {
        $orderRef = trim($orderRef);
        if ($orderRef === '' || ! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return;
        }

        $this->warehousePersist->hydrateListPage(collect([$order]));
        $order->refresh();
        $this->detailEnricher->enrichOrder($order, forceRefresh: true);
        $order->refresh();
        $this->finishRefreshPipeline($order);
        $this->enqueueEnrichIfIncomplete($order);
    }

    public function enqueueEnrichIfIncomplete(MarketplaceChannelOrder $order): void
    {
        app(OmnichannelChannelOrderEnrichDispatch::class)->dispatchIfIncomplete($order);
    }

    /**
     * Post-ingest enrich path: safe under QUEUE_CONNECTION=sync without OAuth/HTTP mocks (logs, no throw).
     */
    public function enrichAfterIngest(MarketplaceChannelOrder $order): void
    {
        try {
            $channel = strtolower((string) $order->channel);

            if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE && $order->detail_enriched_at === null) {
                try {
                    $this->refreshShopeeShadowFromApi($order);
                } catch (Throwable $e) {
                    Log::warning('Omnichannel enrich-after-ingest Shopee shadow skipped', [
                        'order_ref' => $order->order_ref,
                        'message' => $e->getMessage(),
                    ]);
                }
            }

            $this->warehousePersist->hydrateListPage(collect([$order]));
            $order->refresh();

            $this->detailEnricher->enrichOrder($order, forceRefresh: false);
            $order->refresh();

            $this->finishRefreshPipeline($order);
        } catch (Throwable $e) {
            Log::warning('Omnichannel enrich-after-ingest failed (non-fatal)', [
                'channel' => $order->channel,
                'order_ref' => $order->order_ref,
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function syncPlatformOrderStatusFromStoredDetail(MarketplaceChannelOrder $order): void
    {
        $liveStatus = $this->storedDetailPlatformStatus($order);

        if ($liveStatus === null || $liveStatus === '') {
            return;
        }

        if (strtoupper(trim((string) $order->order_status)) === $liveStatus) {
            return;
        }

        if (! $this->statusPresenter->shouldReplaceChannelOrderStatusFromEnrich($order, $liveStatus, explicitRefresh: true)) {
            return;
        }

        $order->order_status = $liveStatus;
        $order->save();
    }

    /**
     * Stored detail snapshot status, Shopee only: its shadow row is rewritten on every push and refresh, so
     * it is live.
     *
     * A TikTok / Tokopedia shadow row is written once, by the SELL line prefetch, with the status the order
     * had at that moment ({@see TikTokOrderShadowLineSummaryWriter}). It is never newer than the order row,
     * so it must not be read back as a status: on an order without AWB progress it put a COMPLETED order back
     * to IN_TRANSIT. TikTok's live status comes from Get Order Detail in
     * {@see OmnichannelTikTokAwbStaleHeal::syncOrderStatusFromApiDetail()}.
     */
    private function storedDetailPlatformStatus(MarketplaceChannelOrder $order): ?string
    {
        $channel = strtolower((string) $order->channel);

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE && Schema::hasTable('marketplace_order_shadows')) {
            $shadow = MarketplaceOrderShadow::query()
                ->where('channel', MarketplaceOrderShadow::CHANNEL_SHOPEE)
                ->where('external_order_sn', (string) $order->order_ref)
                ->first();
            if ($shadow !== null && filled($shadow->channel_status)) {
                return strtoupper(trim((string) $shadow->channel_status));
            }
        }

        return null;
    }

    public function promoteFulfillmentStatusAfterAwbProgress(MarketplaceChannelOrder $order): void
    {
        if (! $this->orderHasAwbFulfillmentProgress($order)) {
            return;
        }

        $channel = strtolower((string) $order->channel);
        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return;
        }

        $upper = strtoupper(trim((string) ($order->order_status ?? '')));

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE && $upper === 'PROCESSED') {
            $this->awbPromoter->promoteShopeeOrdersAfterAwb([$orderRef]);
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK && $upper === 'AWAITING_SHIPMENT') {
            $this->awbPromoter->promoteTikTokOrdersAfterAwb([$orderRef]);
        }
    }

    private function orderHasAwbFulfillmentProgress(MarketplaceChannelOrder $order): bool
    {
        if ($order->awb_printed_at !== null) {
            return true;
        }

        return $this->opsBucket->awbMintaDoneForOrder($order);
    }

    /**
     * Same API entry as POST /omnichannel/shopee/{ordersn}/refresh (shadow compare).
     */
    public function refreshShopeeShadowFromApi(MarketplaceChannelOrder $order): void
    {
        if (! Schema::hasTable('marketplace_order_shadows')) {
            return;
        }

        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return;
        }

        $shopId = $this->shopRefToPositiveInt($order->shop_ref);

        $shadow = MarketplaceOrderShadow::query()
            ->where('channel', MarketplaceOrderShadow::CHANNEL_SHOPEE)
            ->where('external_order_sn', $orderRef)
            ->first();

        $this->shopeeShadowRecorder->recordFromPush(
            $shopId ?? $shadow?->shop_id,
            $orderRef,
            $shadow?->channel_status ?? $order->order_status,
            (int) ($shadow?->last_push_code ?? 3),
        );
    }

    private function shopRefToPositiveInt(?string $shopRef): ?int
    {
        $shopRef = trim((string) $shopRef);
        if ($shopRef === '' || ! ctype_digit($shopRef)) {
            return null;
        }

        $id = (int) $shopRef;

        return $id > 0 ? $id : null;
    }
}
