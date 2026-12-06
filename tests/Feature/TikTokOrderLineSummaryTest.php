<?php

use App\Models\Item;
use App\Services\Marketplace\TikTokOrderLineSummary;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Support\Facades\Schema;

it('keeps tiktok detail lines without seller_sku when product_id and sku_id present', function (): void {
    $summary = app(TikTokOrderLineSummary::class);

    $lines = $summary->fromOrderDetailResponse([
        'code' => 0,
        'data' => [
            'orders' => [[
                'id' => '5790999',
                'commerce_platform' => 'TOKOPEDIA',
                'line_items' => [[
                    'quantity' => 2,
                    'product_id' => 'PROD-NO-SKU',
                    'sku_id' => 'SKU-NO-SELLER',
                    'seller_sku' => '',
                ]],
            ]],
        ],
    ]);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['qty'])->toBe(2.0)
        ->and($lines[0]['tiktok_shop_product_id'])->toBe('PROD-NO-SKU')
        ->and($lines[0]['tiktok_shop_sku_id'])->toBe('SKU-NO-SELLER');
});

it('resolves aria item code into sku for seller_sku-less tiktok lines', function (): void {
    if (! Schema::hasColumn('items', 'tiktok_shop_product_id')) {
        test()->markTestSkipped('tiktok link columns missing');
    }

    Item::factory()->create([
        'code' => 'TT-LINKED-SKU',
        'tiktok_shop_product_id' => 'PROD-LINK',
        'tiktok_shop_sku_id' => 'SKU-LINK',
    ]);

    $summary = app(TikTokOrderLineSummary::class);
    $lines = $summary->fromOrderDetailResponse([
        'data' => [
            'orders' => [[
                'line_items' => [[
                    'sku_count' => 1,
                    'product_id' => 'PROD-LINK',
                    'sku_id' => 'SKU-LINK',
                ]],
            ]],
        ],
    ]);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['sku'])->toBe('TT-LINKED-SKU');
});

it('reads line rows from nested packages on order detail', function (): void {
    $summary = app(TikTokOrderLineSummary::class);

    $lines = $summary->fromOrderDetailResponse([
        'data' => [
            'order_list' => [[
                'id' => 'PKG-ORDER',
                'packages' => [[
                    'line_items' => [[
                        'seller_sku' => 'PKG-SKU-1',
                        'quantity' => 1,
                    ]],
                ]],
            ]],
        ],
    ]);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['sku'])->toBe('PKG-SKU-1');
});

it('webhook payload skips rows without quantity even when unit-line config is on', function (): void {
    config(['marketplace.post_sell.tiktok_unit_line_qty_default' => true]);
    $summary = app(TikTokOrderLineSummary::class);

    $lines = $summary->fromWebhookPayload([
        'data' => [
            'line_items' => [[
                'seller_sku' => 'WEBHOOK-NO-QTY',
                'product_id' => 'P-W',
                'sku_id' => 'S-W',
            ]],
        ],
    ]);

    expect($lines)->toBe([]);
});

it('marketplace config default enables tiktok unit-line qty for order detail parse', function (): void {
    expect(config('marketplace.post_sell.tiktok_unit_line_qty_default'))->toBeTrue();

    $summary = app(TikTokOrderLineSummary::class);
    expect($summary->tiktokUnitLineQtyDefaultEnabled())->toBeTrue();

    $lines = $summary->fromOrderDetailResponse([
        'code' => 0,
        'data' => [
            'orders' => [[
                'id' => 'DEFAULT-UNIT-QTY',
                'line_items' => [[
                    'seller_sku' => 'SKU-NO-QTY-FIELD',
                    'product_id' => 'PROD-DEFAULT',
                    'sku_id' => 'SKU-DEFAULT',
                ]],
            ]],
        ],
    ]);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['qty'])->toBe(1.0);
});

it('skips 202507 line_items without quantity when unit-line config is off', function (): void {
    config(['marketplace.post_sell.tiktok_unit_line_qty_default' => false]);
    $summary = app(TikTokOrderLineSummary::class);

    $lines = $summary->fromOrderDetailResponse([
        'code' => 0,
        'data' => [
            'orders' => [[
                'id' => '587255622899303710',
                'line_items' => [[
                    'seller_sku' => 'LIFTINGBELT-09-PINK-M',
                    'product_id' => 'PROD-LIFT',
                    'sku_id' => 'SKU-LIFT',
                ]],
            ]],
        ],
    ]);

    expect($lines)->toBe([]);
});

it('defaults qty to 1 when 202507 line_items row has no quantity field and unit-line config is on', function (): void {
    config(['marketplace.post_sell.tiktok_unit_line_qty_default' => true]);
    $summary = app(TikTokOrderLineSummary::class);

    $lines = $summary->fromOrderDetailResponse([
        'code' => 0,
        'data' => [
            'orders' => [[
                'id' => '587255622899303710',
                'line_items' => [[
                    'seller_sku' => 'LIFTINGBELT-09-PINK-M',
                    'product_id' => 'PROD-LIFT',
                    'sku_id' => 'SKU-LIFT',
                ]],
            ]],
        ],
    ]);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['sku'])->toBe('LIFTINGBELT-09-PINK-M')
        ->and($lines[0]['qty'])->toBe(1.0);
});

