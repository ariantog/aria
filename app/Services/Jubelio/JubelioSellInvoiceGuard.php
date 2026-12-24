<?php

namespace App\Services\Jubelio;

use App\Models\Jubelioorder;
use App\Models\Transaction;

class JubelioSellInvoiceGuard
{
    public function sellInvoiceInTransactions(string $invoice): bool
    {
        $invoice = trim($invoice);
        if ($invoice === '') {
            return false;
        }

        return Transaction::query()
            ->where('type', Transaction::TYPE_SELL)
            ->where('invoice', $invoice)
            ->exists();
    }

    public function returnInvoiceInTransactions(string $invoice): bool
    {
        $invoice = trim($invoice);
        if ($invoice === '') {
            return false;
        }

        return Transaction::query()
            ->where('type', Transaction::TYPE_RETURN)
            ->where('invoice', $invoice)
            ->exists();
    }

    public function sellInvoiceInQueue(string $invoice, ?int $exceptOrderId = null): bool
    {
        if ($invoice === '') {
            return false;
        }

        return Jubelioorder::query()
            ->where('type', 'SELL')
            ->where('invoice', $invoice)
            ->when($exceptOrderId !== null, fn ($query) => $query->where('id', '!=', $exceptOrderId))
            ->exists();
    }

    public function sellInvoiceTaken(string $invoice, ?int $exceptOrderId = null): bool
    {
        return $this->sellInvoiceInTransactions($invoice)
            || $this->sellInvoiceInQueue($invoice, $exceptOrderId);
    }

    /**
     * True when a SELL transaction exists for this invoice or any JubelioResiScan alternate (e.g. bare TT without store suffix).
     */
    public function sellInvoiceTakenWithAlternates(string $invoice, ?int $exceptJubelioOrderId = null): bool
    {
        if ($this->matchingSellInvoiceInTransactions($invoice) !== null) {
            return true;
        }

        return $this->sellInvoiceInQueue($invoice, $exceptJubelioOrderId);
    }

    /**
     * Invoice string on an existing SELL transaction, including alternate shapes (queue suffix vs native bare prefix).
     */
    public function matchingSellInvoiceInTransactions(string $invoice): ?string
    {
        $invoice = trim($invoice);
        if ($invoice === '') {
            return null;
        }

        $exact = Transaction::query()
            ->where('type', Transaction::TYPE_SELL)
            ->where('invoice', $invoice)
            ->orderByDesc('id')
            ->value('invoice');

        if (filled($exact)) {
            return (string) $exact;
        }

        $resiScan = app(JubelioResiScanService::class);
        $marketplaceKey = $this->inferMarketplaceKeyFromInvoice($invoice);
        $jubelioStoreId = $this->inferJubelioStoreIdFromInvoice($invoice);
        $candidates = $resiScan->invoiceMatchCandidates($marketplaceKey, $invoice, $jubelioStoreId);

        $alternates = array_values(array_filter(
            $candidates,
            static fn (string $candidate) => $candidate !== $invoice,
        ));

        if ($alternates === []) {
            return null;
        }

        $matched = Transaction::query()
            ->where('type', Transaction::TYPE_SELL)
            ->whereIn('invoice', $alternates)
            ->orderByDesc('id')
            ->value('invoice');

        return filled($matched) ? (string) $matched : null;
    }

    /**
     * @param  list<string>  $invoices
     * @return list<string>
     */
    public function filterInvoicesAlreadyTaken(array $invoices): array
    {
        if ($invoices === []) {
            return [];
        }

        $inTransactions = Transaction::query()
            ->where('type', Transaction::TYPE_SELL)
            ->whereIn('invoice', $invoices)
            ->pluck('invoice')
            ->all();

        $inJubelio = Jubelioorder::query()
            ->where('type', 'SELL')
            ->whereIn('invoice', $invoices)
            ->pluck('invoice')
            ->all();

        return array_values(array_unique(array_merge($inTransactions, $inJubelio)));
    }

    private function inferMarketplaceKeyFromInvoice(string $invoice): string
    {
        if (preg_match('/^([A-Z]{2,3})-/i', $invoice, $matches) !== 1) {
            return 'shopee';
        }

        $prefix = strtoupper($matches[1]);
        foreach (app(JubelioResiScanService::class)->marketplacesConfig() as $key => $row) {
            if (strtoupper((string) ($row['invoice_prefix'] ?? '')) === $prefix) {
                return (string) $key;
            }
        }

        return match ($prefix) {
            'TT' => 'tiktok',
            'TP' => 'tokopedia',
            'SP' => 'shopee',
            'LZ' => 'lazada',
            default => 'shopee',
        };
    }

    private function inferJubelioStoreIdFromInvoice(string $invoice): ?int
    {
        if (preg_match('/^(TT|TP|LZ)-(.+)-(\d+)$/i', $invoice, $matches) !== 1) {
            return null;
        }

        $storeId = (int) $matches[3];

        return $storeId > 0 ? $storeId : null;
    }
}
