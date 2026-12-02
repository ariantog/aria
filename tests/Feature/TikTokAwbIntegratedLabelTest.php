<?php

use App\Services\Marketplace\TikTokAwbPdfInspector;
use App\Services\Marketplace\TikTokIntegratedAwbPdfBuilder;
use App\Services\Shopee\Support\ShopeeAwbPortraitPdf;
use setasign\Fpdi\PdfParser\StreamReader;

function tiktokIntegratedPdfPageCount(string $binary): int
{
    $reader = new ShopeeAwbPortraitPdf;

    return $reader->setSourceFile(StreamReader::createByString($binary));
}

it('detects seller center integrated label markers in pdf bytes', function () {
    $integrated = "%PDF-1.4\nSeller SKU\nProduct Name\nQty Total\n%%EOF";
    $minimal = '%PDF-1.4 carrier-slip-only';

    $inspector = app(TikTokAwbPdfInspector::class);

    expect($inspector->looksLikeIntegratedSellerCenterLabel($integrated))->toBeTrue()
        ->and($inspector->looksLikeIntegratedSellerCenterLabel($minimal))->toBeFalse();
});

it('builds integrated awb pdf with item table columns', function () {
    $pdf = app(TikTokIntegratedAwbPdfBuilder::class)->build(
        [
            'order_id' => '587506558891362053',
            'invoice_ref' => 'TT-587506558891362053',
            'pickup_code' => 'GE2599',
            'courier_badge' => 'GKS',
            'recipient_name' => 'M CHUSNUR ROGHIBI',
            'recipient_phone' => '(+62)81******10',
            'recipient_address' => 'Bekasi',
            'sender_name' => 'CoreNation Active',
            'sender_phone' => '',
            'in_transit_label' => '02/12/2026 10:00',
            'is_tokopedia' => true,
        ],
        [
            [
                'product_name' => 'CoreNation Palm Guard Gym Glove',
                'variant_sku' => 'BLACK, XL',
                'seller_sku' => 'GLOVE-20-BLACK-XL',
                'qty' => 1,
            ],
        ],
    );

    expect($pdf)->toStartWith('%PDF')
        ->and(tiktokIntegratedPdfPageCount($pdf))->toBe(1)
        ->and(str_contains($pdf, 'Seller SKU'))->toBeTrue()
        ->and(str_contains($pdf, 'GLOVE-20-BLACK-XL'))->toBeTrue()
        ->and(str_contains($pdf, 'Qty Total'))->toBeTrue();
});