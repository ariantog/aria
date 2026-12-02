<?php

use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWebhookEvent;
use App\Services\Marketplace\MarketplaceAwbPickListLineResolver;
use App\Services\Marketplace\MarketplaceAwbPickListPdfAppender;
use App\Services\Shopee\Support\ShopeeAwbPortraitPdf;
use setasign\Fpdi\PdfParser\StreamReader;

function awbPickListPdfPageCount(string $binary): int
{
    $reader = new ShopeeAwbPortraitPdf;

    return $reader->setSourceFile(StreamReader::createByString($binary));
}

it('resolves tiktok pick lines with aria sku and tt invoice ref', function () {
    $orderId = '5790111222333';

    Item::factory()->create([
        'code' => 'AJD-TEST-SKU-A',
        'name' => 'Test Jersey',
        'tiktok_shop_product_id' => 'prod-100',
        'tiktok_shop_sku_id' => 'sku-200',
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => 'tiktok',
        'order_ref' => $orderId,
        'shop_ref' => 'cipher-x',
        'order_status' => 'AWAITING_SHIPMENT',
        'commerce_platform' => 'TIKTOK',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => 'tiktok',
        'idempotency_key' => 'tiktok:test:'.$orderId,
        'order_ref' => $orderId,
        'shop_ref' => 'cipher-x',
        'event_type' => 'ORDER_STATUS_CHANGE',
        'payload' => [
            'data' => [
                'line_items' => [
                    [
                        'seller_sku' => 'market-sku-1',
                        'quantity' => 2,
                        'product_id' => 'prod-100',
                        'sku_id' => 'sku-200',
                    ],
                ],
            ],
        ],
        'received_at' => now(),
    ]);

    $resolver = app(MarketplaceAwbPickListLineResolver::class);

    expect($resolver->displayInvoiceRef($orderId))->toBe('TT-'.$orderId);

    $lines = $resolver->pickLinesForTikTokOrder($orderId);
    expect($lines)->toHaveCount(1)
        ->and($lines[0]['sku'])->toBe('AJD-TEST-SKU-A')
        ->and($lines[0]['qty'])->toBe(2.0)
        ->and($lines[0]['name'])->toBe('Test Jersey');
});

it('appends pick list page to shipping label pdf', function () {
    $label = new ShopeeAwbPortraitPdf('P', 'mm');
    $label->AddPage('P', [105, 148]);
    $label->SetFont('Helvetica', '', 12);
    $label->Cell(40, 8, 'LABEL');
    $labelBinary = $label->Output('S');

    $appender = app(MarketplaceAwbPickListPdfAppender::class);
    $merged = $appender->appendPickListPage($labelBinary, 'TT-12345', [
        ['sku' => 'AJD-X', 'name' => 'Widget', 'qty' => 3],
    ]);

    expect(awbPickListPdfPageCount($merged))->toBe(2)
        ->and($merged)->toStartWith('%PDF');
});