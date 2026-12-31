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
    $integrated = "%PDF-1.4\nKode Pengambilan\nSeller SKU\nProduct Name\nQty Total\n%%EOF";
    $minimal = '%PDF-1.4 carrier-slip-only Jumlah / Barang : PINK, M';

    $inspector = app(TikTokAwbPdfInspector::class);

    expect($inspector->looksLikeIntegratedSellerCenterLabel($integrated))->toBeTrue()
        ->and($inspector->looksLikeIntegratedSellerCenterLabel($minimal))->toBeFalse();
});

it('does not treat carrier pdf with isolated seller sku substring as integrated', function () {
    $carrierLike = "%PDF-1.4\nJ&T\nSeller SKU\nJumlah / Barang : PINK, M\n%%EOF";

    $inspector = app(TikTokAwbPdfInspector::class);

    expect($inspector->looksLikeIntegratedSellerCenterLabel($carrierLike))->toBeFalse();
});

it('detects when pick line product or sku is missing from label bytes', function () {
    $inspector = app(TikTokAwbPdfInspector::class);

    $label = '%PDF-1.4 Jumlah / Barang : PINK, M';
    $lines = [['product_name' => 'CoreNation Lifting Belt', 'seller_sku' => 'LIFTINGBELT-09-PINK-M', 'qty' => 1]];

    expect($inspector->labelContainsPickLineContent($label, $lines))->toBeFalse()
        ->and($inspector->labelContainsPickLineContent(
            '%PDF-1.4 LIFTINGBELT-09-PINK-M',
            $lines,
        ))->toBeTrue();
});

it('does not treat empty pick lines as present in label bytes', function () {
    $inspector = app(TikTokAwbPdfInspector::class);

    $integratedShell = "%PDF-1.4\nKode Pengambilan\nSeller SKU\nProduct Name\nQty Total\n%%EOF";

    expect($inspector->labelContainsPickLineContent($integratedShell, []))->toBeFalse();
});

it('reads the item table out of a compressed label', function () {
    $inspector = app(TikTokAwbPdfInspector::class);
    $lines = [['product_name' => 'CoreNation Elbow Support', 'seller_sku' => 'ELBOW-02-GREEN', 'qty' => 2]];
    $withTable = tiktokOfficialLabelPdf(withItemTable: true);
    $withoutTable = tiktokOfficialLabelPdf(withItemTable: false);

    // Compressed, as real labels are: the words are not in the raw bytes.
    expect(str_contains($withTable, 'Seller SKU'))->toBeFalse()
        ->and($inspector->looksLikeIntegratedSellerCenterLabel($withTable))->toBeFalse()
        ->and($inspector->labelListsOrderItems($withTable, $lines))->toBeTrue()
        ->and($inspector->labelListsOrderItems($withoutTable, $lines))->toBeFalse()
        ->and($inspector->labelListsOrderItems($withTable, [['seller_sku' => 'SOME-OTHER-SKU']]))->toBeFalse()
        ->and($inspector->labelListsOrderItems($withTable, []))->toBeFalse()
        ->and($inspector->labelListsOrderItems('%PDF-1.4 not a real pdf', $lines))->toBeFalse();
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
