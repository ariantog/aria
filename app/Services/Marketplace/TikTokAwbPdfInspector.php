<?php

namespace App\Services\Marketplace;

use Smalot\PdfParser\Parser;

/**
 * Checks whether a TikTok shipping-label PDF already lists the order's items (Seller Center integrated AWB).
 *
 * The answer only decides whether Aria appends a DAFTAR BARANG page. It never replaces the label.
 */
class TikTokAwbPdfInspector
{
    /**
     * True when the label shows the Seller Center item table and at least one of the order's lines.
     *
     * Real labels compress their page content, so the raw bytes rarely hold readable words. The raw bytes
     * are tried first (cheap), then the text read out of the PDF pages.
     *
     * @param  list<array{product_name?: string, seller_sku?: string, sku?: string, name?: string}>  $tableLines
     */
    public function labelListsOrderItems(string $pdfBinary, array $tableLines): bool
    {
        if ($tableLines === [] || ! str_starts_with($pdfBinary, '%PDF')) {
            return false;
        }

        if ($this->looksLikeIntegratedSellerCenterLabel($pdfBinary)
            && $this->labelContainsPickLineContent($pdfBinary, $tableLines)) {
            return true;
        }

        $text = $this->readPageText($pdfBinary);
        if ($text === '') {
            return false;
        }

        // Table cells wrap and split words, so compare both with single spaces and with no spaces at all.
        $compact = str_replace(' ', '', $text);

        return ($this->textHasItemTable($text) || $this->textHasItemTable($compact))
            && ($this->textHasPickLine($text, $tableLines, false) || $this->textHasPickLine($compact, $tableLines, true));
    }

    /**
     * True when the PDF bytes likely already include the Seller Center item table (Product Name, Seller SKU, Qty Total).
     */
    public function looksLikeIntegratedSellerCenterLabel(string $pdfBinary): bool
    {
        if (! str_starts_with($pdfBinary, '%PDF')) {
            return false;
        }

        return $this->textHasItemTable(strtolower($pdfBinary));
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

        return $this->textHasPickLine(strtolower($pdfBinary), $tableLines, false);
    }

    private function textHasItemTable(string $haystack): bool
    {
        $hasSellerSkuColumn = str_contains($haystack, 'seller sku')
            || str_contains($haystack, 'seller_sku')
            || str_contains($haystack, 'sellersku');
        $hasQtyTotal = str_contains($haystack, 'qty total')
            || str_contains($haystack, 'qtytotal');
        $hasProductColumn = str_contains($haystack, 'product name')
            || str_contains($haystack, 'productname');

        $hasIntegratedShell = str_contains($haystack, 'kode pengambilan')
            || str_contains($haystack, 'nomor order:')
            || str_contains($haystack, 'in transit by');

        if ($hasIntegratedShell && $hasSellerSkuColumn && ($hasQtyTotal || $hasProductColumn)) {
            return true;
        }

        return $hasSellerSkuColumn && $hasQtyTotal && $hasProductColumn;
    }

    /**
     * @param  list<array{product_name?: string, seller_sku?: string, sku?: string, name?: string}>  $tableLines
     */
    private function textHasPickLine(string $haystack, array $tableLines, bool $withoutSpaces): bool
    {
        foreach ($tableLines as $line) {
            foreach (['product_name', 'seller_sku', 'sku', 'name'] as $key) {
                $needle = trim((string) ($line[$key] ?? ''));
                if ($needle === '' || mb_strlen($needle) < 3) {
                    continue;
                }
                $needle = strtolower($needle);
                if ($withoutSpaces) {
                    $needle = (string) preg_replace('/\s+/u', '', $needle);
                }
                if ($needle !== '' && str_contains($haystack, $needle)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Lower-cased page text with every run of whitespace collapsed to one space; '' when it cannot be read.
     */
    private function readPageText(string $pdfBinary): string
    {
        if (! class_exists(Parser::class)) {
            return '';
        }

        try {
            $text = (new Parser)->parseContent($pdfBinary)->getText();
        } catch (\Throwable) {
            return '';
        }

        $text = (string) $text;
        $collapsed = preg_replace('/\s+/u', ' ', $text) ?? preg_replace('/\s+/', ' ', $text) ?? '';

        return strtolower(trim($collapsed));
    }
}
