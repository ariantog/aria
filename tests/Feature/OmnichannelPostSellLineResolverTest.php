<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceWebhookEvent;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelPostSellLinePrefetcher;
use App\Services\Marketplace\OmnichannelPostSellLineResolver;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;

function stubTikTokOpenApiOrderDetailMock(MockInterface $mock, ?array $detailResponse): void
{
    $mock->shouldReceive('getOrderDetail')->andReturn($detailResponse);
    $mock->shouldReceive('extractFirstOrder')->andReturnUsing(function (?array $response) {
        if ($response === null) {
            return null;
        }

        $orders = $response['data']['orders'] ?? null;
        if (! is_array($orders) || $orders === []) {
            $orders = $response['data']['order_list'] ?? null;
        }
        if (! is_array($orders) || $orders === []) {
            $single = $response['data']['order'] ?? null;

            return is_array($single) ? $single : null;
        }

        $first = $orders[0] ?? null;

        return is_array($first) ? $first : null;
    });
    $mock->shouldReceive('resolveShopCipherForOrderDetail')->andReturnUsing(
        fn (?string $cipher, ?string $shopRef) => filled($cipher)
            ? trim((string) $cipher)
            : (trim((string) config('tiktok_shop.shop_cipher', '')) ?: null),
    );
}

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
        'marketplace.post_sell.fetch_tiktok_lines_on_post' => false,
    ]);
});

function seedTikTokPostOrder(array $overrides = []): MarketplaceChannelOrder
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'TT-NATIVE-SKU',
        'tiktok_shop_product_id' => 'PROD-1',
        'tiktok_shop_sku_id' => 'SKU-1',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);

    \App\Models\Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'TikTok Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    $shopRef = (string) ($overrides['shop_ref'] ?? 'shop-cipher-1');
    wireNativePostSellCustomerMapping(
        (int) $warehouse->id,
        (int) $customer->id,
        $shopRef,
        'tiktok',
    );

    return createMarketplaceChannelOrder(array_merge([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => '70001TT',
        'shop_ref' => 'shop-cipher-1',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ], $overrides));
}

it('resolves tiktok lines from older webhook when newest event is status only', function () {
    if (! Schema::hasTable('marketplace_webhook_events')) {
        Artisan::call('migrate', ['--force' => true]);
    }

    $order = seedTikTokPostOrder();

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => '70001TT',
        'shop_ref' => 'shop-cipher-1',
        'idempotency_key' => 'tt-lines-new',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'order_id' => '70001TT',
                'order_status' => 'IN_TRANSIT',
            ],
        ],
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => '70001TT',
        'shop_ref' => 'shop-cipher-1',
        'idempotency_key' => 'tt-lines-old',
        'received_at' => now()->subHour(),
        'payload' => [
            'data' => [
                'order_id' => '70001TT',
                'order_status' => 'AWAITING_SHIPMENT',
                'line_items' => [
                    [
                        'seller_sku' => 'TT-NATIVE-SKU',
                        'quantity' => 1,
                        'product_id' => 'PROD-1',
                        'sku_id' => 'SKU-1',
                    ],
                ],
            ],
        ],
    ]);

    $lines = app(OmnichannelPostSellLineResolver::class)->linesForOrder($order->fresh());

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['sku'])->toBe('TT-NATIVE-SKU');
});

it('resolves tiktok line amount from webhook sale_price', function () {
    if (! Schema::hasTable('marketplace_webhook_events')) {
        Artisan::call('migrate', ['--force' => true]);
    }

    $order = seedTikTokPostOrder(['order_ref' => '587504560018720591']);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => '587504560018720591',
        'shop_ref' => 'shop-cipher-1',
        'idempotency_key' => 'tt-lines-sale-price',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'order_id' => '587504560018720591',
                'order_status' => 'IN_TRANSIT',
                'line_items' => [[
                    'seller_sku' => 'TT-NATIVE-SKU',
                    'quantity' => 1,
                    'sale_price' => 98843,
                    'original_price' => 129000,
                    'product_id' => 'PROD-1',
                    'sku_id' => 'SKU-1',
                ]],
            ],
        ],
    ]);

    $lines = app(OmnichannelPostSellLineResolver::class)->linesForOrder($order->fresh());

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['amount'])->toBe(98843.0);
});

it('poster skips with line reason when tiktok has no shadow webhook or reservasi', function () {
    $order = seedTikTokPostOrder();

    $reason = app(OmnichannelShippedOrderPoster::class)->diagnosePrimarySkipReason($order->fresh());

    expect($reason)->toContain('Baris item tidak ditemukan');

    $batch = app(OmnichannelShippedOrderPoster::class)->runBatch('tiktok', 5, false, $order->order_ref);

    expect($batch['posted'])->toBe(0)
        ->and($batch['skipped'])->toBe(0);
});

