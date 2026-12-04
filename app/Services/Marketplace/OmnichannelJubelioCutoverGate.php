<?php

namespace App\Services\Marketplace;

use App\Models\Jubelioorder;

/**
 * Cutover: stop omnichannel ingress from feeding jubelioorders; skip Jubelio cron SELL for native invoices.
 */
class OmnichannelJubelioCutoverGate
{
    public function __construct(
        private ShopeeSyncInvoicePrefix $shopeeInvoicePrefix,
    ) {}

    /** Omnichannel ingress never creates jubelioorders (AWB / Shopee push). */
    public function stopFeedingJubelioQueue(): bool
    {
        return true;
    }

    public function jubelioShouldSkipNativeMarketplaceSell(Jubelioorder $order): bool
    {
        if ($order->type !== 'SELL') {
            return false;
        }

        return $this->isNativeMarketplaceInvoice((string) ($order->invoice ?? ''));
    }

    public function isNativeMarketplaceInvoice(string $invoice): bool
    {
        $invoice = trim($invoice);
        if ($invoice === '') {
            return false;
        }

        $upper = strtoupper($invoice);
        if (str_starts_with($upper, 'TT-') || str_starts_with($upper, 'TP-')) {
            return true;
        }

        foreach ($this->shopeeInvoicePrefix->allKnownPrefixes() as $prefix) {
            $prefix = strtoupper((string) $prefix);
            if ($prefix !== '' && str_starts_with($upper, $prefix.'-')) {
                return true;
            }
        }

        return false;
    }
}