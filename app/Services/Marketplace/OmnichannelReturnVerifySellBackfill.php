<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Illuminate\Support\Facades\Log;

/**
 * Post missing native SELL before RETURN on physical Verify (TO_RETURN / legacy-style rows without resi).
 */
class OmnichannelReturnVerifySellBackfill
{
    public const SELL_FIRST_MESSAGE = 'Order dibatalkan setelah keluar gudang — posting SELL dulu (Buat Transaksi Manual di detail order), baru Verify return.';

    public function __construct(
        private OmnichannelPostReturnEligibility $returnEligibility,
        private OmnichannelPostSellEligibility $sellEligibility,
        private MarketplaceReturnPostGuard $returnPostGuard,
        private OmnichannelShippedOrderPoster $sellPoster,
    ) {}

    /**
     * @return null|string Error message when SELL cannot be ensured; null when linked or posted.
     */
    public function ensureSellExists(MarketplaceChannelOrder $order): ?string
    {
        $order->refresh();

        $sellInvoice = $this->returnEligibility->resolveLinkedSellInvoice($order);
        if ($this->returnPostGuard->linkedSellExistsForOrder($order, $sellInvoice)) {
            return null;
        }

        // Cancelled after leaving the warehouse with an open reservation: the SELL must be posted
        // first (button on the order, or the cron) — Verify does not create it on the fly.
        if ($this->sellEligibility->cancelledAfterLeavingStillNeedsSell($order)) {
            return self::SELL_FIRST_MESSAGE;
        }

        if (! $this->mayBackfillSell($order)) {
            $reason = $this->sellEligibility->rejectReason($order);

            return OmnichannelPostSellEligibility::flexiSaleIsWaiting($reason) ? $reason : 'Invoice jual tidak ditemukan.';
        }

        $result = $this->sellPoster->postOrder($order, false, true);

        $order->refresh();

        $sellInvoice = $this->returnEligibility->resolveLinkedSellInvoice($order);
        if ($this->returnPostGuard->linkedSellExistsForOrder($order, $sellInvoice)) {
            if ($result['posted'] ?? false) {
                Log::info('Omnichannel return verify backfilled SELL', [
                    'channel' => $order->channel,
                    'order_ref' => $order->order_ref,
                    'sell_invoice' => $sellInvoice,
                ]);
            }

            return null;
        }

        if (filled($result['error'] ?? null)) {
            return (string) $result['error'];
        }

        return 'Invoice jual tidak ditemukan.';
    }

    private function mayBackfillSell(MarketplaceChannelOrder $order): bool
    {
        if (! $this->returnSellBackfillAllowed($order)) {
            return false;
        }

        if ((int) ($order->aria_warehouse_id ?? 0) <= 0) {
            return false;
        }

        if (! $this->sellEligibility->passesChannelAllowlist($order)) {
            return false;
        }

        if ($this->sellEligibility->alreadyPosted($order)) {
            return false;
        }

        if (! $this->sellEligibility->passesRollingWindow($order)) {
            return false;
        }

        $reject = $this->sellEligibility->rejectReason($order);

        return $reject === null
            || $reject === OmnichannelPostSellEligibility::REJECT_SHIPPED_GATE;
    }

    /**
     * Physical verify (or legacy handoff follow-up) may backfill SELL when return gate passes —
     * independent of legacy courier handoff AWB/min-age rules.
     */
    private function returnSellBackfillAllowed(MarketplaceChannelOrder $order): bool
    {
        if (! $this->returnEligibility->passesReturnGate($order)
            && ! OmnichannelMarketplaceReturnWorkflow::orderHasCompletedTikTokOpsVerifyOverride($order)) {
            return false;
        }

        if (! $this->sellEligibility->passesChannelAllowlist($order)) {
            return false;
        }

        if ($this->sellEligibility->alreadyPosted($order)) {
            return false;
        }

        return ! $this->returnPostGuard->linkedSellExistsForOrder(
            $order,
            $this->returnEligibility->resolveLinkedSellInvoice($order),
        );
    }
}
