<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * FLEXI export shops: idempotent MOVE pickup → staging after Minta AWB, Sudah diserahkan kurir, or Lewati scan.
 */
class ShopeeFlexiAwbStagingMoveCoordinator
{
    public function __construct(
        private ShopeeSyncInvoicePrefix $invoicePrefix,
        private ShopeeFlexiStagingMovePoster $stagingMove,
        private ShopeeFlexiOnOrderFollowUp $flexiFollowUp,
        private OmnichannelPostSellLineResolver $lineResolver,
        private ShopeeFlexiStagingMoveBack $moveBack,
        private OmnichannelPostSellOrderFlagsRefresher $flagsRefresher,
    ) {}

    /**
     * @return string|null User-visible error when MOVE was attempted but failed; null on success or skip
     */
    public function afterAwbPrepareSucceeded(int $shopId, string $orderRef): ?string
    {
        return $this->afterFlexiOpsTrigger($shopId, $orderRef);
    }

    /**
     * @return string|null User-visible error when MOVE was attempted but failed; null on success or skip
     */
    public function afterFlexiOpsTrigger(int $shopId, string $orderRef): ?string
    {
        if ($shopId <= 0 || trim($orderRef) === '' || ! $this->invoicePrefix->isFlexiExportShop($shopId)) {
            return null;
        }

        try {
            return $this->moveToStaging($shopId, $orderRef);
        } finally {
            // The MOVE does not touch the order row, so its stored warning would stay (or never appear).
            $order = MarketplaceChannelOrder::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                ->where('order_ref', $orderRef)
                ->first();
            if ($order !== null) {
                $this->flagsRefresher->refreshOrder($order);
            }
        }
    }

    private function moveToStaging(int $shopId, string $orderRef): ?string
    {
        $order = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderRef)
            ->first();

        $warehouseId = (int) ($order?->aria_warehouse_id ?? 0);
        if ($warehouseId <= 0) {
            return 'FLEXI MOVE ditahan — gudang pickup belum dipetakan pada order ini.';
        }

        if ($order === null) {
            return 'FLEXI MOVE ditahan — order tidak ditemukan di omnichannel.';
        }

        if ($this->moveBack->isCancelled($order)) {
            return 'FLEXI MOVE dilewati — order sudah dibatalkan.';
        }

        $lines = $this->lineResolver->persistedLinesForOrder($order);
        if ($lines === []) {
            $lines = $this->linesFromShadow($shopId, $orderRef);
        }
        if ($lines === []) {
            return 'FLEXI MOVE ditahan — baris item order tidak ditemukan.';
        }

        $result = $this->stagingMove->postIfNeeded($shopId, $orderRef, $warehouseId, $lines);
        if ($result['error'] !== null && ! $result['posted']) {
            return $result['error'];
        }

        // The cancel push can land while Minta AWB is running, before the MOVE existed.
        $order->refresh();
        if ($result['posted'] && $this->moveBack->isCancelled($order)) {
            $this->moveBack->afterCancel($order);

            return 'FLEXI MOVE dibatalkan — order sudah dibatalkan.';
        }

        try {
            $this->flexiFollowUp->afterStagingMove($shopId, $orderRef, $warehouseId, $lines);
        } catch (Throwable $e) {
            Log::warning('FLEXI listing sync after AWB staging move failed', [
                'order_ref' => $orderRef,
                'shop_id' => $shopId,
                'message' => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function linesFromShadow(int $shopId, string $orderRef): array
    {
        $shadow = MarketplaceOrderShadow::query()
            ->where('channel', MarketplaceOrderShadow::CHANNEL_SHOPEE)
            ->where('shop_id', $shopId)
            ->where('external_order_sn', $orderRef)
            ->first();

        if ($shadow === null || ! is_array($shadow->line_summary['lines'] ?? null)) {
            return [];
        }

        return $shadow->line_summary['lines'];
    }
}
