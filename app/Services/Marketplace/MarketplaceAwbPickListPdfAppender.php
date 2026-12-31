<?php

namespace App\Services\Marketplace;

use App\Services\Shopee\Support\ShopeeAwbPortraitPdf;
use setasign\Fpdi\PdfParser\StreamReader;

/**
 * Append A6 portrait pick-list page(s) after marketplace shipping label PDFs.
 *
 * The label pages are copied as they are. If they cannot be copied the appender throws instead of
 * returning a PDF without the label.
 */
class MarketplaceAwbPickListPdfAppender
{
    /**
     * @param  list<array{sku: string, name: string, qty: float}>  $lines
     */
    public function appendPickListPage(string $labelPdfBinary, string $orderRefLabel, array $lines): string
    {
        if (! str_starts_with($labelPdfBinary, '%PDF')) {
            return $labelPdfBinary;
        }

        $out = new ShopeeAwbPortraitPdf('P', 'mm');
        $out->SetAutoPageBreak(true, 8);
        $out->SetMargins(6, 6, 6);

        try {
            $pageCount = $out->setSourceFile(StreamReader::createByString($labelPdfBinary));
            for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++) {
                $tpl = $out->importPage($pageNo);
                $size = $out->getTemplateSize($tpl);
                $orientation = $size['orientation'] ?? 'P';
                $width = (float) $size['width'];
                $height = (float) $size['height'];
                $out->AddPage($orientation, [$width, $height]);
                $out->useImportedPage($tpl, 0, 0, $width, $height);
            }
        } catch (\Throwable $e) {
            // The label cannot be re-read (e.g. a PDF feature FPDI does not parse). Appending would put a blank
            // page where the label was, so refuse: the caller keeps the marketplace label on its own.
            throw new \RuntimeException('Label PDF tidak bisa dibaca untuk menambah halaman daftar barang.', 0, $e);
        }

        $this->writePickListPages($out, $orderRefLabel, $lines);

        return $out->Output('S');
    }

    /**
     * @param  list<array{sku: string, name: string, qty: float}>  $lines
     */
    private function writePickListPages(ShopeeAwbPortraitPdf $out, string $orderRefLabel, array $lines): void
    {
        $out->AddPage('P', [105, 148]);
        $out->SetFont('Helvetica', 'B', 12);
        $out->Cell(0, 7, 'DAFTAR BARANG', 0, 1);
        $out->SetFont('Helvetica', '', 10);
        $out->Cell(0, 5, 'No. pesanan: '.$orderRefLabel, 0, 1);
        $out->Ln(2);

        $out->SetFont('Helvetica', 'B', 9);
        $out->Cell(52, 6, 'SKU', 1);
        $out->Cell(36, 6, 'Qty', 1, 1, 'C');

        $out->SetFont('Helvetica', '', 9);
        if ($lines === []) {
            $out->Cell(88, 7, '(tidak ada baris — cek order di Omnichannel)', 1, 1);

            return;
        }

        foreach ($lines as $line) {
            $sku = $this->truncate((string) ($line['sku'] ?? ''), 28);
            $qty = (float) ($line['qty'] ?? 0);
            $qtyLabel = abs($qty - round($qty)) < 0.001
                ? (string) (int) round($qty)
                : rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.');

            $rowHeight = 6.0;
            $name = trim((string) ($line['name'] ?? ''));
            if ($name !== '') {
                $rowHeight = 11.0;
            }

            $yBefore = $out->GetY();
            if ($yBefore + $rowHeight > 140) {
                $out->AddPage('P', [105, 148]);
                $out->SetFont('Helvetica', 'B', 9);
                $out->Cell(52, 6, 'SKU', 1);
                $out->Cell(36, 6, 'Qty', 1, 1, 'C');
                $out->SetFont('Helvetica', '', 9);
            }

            $x = $out->GetX();
            $y = $out->GetY();
            $out->MultiCell(52, $name !== '' ? 5 : 6, $sku.($name !== '' ? "\n".$this->truncate($name, 40) : ''), 1);
            $yAfter = $out->GetY();
            $actualHeight = max($rowHeight, $yAfter - $y);
            $out->SetXY($x + 52, $y);
            $out->Cell(36, $actualHeight, $qtyLabel, 1, 1, 'C');
            $out->SetXY($x, $y + $actualHeight);
        }
    }

    private function truncate(string $value, int $maxLen): string
    {
        $value = trim($value);
        if ($value === '' || mb_strlen($value) <= $maxLen) {
            return $value;
        }

        return mb_substr($value, 0, max(1, $maxLen - 1)).'…';
    }
}