it('can load tiktok lines via get_order_detail when enabled', function () {
    config(['marketplace.post_sell.fetch_tiktok_lines_on_post' => true]);

    $order = seedTikTokPostOrder();

    $this->mock(TikTokShopOpenApiService::class, function (MockInterface $mock): void {
        stubTikTokOpenApiOrderDetailMock($mock, [
            'data' => [
                'orders' => [[
                    'line_items' => [[
                        'seller_sku' => 'TT-NATIVE-SKU',
                        'quantity' => 2,
                        'sale_price' => 49421.5,
                        'product_id' => 'PROD-1',
                        'sku_id' => 'SKU-1',
                    ]],
                ]],
            ],
        ]);
    });

    $lines = app(OmnichannelPostSellLineResolver::class)->linesForOrder($order);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['qty'])->toBe(2.0)
        ->and($lines[0]['amount'])->toBe(98843.0);
});

it('prefetch persists tiktok detail for line resolver and batch post', function () {
    config([
        'marketplace.post_sell.fetch_tiktok_lines_on_post' => true,
        'marketplace.post_sell.prefetch_lines_before_post' => true,
    ]);

    $order = seedTikTokPostOrder();

    $this->mock(TikTokShopOpenApiService::class, function (MockInterface $mock): void {
        stubTikTokOpenApiOrderDetailMock($mock, [
            'data' => [
                'orders' => [[
                    'line_items' => [[
                        'seller_sku' => 'TT-NATIVE-SKU',
                        'quantity' => 1,
                        'product_id' => 'PROD-1',
                        'sku_id' => 'SKU-1',
                    ]],
                ]],
            ],
        ]);
    });

    $result = app(OmnichannelPostSellLinePrefetcher::class)->prefetchOrder($order);
    expect($result['warmed'])->toBeTrue();

    $lines = app(OmnichannelPostSellLineResolver::class)->linesForOrder($order->fresh());
    expect($lines)->toHaveCount(1);

    app(\App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher::class)
        ->refreshOrder($order->fresh());

    $stats = app(OmnichannelShippedOrderPoster::class)->runBatch('tiktok', 5, false, $order->order_ref);
    expect($stats['posted'])->toBe(1)
        ->and($stats['skipped'])->toBe(0);
});

it('prefetches tiktok lines when seller_sku empty but product and sku id linked', function () {
    config(['marketplace.post_sell.fetch_tiktok_lines_on_post' => true]);

    $order = seedTikTokPostOrder();

    $this->mock(TikTokShopOpenApiService::class, function (MockInterface $mock): void {
        stubTikTokOpenApiOrderDetailMock($mock, [
            'data' => [
                'orders' => [[
                    'commerce_platform' => 'TOKOPEDIA',
                    'line_items' => [[
                        'seller_sku' => '',
                        'quantity' => 1,
                        'product_id' => 'PROD-1',
                        'sku_id' => 'SKU-1',
                    ]],
                ]],
            ],
        ]);
    });

    $result = app(OmnichannelPostSellLinePrefetcher::class)->prefetchOrder($order);

    expect($result['warmed'])->toBeTrue();

    $lines = app(OmnichannelPostSellLineResolver::class)->linesForOrder($order->fresh());
    expect($lines)->toHaveCount(1)
        ->and($lines[0]['sku'])->toBe('TT-NATIVE-SKU');
});

it('prefetch tiktok reports empty api order not as missing line_items only', function () {
    config(['marketplace.post_sell.fetch_tiktok_lines_on_post' => true]);

    $order = seedTikTokPostOrder();

    $this->mock(TikTokShopOpenApiService::class, function (MockInterface $mock): void {
        stubTikTokOpenApiOrderDetailMock($mock, [
            'code' => 0,
            'data' => ['orders' => []],
        ]);
    });

    $result = app(OmnichannelPostSellLinePrefetcher::class)->prefetchOrder($order);

    expect($result['warmed'])->toBeFalse()
        ->and($result['error'])->toContain('order tidak ada di API');
});

it('prefetch command reports warmed rows', function () {
    config(['marketplace.post_sell.fetch_tiktok_lines_on_post' => true]);

    $order = seedTikTokPostOrder(['order_ref' => '70002TT', 'order_status' => 'SHIPPED']);
    $order->forceFill([
        'post_sell_kpi_eligible' => true,
        'post_sell_kpi_error' => false,
        'post_sell_block_reason' => null,
        'post_sell_shipped' => true,
    ])->saveQuietly();

    $this->mock(TikTokShopOpenApiService::class, function (MockInterface $mock): void {
        stubTikTokOpenApiOrderDetailMock($mock, [
            'data' => [
                'orders' => [[
                    'line_items' => [[
                        'seller_sku' => 'TT-NATIVE-SKU',
                        'quantity' => 1,
                        'product_id' => 'PROD-1',
                        'sku_id' => 'SKU-1',
                    ]],
                ]],
            ],
        ]);
    });

    Artisan::call('omnichannel:prefetch-post-sell-lines', [
        '--order-ref' => '70002TT',
    ]);

    expect(Artisan::output())->toContain('warmed');
});

it('resolves tiktok lines from on order reservations', function () {
    $order = seedTikTokPostOrder();
    $item = Item::query()->where('code', 'TT-NATIVE-SKU')->first();

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => '70001TT',
        'warehouse_id' => $order->aria_warehouse_id,
        'item_id' => $item->id,
        'qty' => 1,
    ]);

    $lines = app(OmnichannelPostSellLineResolver::class)->linesForOrder($order->fresh());

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['sku'])->toBe('TT-NATIVE-SKU');
});