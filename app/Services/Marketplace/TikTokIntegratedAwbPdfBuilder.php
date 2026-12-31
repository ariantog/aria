<?php

namespace App\Services\Marketplace;

use App\Services\Shopee\Support\ShopeeAwbPortraitPdf;

/**
 * Single-page TikTok / Tokopedia handover sheet (Seller Center layout) for warehouse thermal printers.
 *
 * It has no barcode and is NOT a courier label. It is only for instant / same-day couriers, which never
 * publish a printable label. It must never stand in for a label TikTok issues or will issue.
 */
class TikTokIntegratedAwbPdfBuilder
{
    private const PAGE_WIDTH_MM = 105.0;

    /**
     * True for a page this builder drew. The page is written uncompressed, so its own wording is readable
     * in the bytes; TikTok's labels compress their content.
     */
    public static function isAriaDrawnPage(string $pdfBinary): bool
    {
        return str_starts_with($pdfBinary, '%PDF')
            && str_contains($pdfBinary, 'Kode Pengambilan')
            && str_contains($pdfBinary, 'In transit by: ');
    }

    /**
     * @param  array<string, mixed>  $context  From TikTokAwbLabelContextResolver
     * @param  list<array{product_name: string, variant_sku: string, seller_sku: string, qty: float}>  $lines
     */
    public function build(array $context, array $lines): string
    {
        $lineCount = max(1, count($lines));
        $pageHeight = min(320.0, 175.0 + ($lineCount * 12.0));

        $pdf = new ShopeeAwbPortraitPdf('P', 'mm');
        if (method_exists($pdf, 'SetCompression')) {
            $pdf->SetCompression(false);
        }
        $pdf->SetAutoPageBreak(true, 6);
        $pdf->SetMargins(4, 4, 4);
        $pdf->AddPage('P', [self::PAGE_WIDTH_MM, $pageHeight]);

        $pdf->SetFont('Helvetica', 'B', 11);
        $pdf->Cell(70, 6, 'TikTok Shop', 0, 0);
        $courier = trim((string) ($context['courier_badge'] ?? ''));
        if ($courier !== '') {
            $pdf->SetFont('Helvetica', 'B', 14);
            $pdf->Cell(0, 6, $courier, 0, 1, 'R');
        } else {
            $pdf->Ln(6);
        }

        $pickup = trim((string) ($context['pickup_code'] ?? ''));
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->Cell(0, 4, 'Kode Pengambilan', 0, 1);
        $pdf->SetFont('Helvetica', 'B', 26);
        $pdf->Cell(0, 12, $pickup !== '' ? $pickup : '—', 0, 1);
        $pdf->Ln(1);

        $this->hline($pdf);

        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->Cell(0, 4, 'Penerima', 0, 1);
        $pdf->SetFont('Helvetica', 'B', 9);
        $pdf->Cell(0, 5, (string) ($context['recipient_name'] ?? ''), 0, 1);
        $pdf->SetFont('Helvetica', '', 8);
        $phone = trim((string) ($context['recipient_phone'] ?? ''));
        if ($phone !== '') {
            $pdf->Cell(0, 4, 'Nomor Telepon: '.$phone, 0, 1);
        }
        $pdf->MultiCell(0, 4, 'Alamat: '.trim((string) ($context['recipient_address'] ?? '')), 0, 'L');
        $pdf->Ln(1);

        $this->hline($pdf);

        $pdf->SetFont('Helvetica', '', 8);
        $pdf->Cell(55, 4, 'Pengirim: '.trim((string) ($context['sender_name'] ?? '')), 0, 0);
        $senderPhone = trim((string) ($context['sender_phone'] ?? ''));
        if ($senderPhone !== '') {
            $pdf->Cell(0, 4, $senderPhone, 0, 1, 'R');
        } else {
            $pdf->Ln(4);
        }

        $this->hline($pdf);

        $orderId = trim((string) ($context['order_id'] ?? ''));
        $pdf->SetFont('Helvetica', 'B', 9);
        $pdf->Cell(0, 5, 'Nomor Order: '.$orderId, 0, 1, 'C');
        $pdf->SetFont('Courier', 'B', 11);
        $pdf->Cell(0, 8, $orderId, 0, 1, 'C');
        $pdf->SetFont('Helvetica', '', 7);
        $transit = trim((string) ($context['in_transit_label'] ?? ''));
        $pdf->Cell(0, 4, 'In transit by: '.$transit, 0, 1, 'C');
        $pdf->Ln(2);

        $this->drawItemTable($pdf, $lines);

        $this->hline($pdf);
        $pdf->SetFont('Helvetica', '', 8);
        if (! empty($context['is_tokopedia'])) {
            $pdf->Cell(40, 5, 'tokopedia', 0, 0);
            $pdf->Cell(4, 5, '|', 0, 0, 'C');
        }
        $pdf->Cell(40, 5, 'TikTok Shop', 0, 0);
        $pdf->Cell(0, 5, 'Order ID: '.$orderId, 0, 1, 'R');

        return $pdf->Output('S');
    }

