<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Services\Shopee\ShopeeShippingDocumentService;
use Illuminate\Support\Facades\Log;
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
    ) {}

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