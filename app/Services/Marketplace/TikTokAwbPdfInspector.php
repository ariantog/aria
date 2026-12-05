<?php

namespace App\Services\Marketplace;

/**
 * Heuristic checks on TikTok shipping-label PDF bytes (Seller Center integrated AWB).
 */
class TikTokAwbPdfInspector
{
    /**
     * True when the PDF likely already includes the Seller Center item table (Product Name, Seller SKU, Qty Total).
     */
    public function looksLikeIntegratedSellerCenterLabel(string $pdfBinary): bool
    {
        if (! str_starts_with($pdfBinary, '%PDF')) {
            return false;
        }

        $haystack = strtolower($pdfBinary);

        $hasSellerSkuColumn = str_contains($haystack, 'seller sku')
            || str_contains($haystack, 'seller_sku');
        $hasQtyTotal = str_contains($haystack, 'qty total')
            || str_contains($haystack, 'qtytotal');
        $hasProductColumn = str_contains($haystack, 'product name');

        $hasIntegratedShell = str_contains($haystack, 'kode pengambilan')
            || str_contains($haystack, 'nomor order:')
            || str_contains($haystack, 'in transit by');

        if ($hasIntegratedShell && $hasSellerSkuColumn && ($hasQtyTotal || $hasProductColumn)) {
            return true;
        }

        return $hasSellerSkuColumn && $hasQtyTotal && $hasProductColumn;
    }

    /**
     * True when at least one expected pick-line identifier appears in PDF bytes (product title or seller SKU).
     *
     * @param  list<array{product_name?: string, seller_sku?: string, sku?: string, name?: string}>  $tableLines
     */
    public function labelContainsPickLineContent(string $pdfBinary, array $tableLines): bool
    {
        if ($tableLines === []) {
            return false;
        }

        if (! str_starts_with($pdfBinary, '%PDF')) {
            return false;
        }

        $haystack = strtolower($pdfBinary);

        foreach ($tableLines as $line) {
            foreach (['product_name', 'seller_sku', 'sku', 'name'] as $key) {
                $needle = trim((string) ($line[$key] ?? ''));
                if ($needle === '' || mb_strlen($needle) < 3) {
                    continue;
                }
                if (str_contains($haystack, strtolower($needle))) {
                    return true;
                }
            }
        }

        return false;
    }
}