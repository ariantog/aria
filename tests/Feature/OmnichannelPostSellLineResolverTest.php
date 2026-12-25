<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderPendingLine;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWebhookEvent;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderPostSellFlags;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelPostSellLinePrefetcher;
use App\Services\Marketplace\OmnichannelPostSellLineResolver;
use App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;
use App\Services\Marketplace\ShopeeOrderLineSummary;
use App\Services\Marketplace\ShopeeOrderShadowRecorder;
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

    seedNativeShopCustomerMapping(
        \App\Models\MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        'shop-cipher-1',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    return createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras(array_merge([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => '70001TT',
        'shop_ref' => 'shop-cipher-1',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ], $overrides)));
}

it('merges tiktok reservation lines with open pending lines for the same order', function () {
    if (! Schema::hasTable('marketplace_on_order_pending_lines')) {
        Artisan::call('migrate', ['--force' => true]);
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create([
        'code' => 'BELT-24-BLACK-M',
        'tiktok_shop_product_id' => '1735460790892791303',
        'tiktok_shop_sku_id' => '1735460790892791303',
    ]);

    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'commerce_platform' => 'TOKOPEDIA',
        'order_ref' => '587924706802042863',
        'shop_ref' => '7023563899186267906',
        'order_status' => 'AWAITING_COLLECTION',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),

    ]));

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => '587924706802042863',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 1,
    ]);

    MarketplaceOnOrderPendingLine::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => '587924706802042863',
        'aria_warehouse_id' => $warehouse->id,
        'tiktok_shop_product_id' => '1733220422739920391',
        'tiktok_shop_sku_id' => '1733220422739920391',
        'seller_sku' => 'CLN-CX90056-04-L',
        'qty' => 1,
    ]);

    $lines = app(OmnichannelPostSellLineResolver::class)->persistedLinesForOrder($order);

    expect($lines)->toHaveCount(2)
        ->and(collect($lines)->pluck('sku')->all())->toEqualCanonicalizing([
            'BELT-24-BLACK-M',
            'CLN-CX90056-04-L',
        ]);
});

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

it('resolves tiktok lines from open on order pending rows when reservasi has no sku row', function () {
    if (! Schema::hasTable('marketplace_on_order_pending_lines')) {
        $this->markTestSkipped('marketplace_on_order_pending_lines missing');
    }

    $order = seedTikTokPostOrder(['order_ref' => '587597445129077976']);

    MarketplaceOnOrderPendingLine::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => '587597445129077976',
        'aria_warehouse_id' => $order->aria_warehouse_id,
        'tiktok_shop_product_id' => '1740418928349284220',
        'tiktok_shop_sku_id' => '1740418928349284221',
        'seller_sku' => '',
        'qty' => 1,
    ]);

    $lines = app(OmnichannelPostSellLineResolver::class)->persistedLinesForOrder($order->fresh());

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['tiktok_shop_sku_id'])->toBe('1740418928349284221')
        ->and($lines[0]['qty'])->toBe(1.0);
});

it('resolves shopee lines from open on order pending rows', function () {
    if (! Schema::hasTable('marketplace_on_order_pending_lines')) {
        $this->markTestSkipped('marketplace_on_order_pending_lines missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'PEND-RESOLVER-SHOPEE',
        'order_status' => 'COMPLETED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),

    ]));

    MarketplaceOnOrderPendingLine::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'PEND-RESOLVER-SHOPEE',
        'aria_warehouse_id' => $warehouse->id,
        'shopee_item_id' => 88009901,
        'shopee_model_id' => 99009902,
        'seller_sku' => 'PEND-SHOPEE-SKU',
        'qty' => 2,
    ]);

    $lines = app(OmnichannelPostSellLineResolver::class)->linesForOrder($order->fresh());

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['sku'])->toBe('PEND-SHOPEE-SKU')
        ->and($lines[0]['shopee_model_id'])->toBe(99009902);
});

it('resolves shopee lines from reservations when shadow detail stub has empty item_list', function () {
    if (! Schema::hasTable('marketplace_order_shadows')) {
        Artisan::call('migrate', ['--force' => true]);
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create(['code' => 'KNEESTRAP-01-BLACK']);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    $orderRef = 'SHOPEE-STUB-NO-ITEM-LIST';

    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'order_status' => 'COMPLETED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),

    ]));

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'shop_id' => 9001,
        'channel_status' => 'COMPLETED',
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderRef,
                        'order_status' => 'COMPLETED',
                    ],
                ],
            ],
        ],
        'line_summary' => null,
        'last_event_at' => now(),
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 1,
    ]);

    $lines = app(OmnichannelPostSellLineResolver::class)->linesForOrder($order->fresh());

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['sku'])->toBe('KNEESTRAP-01-BLACK');
});

