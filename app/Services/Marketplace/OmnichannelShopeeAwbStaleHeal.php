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
        private ShopeeFlexiAwbStagingMoveCoordinator $flexiAwbStagingMove,
    ) {}

    /**
     * Persist Shopee get_order_detail status when API is ahead of stored summary (e.g. PROCESSED → READY_TO_SHIP).
     *
     * @param  array<string, mixed>|null  $orderRow  get_order_detail order_list[0]
     */
    public function syncOrderStatusFromOrderRow(MarketplaceChannelOrder $order, ?array $orderRow, bool $explicitRefresh = false): bool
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
            || ! $this->statusPresenter->shouldReplaceChannelOrderStatusFromEnrich($order, $summaryStatus, $explicitRefresh)) {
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

        $healed = $this->applyReadyStamp($order->fresh() ?? $order);
        if ($healed) {
            $flexiMoveError = $this->flexiAwbStagingMove->afterAwbPrepareSucceeded($shopId, $orderRef);
            if ($flexiMoveError !== null) {
                Log::warning('FLEXI staging MOVE after Shopee AWB stale heal failed', [
                    'order_ref' => $orderRef,
                    'shop_id' => $shopId,
                    'message' => $flexiMoveError,
                ]);
            }
        }

        return $healed;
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
