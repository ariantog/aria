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

        return ($hasSellerSkuColumn && $hasQtyTotal)
            || ($hasProductColumn && $hasSellerSkuColumn);
    }
}