it('clears shopee line block after shadow detail is persisted with item_list', function () {
    if (! Schema::hasTable('marketplace_order_shadows')) {
        Artisan::call('migrate', ['--force' => true]);
    }

    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.channels' => ['shopee'],
    ]);

    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'KNEESTRAP-01-BLACK',
        'price' => 75000,
        'shopee_item_id' => 12001,
        'shopee_model_id' => 13001,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        \App\Models\MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        '9001',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $orderRef = 'SHOPEE-REFRESH-LINES-1';

    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),

    ]));

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'shop_id' => 9001,
        'channel_status' => 'SHIPPED',
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderRef,
                        'order_status' => 'SHIPPED',
                    ],
                ],
            ],
        ],
        'line_summary' => null,
        'last_event_at' => now(),
    ]);

    $flagsBefore = app(MarketplaceChannelOrderPostSellFlags::class)->computeForOrder($order);
    expect($flagsBefore['post_sell_block_reason'] ?? '')->toContain('Baris item tidak ditemukan');

    $apiDetail = [
        'response' => [
            'order_list' => [[
                'order_sn' => $orderRef,
                'order_status' => 'SHIPPED',
                'item_list' => [[
                    'item_sku' => 'KNEESTRAP-01-BLACK',
                    'model_sku' => '',
                    'model_quantity_purchased' => 1,
                    'item_id' => 12001,
                    'model_id' => 13001,
                    'model_discounted_price' => 75000,
                ]],
            ]],
        ],
    ];

    expect(app(ShopeeOrderLineSummary::class)->fromOrderRow($apiDetail['response']['order_list'][0])['line_count'])
        ->toBe(1);

    $shadowAfter = app(ShopeeOrderShadowRecorder::class)->recordFromApiDetailResponse(
        9001,
        $orderRef,
        'SHIPPED',
        3,
        $apiDetail,
    );

    expect($shadowAfter->line_summary['line_count'] ?? 0)->toBe(1)
        ->and($shadowAfter->compare_note)->not->toContain('shopee_api_fetch_failed');

    $lines = app(OmnichannelPostSellLineResolver::class)->linesForOrder($order->fresh());
    expect($lines)->toHaveCount(1)
        ->and($lines[0]['sku'])->toBe('KNEESTRAP-01-BLACK');

    app(OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($order->fresh());
    $order->refresh();

    expect($order->post_sell_block_reason)->toBeNull();
});

it('unions zero-json pending_lines and on_order reservations without duplicating same linked item', function () {
    if (! Schema::hasTable('marketplace_on_order_pending_lines')) {
        Artisan::call('migrate', ['--force' => true]);
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $itemA = Item::factory()->create([
        'code' => 'ZERO-JSON-DEDUPE-A',
        'tiktok_shop_product_id' => 'ZJ-PROD-A',
        'tiktok_shop_sku_id' => 'ZJ-SKU-A',
    ]);

    $orderRef = '587999000111222333';
    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'commerce_platform' => 'TOKOPEDIA',
        'order_ref' => $orderRef,
        'shop_ref' => '7023563899186267906',
        'order_status' => 'AWAITING_COLLECTION',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]));

    // Both tables hold a row for ZJ-PROD-A / itemA (qty 1), plus a second open pending SKU B (qty 2).
    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $itemA->id,
        'qty' => 1,
    ]);

    MarketplaceOnOrderPendingLine::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'aria_warehouse_id' => $warehouse->id,
        'tiktok_shop_product_id' => 'ZJ-PROD-A',
        'tiktok_shop_sku_id' => 'ZJ-SKU-A',
        'seller_sku' => 'LEGACY-SELLER-A',
        'qty' => 1,
    ]);

    MarketplaceOnOrderPendingLine::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'aria_warehouse_id' => $warehouse->id,
        'tiktok_shop_product_id' => 'ZJ-PROD-B',
        'tiktok_shop_sku_id' => 'ZJ-SKU-B',
        'seller_sku' => 'UNLINKED-B',
        'qty' => 2,
    ]);

    $lines = app(OmnichannelPostSellLineResolver::class)->persistedLinesForOrder($order);
    expect($lines)->toHaveCount(2);

    $byProduct = collect($lines)->keyBy('tiktok_shop_product_id');
    expect((float) ($byProduct->get('ZJ-PROD-A')['qty'] ?? 0))->toBe(1.0)
        ->and((float) ($byProduct->get('ZJ-PROD-B')['qty'] ?? 0))->toBe(2.0);
});
