<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Services\Shopee\ShopeeShippingDocumentService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Heal Menunggu label when Shopee get_shipping_document_result is already READY (e.g. after Minta poll timeout).
 */
class OmnichannelShopeeAwbStaleHeal
{
    public function __construct(
        private MarketplaceChannelOrderAwbDocumentState $awbDocumentState,
        private OmnichannelPostSellOrderFlagsRefresher $postSellFlagsRefresher,
        private ShopeeShippingDocumentService $shopeeAwb,
        private OmnichannelShopeeOrderTrackingPersist $orderTrackingPersist,
        private MarketplaceWebhookStatusPresenter $statusPresenter,
    ) {}

    /**
     * Persist Shopee get_order_detail status when API is ahead of stored summary (e.g. PROCESSED → READY_TO_SHIP).
     *
     * @param  array<string, mixed>|null  $orderRow  get_order_detail order_list[0]
     */
    public function syncOrderStatusFromOrderRow(MarketplaceChannelOrder $order, ?array $orderRow): bool
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'order_status')) {
            return false;
        }

        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return false;
        }

        if (! is_array($orderRow)) {
            return false;
        }

        $ingestStatus = isset($orderRow['order_status']) ? trim((string) $orderRow['order_status']) : '';
        if ($ingestStatus === '') {
            return false;
        }

        $summaryStatus = $this->statusPresenter->resolveSummaryStatusForChannelOrder(
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            $ingestStatus,
            $orderRow,
        );

        if ($summaryStatus === null
            || ! $this->statusPresenter->shouldReplaceChannelOrderStatusFromEnrich($order, $summaryStatus)) {
            return false;
        }

        $order->order_status = $summaryStatus;
        $order->save();
        $this->postSellFlagsRefresher->refreshOrder($order);

        return true;
    }

    public function attemptHeal(MarketplaceChannelOrder $order): bool
    {
        if (! $this->orderPendingWithoutReady($order)) {
            return false;
        }

        $shopId = $this->shopIdFromOrder($order);
        if ($shopId <= 0) {
            return false;
        }

        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return false;
        }

        try {
            if (! $this->shopeeAwb->orderShippingDocumentsReady($shopId, $orderRef)) {
                return false;
            }
        } catch (Throwable $e) {
            Log::info('Shopee AWB stale heal probe skipped', [
                'order_ref' => $orderRef,
                'message' => $e->getMessage(),
            ]);

            return false;
        }

        $trackingMap = $this->shopeeAwb->collectTrackingForOrderSns($shopId, [$orderRef]);
        if (isset($trackingMap[$orderRef]) && $trackingMap[$orderRef] !== '') {
            $this->orderTrackingPersist->persistForShopChannel(
                MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
                [$orderRef => $trackingMap[$orderRef]],
            );
            $order->refresh();
        }

        return $this->applyReadyStamp($order->fresh() ?? $order);
    }

    /**
     * Batch heal for Minta / Unduh selections (one get_shipping_document_result call per ≤50 pending orders).
     *
     * @param  list<string>  $orderRefs
     * @return list<string> order_ref values marked awb_document_ready_at
     */
    public function attemptHealOrderRefsForShop(int $shopId, array $orderRefs): array
    {
        if ($shopId <= 0 || ! $this->awbDocumentState->columnsEnabled()) {
            return [];
        }

        $orderRefs = array_values(array_unique(array_filter(array_map(
            static fn ($ref) => trim((string) $ref),
            $orderRefs,
        ))));

        if ($orderRefs === []) {
            return [];
        }

        $pendingRefs = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->whereIn('order_ref', $orderRefs)
            ->whereNull('awb_document_ready_at')
            ->pluck('order_ref')
            ->all();

        if ($pendingRefs === []) {
            return [];
        }

        try {
            $readyRefs = $this->shopeeAwb->orderRefsWithAllPackagesReady($shopId, $pendingRefs);
        } catch (Throwable $e) {
            Log::info('Shopee AWB stale heal batch probe skipped', [
                'shop_id' => $shopId,
                'message' => $e->getMessage(),
            ]);

            return [];
        }

        if ($readyRefs === []) {
            return [];
        }

        $trackingMap = $this->shopeeAwb->collectTrackingForOrderSns($shopId, $readyRefs);
        if ($trackingMap !== []) {
            $this->orderTrackingPersist->persistForShopChannel(
                MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
                $trackingMap,
            );
        }

        $channel = MarketplaceWebhookRecorder::CHANNEL_SHOPEE;
        $this->awbDocumentState->markDocumentReady($channel, $readyRefs);

        foreach ($readyRefs as $orderRef) {
            $order = MarketplaceChannelOrder::query()
                ->where('channel', $channel)
                ->where('order_ref', $orderRef)
                ->first();
            if ($order !== null) {
                $this->postSellFlagsRefresher->refreshOrder($order);
            }
        }

        return array_values(array_unique($readyRefs));
    }

    public function orderPendingWithoutReady(MarketplaceChannelOrder $order): bool
    {
        if (! $this->awbDocumentState->columnsEnabled()) {
            return false;
        }

        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return false;
        }

        if (blank($order->awb_document_requested_at ?? null)) {
            return false;
        }

        return blank($order->awb_document_ready_at ?? null);
    }

    private function applyReadyStamp(MarketplaceChannelOrder $order): bool
    {
        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return false;
        }

        $channel = MarketplaceWebhookRecorder::CHANNEL_SHOPEE;
        $this->awbDocumentState->markDocumentReady($channel, [$orderRef]);
        $order->refresh();
        $this->postSellFlagsRefresher->refreshOrder($order);

        return true;
    }

    private function shopIdFromOrder(MarketplaceChannelOrder $order): int
    {
        $shopRef = trim((string) ($order->shop_ref ?? ''));
        if ($shopRef === '' || ! ctype_digit($shopRef)) {
            return 0;
        }

        $id = (int) $shopRef;

        return $id > 0 ? $id : 0;
    }
}