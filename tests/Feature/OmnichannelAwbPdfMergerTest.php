<?php

use App\Services\Marketplace\OmnichannelAwbPdfMerger;
use App\Services\Shopee\Support\ShopeeAwbPortraitPdf;

function mergerTestPagePdf(string $label): string
{
    $pdf = new ShopeeAwbPortraitPdf('P', 'mm');
    $pdf->AddPage('P', [105, 148]);
    $pdf->SetFont('Helvetica', '', 10);
    $pdf->Cell(80, 8, $label);

    return $pdf->Output('S');
}

it('merges multiple stored awb pdfs into one multipage pdf', function () {
    $merger = app(OmnichannelAwbPdfMerger::class);
    $merged = $merger->merge([
        mergerTestPagePdf('PAGE-A'),
        mergerTestPagePdf('PAGE-B'),
    ]);

    expect($merged)->toStartWith('%PDF')
        ->and(str_contains($merged, '/Count 2'))->toBeTrue();
});