    /**
     * @param  list<array{product_name: string, variant_sku: string, seller_sku: string, qty: float}>  $lines
     */
    private function drawItemTable(ShopeeAwbPortraitPdf $pdf, array $lines): void
    {
        $wProduct = 38.0;
        $wVariant = 22.0;
        $wSeller = 30.0;
        $wQty = 11.0;

        $pdf->SetFont('Helvetica', 'B', 7);
        $pdf->Cell($wProduct, 5, 'Product Name', 1, 0);
        $pdf->Cell($wVariant, 5, 'SKU', 1, 0);
        $pdf->Cell($wSeller, 5, 'Seller SKU', 1, 0);
        $pdf->Cell($wQty, 5, 'Qty', 1, 1, 'C');

        $pdf->SetFont('Helvetica', '', 6.5);
        $qtyTotal = 0.0;
        if ($lines === []) {
            $pdf->Cell($wProduct + $wVariant + $wSeller + $wQty, 6, '(baris order tidak ditemukan)', 1, 1);

            return;
        }

        foreach ($lines as $line) {
            $qty = (float) ($line['qty'] ?? 0);
            $qtyTotal += $qty;
            $qtyLabel = abs($qty - round($qty)) < 0.001 ? (string) (int) round($qty) : rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.');

            $y = $pdf->GetY();
            $x = $pdf->GetX();
            $pdf->MultiCell($wProduct, 4, $this->truncate((string) ($line['product_name'] ?? ''), 120), 1);
            $h = $pdf->GetY() - $y;
            $pdf->SetXY($x + $wProduct, $y);
            $pdf->Cell($wVariant, $h, $this->truncate((string) ($line['variant_sku'] ?? ''), 24), 1, 0);
            $pdf->Cell($wSeller, $h, $this->truncate((string) ($line['seller_sku'] ?? ''), 28), 1, 0);
            $pdf->Cell($wQty, $h, $qtyLabel, 1, 1, 'C');
        }

        $pdf->SetFont('Helvetica', 'B', 7);
        $totalLabel = abs($qtyTotal - round($qtyTotal)) < 0.001
            ? (string) (int) round($qtyTotal)
            : rtrim(rtrim(number_format($qtyTotal, 2, '.', ''), '0'), '.');
        $pdf->Cell($wProduct + $wVariant + $wSeller, 5, '', 0, 0);
        $pdf->Cell($wQty, 5, 'Qty Total: '.$totalLabel, 0, 1, 'R');
        $pdf->Ln(1);
    }

    private function hline(ShopeeAwbPortraitPdf $pdf): void
    {
        $pdf->SetDrawColor(180, 180, 180);
        $y = $pdf->GetY();
        $pdf->Line(4, $y, self::PAGE_WIDTH_MM - 4, $y);
        $pdf->Ln(2);
        $pdf->SetDrawColor(0, 0, 0);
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
