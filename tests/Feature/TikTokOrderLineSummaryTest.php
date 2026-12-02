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

it('defaults missing qty to one per line item row and aggregates duplicate skus', function (): void {
    $summary = app(TikTokOrderLineSummary::class);

    $lines = $summary->fromOrderDetailResponse([
        'data' => [
            'orders' => [[
                'line_items' => [
                    [
                        'seller_sku' => 'DUPE-SKU',
                        'product_id' => 'P1',
                        'sku_id' => 'S1',
                    ],
                    [
                        'seller_sku' => 'DUPE-SKU',
                        'product_id' => 'P1',
                        'sku_id' => 'S1',
                    ],
                    [
                        'seller_sku' => 'DUPE-SKU',
                        'product_id' => 'P1',
                        'sku_id' => 'S1',
                        'quantity' => 2,
                    ],
                ],
            ]],
        ],
    ]);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['sku'])->toBe('DUPE-SKU')
        ->and($lines[0]['qty'])->toBe(4.0);
});

it('aggregates duplicate lines keyed by tiktok product and sku id when seller sku empty', function (): void {
    $summary = app(TikTokOrderLineSummary::class);

    $lines = $summary->fromOrderDetailResponse([
        'data' => [
            'orders' => [[
                'line_items' => [
                    ['product_id' => 'P2', 'sku_id' => 'S2'],
                    ['product_id' => 'P2', 'sku_id' => 'S2'],
                ],
            ]],
        ],
    ]);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['qty'])->toBe(2.0)
        ->and($lines[0]['tiktok_shop_product_id'])->toBe('P2');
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