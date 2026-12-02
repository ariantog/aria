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