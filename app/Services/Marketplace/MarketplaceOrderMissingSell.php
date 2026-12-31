<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;

/**
 * Why an order that left the warehouse has no SELL and will not get one by itself: the reasons behind the
 * Error tab's "Belum scan", "Belum unduh AWB", "Lewat 30 hari" and "Belum ada SELL".
 *
 * This only explains. The cron still posts from Siap Kirim alone (ari, 2026-12-31).
 */
class MarketplaceOrderMissingSell
{
    public function __construct(
        private OmnichannelPostSellEligibility $eligibility,
        private MarketplaceChannelOrderWorkflowResolver $workflowResolver,
        private OmnichannelFlexiSellWarehouseResolver $flexiSellWarehouseResolver,
        private MarketplaceSellPostGuard $sellPostGuard,
    ) {}

    /**
     * The caller has already ruled out an existing SELL and "Tandai selesai".
     *
     * @return array{status: string, message: string}|null Null: not shipped, or the SELL only needs time
     */
    public function reason(MarketplaceChannelOrder $order): ?array
    {
        if (! $this->eligibility->masterEnabled() || ! $this->eligibility->passesChannelAllowlist($order)) {
            return null;
        }

        $inSiapKirim = $this->workflowResolver->orderEnteredSiapKirim($order);
        $inWindow = $this->eligibility->passesRollingWindow($order);
        if ($inSiapKirim && $inWindow) {
            return null; // The cron's turn.
        }

        $cancelled = $this->eligibility->orderIsCancelled($order);
        $leftWarehouse = $cancelled
            ? $this->eligibility->cancelledAfterLeavingStillNeedsSell($order)
            : $inSiapKirim || MarketplaceOrderShippedEvidence::statusIsShipped((string) $order->channel, $order->order_status);
        if (! $leftWarehouse) {
            return null;
        }

        // FLEXI has its own states: waiting for COMPLETED / escrow, or a block reason when ops must act.
        if ($this->flexiSellWarehouseResolver->flexiShopIdForOrder($order) > 0) {
            return null;
        }

        $invoice = $this->eligibility->resolveInvoice($order);
        if ($this->sellPostGuard->jubelioQueueBlocksNative($invoice, $order->order_ref)) {
            return null; // Jubelio's turn.
        }

        if (! $inWindow) {
            return [
                'status' => MarketplaceChannelOrderWorkflowStatus::ERROR_TOO_OLD,
                'message' => sprintf(
                    'Order lebih dari %d hari, SELL tidak diposting otomatis lagi. Buat SELL manual dengan invoice %s, atau klik Tandai selesai.',
                    (int) config('marketplace.post_sell.max_age_days', 30),
                    $invoice,
                ),
            ];
        }

        if ($cancelled) {
            return [
                'status' => MarketplaceChannelOrderWorkflowStatus::ERROR_SELL_MISSING,
                'message' => OmnichannelPostSellEligibility::REJECT_CANCELLED_AFTER_SHIPPED,
            ];
        }

        // Shopee needs Unduh in Aria as well as the scan, TikTok / Tokopedia only the scan.
        $needsDownload = strtolower((string) $order->channel) === MarketplaceWebhookRecorder::CHANNEL_SHOPEE
            && $order->awb_printed_at === null;
        if ($needsDownload && $order->awb_scanned_at !== null) {
            return [
                'status' => MarketplaceChannelOrderWorkflowStatus::ERROR_NOT_DOWNLOADED,
                'message' => 'Sudah dikirim, SELL belum ada: AWB sudah di-scan tapi belum diunduh di Aria. Klik Sudah diserahkan kurir, SELL lalu diposting otomatis.',
            ];
        }

        return [
            'status' => MarketplaceChannelOrderWorkflowStatus::ERROR_NOT_SCANNED,
            'message' => $needsDownload
                ? 'Sudah dikirim, SELL belum ada: AWB belum diunduh di Aria dan belum di-scan. Klik Sudah diserahkan kurir, SELL lalu diposting otomatis.'
                : 'Sudah dikirim, SELL belum ada: AWB belum di-scan. Scan AWB atau klik Sudah diserahkan kurir, SELL lalu diposting otomatis.',
        ];
    }
}
