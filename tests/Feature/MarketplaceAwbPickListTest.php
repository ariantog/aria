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

it('prefers order detail api over webhook history for awb pick lines', function () {
    $orderId = '5790888111222';

    MarketplaceChannelOrder::query()->create([
        'channel' => 'tiktok',
        'order_ref' => $orderId,
        'shop_ref' => 'cipher-y',
        'order_status' => 'AWAITING_SHIPMENT',
        'commerce_platform' => 'TOKOPEDIA',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => 'tiktok',
        'idempotency_key' => 'tiktok:status:'.$orderId,
        'order_ref' => $orderId,
        'shop_ref' => 'cipher-y',
        'event_type' => 'ORDER_STATUS_CHANGE',
        'payload' => [
            'data' => [
                'order_id' => $orderId,
                'order_status' => 'AWAITING_SHIPMENT',
            ],
        ],
        'received_at' => now(),
    ]);

    $resolver = app(MarketplaceAwbPickListLineResolver::class);

    $lines = $resolver->pickLinesForTikTokOrder($orderId, [
        'code' => 0,
        'data' => [
            'orders' => [[
                'id' => $orderId,
                'line_items' => [[
                    'quantity' => 1,
                    'seller_sku' => 'DETAIL-SKU-ONLY',
                    'product_name' => 'From API Detail',
                ]],
            ]],
        ],
    ]);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['seller_sku'])->toBe('DETAIL-SKU-ONLY')
        ->and($lines[0]['product_name'])->toBe('From API Detail');
});

it('resolves tiktok pick lines when seller sku empty but product and variant present', function () {
    $orderId = '587559814349752251';

    $resolver = app(MarketplaceAwbPickListLineResolver::class);

    $lines = $resolver->pickLinesForTikTokOrder($orderId, [
        'code' => 0,
        'data' => [
            'orders' => [[
                'id' => $orderId,
                'commerce_platform' => 'TOKOPEDIA',
                'line_items' => [[
                    'quantity' => 1,
                    'seller_sku' => '',
                    'product_name' => 'CoreNation Lifting Belt',
                    'sku_name' => 'PINK, M',
                    'product_id' => '7490000111',
                    'sku_id' => '7491000222',
                ]],
            ]],
        ],
    ]);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['product_name'])->toBe('CoreNation Lifting Belt')
        ->and($lines[0]['variant_sku'])->toBe('PINK, M')
        ->and($lines[0]['seller_sku'])->toBe('PINK, M')
        ->and($lines[0]['qty'])->toBe(1.0);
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

it('refuses to append when the label cannot be copied, so the label is never dropped', function () {
    $appender = app(MarketplaceAwbPickListPdfAppender::class);

    expect(fn () => $appender->appendPickListPage('%PDF-1.4 not parseable by fpdi', 'TT-12345', [
        ['sku' => 'AJD-X', 'name' => 'Widget', 'qty' => 3],
    ]))->toThrow(\RuntimeException::class);
});
