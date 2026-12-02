<?php

use App\Models\Item;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Setting;
use App\Services\Marketplace\MarketplaceListingStockPusher;
use App\Services\Marketplace\TikTokListingStockWriter;
use App\Services\TikTokShop\TikTokShopOAuthService;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config([
        'tiktok_shop.driver' => 'live',
        'tiktok_shop.app_key' => 'test-app-key',
        'tiktok_shop.app_secret' => 'test-app-secret',
        'tiktok_shop.api_base_url' => 'https://open-api.tiktokglobalshop.com',
        'tiktok_shop.product_api_version' => '202502',
        'tiktok_shop.inventory_api_version' => '202309',
    ]);

    Setting::query()->updateOrCreate(
        ['slug' => TikTokShopOAuthService::OAUTH_SETTING_SLUG],
        [
            'group' => 'tiktok_shop',
            'name' => 'TikTok Shop OAuth',
            'value' => [
                'access_token' => 'live-access-token',
                'refresh_token' => 'refresh-token',
                'expires_at' => now()->addHours(2)->toIso8601String(),
            ],
        ]
    );
});

it('calls partner inventory update with product sku and warehouse', function (): void {
    Http::fake([
        'https://open-api.tiktokglobalshop.com/product/202309/products/prod-9/inventory/update*' => Http::response([
            'code' => 0,
            'message' => 'Success',
            'data' => [],
        ], 200),
    ]);

    $item = Item::factory()->create([
        'tiktok_shop_product_id' => 'prod-9',
        'tiktok_shop_sku_id' => 'sku-9',
    ]);

    $writer = app(TikTokListingStockWriter::class);
    $result = $writer->pushSellable($item, 'shop-ref', 'cipher-xy', 'wh-platform-1', 18, 'TOKOPEDIA');

    expect($result['ok'])->toBeTrue()
        ->and($result['skipped'])->toBeFalse()
        ->and($result['http_status'])->toBe(200);

    Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
        $url = (string) $request->url();
        if (! str_contains($url, '/product/202309/products/prod-9/inventory/update')) {
            return false;
        }

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        expect($query['shop_cipher'] ?? '')->toBe('cipher-xy');

        $body = json_decode($request->body(), true);
        expect($body['skus'][0]['id'])->toBe('sku-9')
            ->and($body['skus'][0]['inventory'][0]['warehouse_id'])->toBe('wh-platform-1')
            ->and($body['skus'][0]['inventory'][0]['quantity'])->toBe(18)
            ->and($body)->not->toHaveKey('sku_warehouse_stock_update_mode');

        return true;
    });
});

it('returns error when tiktok product link missing', function (): void {
    $item = Item::factory()->create([
        'tiktok_shop_product_id' => null,
        'tiktok_shop_sku_id' => null,
    ]);

    $result = app(TikTokListingStockWriter::class)->pushSellable(
        $item,
        'shop-ref',
        'cipher-xy',
        'wh-platform-1',
        5,
    );

    expect($result['ok'])->toBeFalse()
        ->and($result['skipped'])->toBeFalse()
        ->and($result['http_status'])->toBe(0);
});

it('counts tiktok push as success in marketplace listing stock pusher', function (): void {
    Http::fake([
        'https://open-api.tiktokglobalshop.com/product/202309/products/tp1/inventory/update*' => Http::response([
            'code' => 0,
            'message' => 'Success',
            'data' => [],
        ], 200),
    ]);

    $warehouse = \App\Models\Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create([
        'code' => 'TT-LST-WRITER',
        'tiktok_shop_product_id' => 'tp1',
        'tiktok_shop_sku_id' => 'tsk1',
    ]);

    \App\Models\WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 9,
        'on_order' => 0,
    ]);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        'shop_ref' => 'tt-shop-1',
        'shop_cipher' => 'cipher-1',
        'platform_warehouse_id' => 'wh-9',
        'warehouse_id' => $warehouse->id,
        'commerce_platform' => 'TOKOPEDIA',
    ]);

    config(['marketplace.listing_push.allowlist_item_ids' => [999_999]]);

    $stats = app(MarketplaceListingStockPusher::class)->pushAllChannelsForItemAtWarehouse(
        $item,
        $warehouse->id,
        MarketplaceListingStockPusher::TRIGGER_TRANSACTION_MANUAL,
    );

    expect($stats['pushed'])->toBe(1)
        ->and($stats['errors'])->toBe([]);
});

it('updateProductInventory uses mock driver without http', function (): void {
    config(['tiktok_shop.driver' => 'mock']);

    $result = app(TikTokShopOpenApiService::class)->updateProductInventory(
        'cipher',
        'prod',
        'sku',
        'wh',
        12,
    );

    expect($result['ok'])->toBeTrue()
        ->and($result['http_status'])->toBe(200);
});

it('retries inventory update with fallback API version when primary version is invalid', function (): void {
    config(['tiktok_shop.inventory_api_version' => '202502']);

    Http::fake([
        'https://open-api.tiktokglobalshop.com/product/202502/products/prod-fallback/inventory/update*' => Http::response([
            'code' => 40001,
            'message' => "Invalid API version. The 'version' query parameter is invalid.",
        ], 400),
        'https://open-api.tiktokglobalshop.com/product/202309/products/prod-fallback/inventory/update*' => Http::response([
            'code' => 0,
            'message' => 'Success',
            'data' => [],
        ], 200),
    ]);

    $result = app(TikTokShopOpenApiService::class)->updateProductInventory(
        'cipher',
        'prod-fallback',
        'sku-fb',
        'wh-fb',
        7,
    );

    expect($result['ok'])->toBeTrue()
        ->and($result['http_status'])->toBe(200);

    Http::assertSentCount(2);
    Http::assertSent(fn (\Illuminate\Http\Client\Request $request) => str_contains($request->url(), '/product/202309/'));
});