it('aggregates multiple unit rows with same sku_id into summed qty when unit-line on', function (): void {
    config(['marketplace.post_sell.tiktok_unit_line_qty_default' => true]);
    $summary = app(TikTokOrderLineSummary::class);

    $lines = $summary->fromOrderDetailResponse([
        'data' => [
            'orders' => [[
                'line_items' => [
                    [
                        'seller_sku' => 'LIFTINGBELT-09-PINK-M',
                        'product_id' => 'PROD-LIFT',
                        'sku_id' => 'SKU-LIFT',
                    ],
                    [
                        'seller_sku' => 'LIFTINGBELT-09-PINK-M',
                        'product_id' => 'PROD-LIFT',
                        'sku_id' => 'SKU-LIFT',
                    ],
                ],
            ]],
        ],
    ]);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['qty'])->toBe(2.0);
});

it('extractFirstOrder supports order_list shape', function (): void {
    $openApi = app(TikTokShopOpenApiService::class);

    $order = $openApi->extractFirstOrder([
        'data' => [
            'order_list' => [['id' => 'LIST-1', 'order_status' => 'SHIPPED']],
        ],
    ]);

    expect($order)->toBeArray()
        ->and($order['id'])->toBe('LIST-1');
});

it('derives line amount from sale_price times qty on order detail', function (): void {
    $summary = app(TikTokOrderLineSummary::class);

    $lines = $summary->fromOrderDetailResponse([
        'data' => [
            'orders' => [[
                'id' => '587504560018720591',
                'line_items' => [[
                    'seller_sku' => 'GLOVE-01-BLACK-L',
                    'quantity' => 1,
                    'sale_price' => 98843,
                    'original_price' => 129000,
                    'product_id' => 'PROD-GLOVE',
                    'sku_id' => 'SKU-GLOVE',
                ]],
            ]],
        ],
    ]);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['sku'])->toBe('GLOVE-01-BLACK-L')
        ->and($lines[0]['qty'])->toBe(1.0)
        ->and($lines[0]['amount'])->toBe(98843.0);
});

it('prefers sale_price over original_price for line amount', function (): void {
    $summary = app(TikTokOrderLineSummary::class);

    $lines = $summary->fromOrderDetailResponse([
        'data' => [
            'orders' => [[
                'line_items' => [[
                    'seller_sku' => 'SKU-A',
                    'quantity' => 2,
                    'sale_price' => 50000,
                    'original_price' => 129000,
                ]],
            ]],
        ],
    ]);

    expect($lines[0]['amount'])->toBe(100000.0);
});

it('does not use original_price alone when sale_price is absent', function (): void {
    $summary = app(TikTokOrderLineSummary::class);

    $lines = $summary->fromOrderDetailResponse([
        'data' => [
            'orders' => [[
                'line_items' => [[
                    'seller_sku' => 'SKU-NO-SALE',
                    'quantity' => 1,
                    'original_price' => 129000,
                ]],
            ]],
        ],
    ]);

    expect($lines)->toHaveCount(1)
        ->and($lines[0])->not->toHaveKey('amount');
});

it('aggregates summed amount when unit rows share sku', function (): void {
    config(['marketplace.post_sell.tiktok_unit_line_qty_default' => true]);
    $summary = app(TikTokOrderLineSummary::class);

    $lines = $summary->fromOrderDetailResponse([
        'data' => [
            'orders' => [[
                'line_items' => [
                    [
                        'seller_sku' => 'AGG-SKU',
                        'product_id' => 'P1',
                        'sku_id' => 'S1',
                        'sale_price' => 10000,
                    ],
                    [
                        'seller_sku' => 'AGG-SKU',
                        'product_id' => 'P1',
                        'sku_id' => 'S1',
                        'sale_price' => 10000,
                    ],
                ],
            ]],
        ],
    ]);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['qty'])->toBe(2.0)
        ->and($lines[0]['amount'])->toBe(20000.0);
});

it('reads tokopedia order detail lines from data-level line_items when order object omits them', function (): void {
    $summary = app(TikTokOrderLineSummary::class);

    $lines = $summary->fromOrderDetailResponse([
        'code' => 0,
        'data' => [
            'orders' => [[
                'id' => '587597445129077976',
                'commerce_platform' => 'TOKOPEDIA',
                'order_status' => 'AWAITING_SHIPMENT',
            ]],
            'line_items' => [[
                'seller_sku' => 'ANKLESTRAP-03-BLACK',
                'sku_id' => '1731317803947230727',
                'product_id' => '1731162595051210247',
                'qty' => 1,
            ]],
        ],
    ]);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['sku'])->toBe('ANKLESTRAP-03-BLACK')
        ->and($lines[0]['qty'])->toBe(1.0);
});

it('webhook payload reads line_items from embedded data order', function (): void {
    $summary = app(TikTokOrderLineSummary::class);

    $lines = $summary->fromWebhookPayload([
        'data' => [
            'order_id' => '587504560018720591',
            'order' => [
                'id' => '587504560018720591',
                'line_items' => [[
                    'seller_sku' => 'GLOVE-01-BLACK-L',
                    'quantity' => 1,
                    'sale_price' => 98843,
                ]],
            ],
        ],
    ]);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['amount'])->toBe(98843.0);
});