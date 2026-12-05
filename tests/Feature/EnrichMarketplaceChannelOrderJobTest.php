<?php

use App\Jobs\EnrichMarketplaceChannelOrderJob;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Setting;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderDetailEnricher;
use App\Services\Marketplace\OmnichannelOrdersPageRefreshService;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    config([
        'marketplace.webhook.unified_storage' => true,
        'marketplace.on_order.enabled' => true,
        'tiktok_shop.driver' => 'mock',
        'tiktok_shop.enrich_commerce_platform' => true,
        'services.shopee_admin.partner_id' => '2053195',
        'services.shopee_admin.partner_key' => 'test-admin-partner-key',
        'services.shopee_admin.base_url' => 'https://partner.shopeemobile.com',
    ]);

    Setting::query()->updateOrCreate(
        ['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG],
        [
            'group' => 'shopee_admin',
            'name' => 'Shopee Admin OAuth',
            'value' => [
                'shop_id' => 76610113,
                'access_token' => 'access-main',
                'refresh_token' => 'refresh-main',
                'expires_at' => now()->addHours(2)->toIso8601String(),
            ],
        ]
    );

    if (! Schema::hasColumn('marketplace_channel_orders', 'detail_enriched_at')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_11_30_120000_add_detail_enrich_columns_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }
});

it('does not dispatch enrich job on marketplace channel order upsert (cron or manual refresh)', function () {
    Bus::fake([EnrichMarketplaceChannelOrderJob::class]);

    $recorder = app(MarketplaceWebhookRecorder::class);
    $recorder->recordTikTok([
        'type' => 1,
        'tts_notification_id' => 'enrich-dispatch-omn-132',
        'shop_id' => '100',
        'data' => [
            'order_id' => 'ORD-ENRICH-DISPATCH',
            'order_status' => 'UNPAID',
        ],
    ], true);

    Bus::assertNotDispatched(EnrichMarketplaceChannelOrderJob::class);

    expect(MarketplaceChannelOrder::query()->where('order_ref', 'ORD-ENRICH-DISPATCH')->exists())->toBeTrue();
});

it('enriches tiktok warehouse and commerce_platform from mock get order detail', function () {
    $orderRef = 'WH-ENRICH-OMN-132';
    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '7495540735365777507',
        'order_status' => 'UNPAID',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    (new EnrichMarketplaceChannelOrderJob(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, $orderRef))
        ->handle(app(OmnichannelOrdersPageRefreshService::class));

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderRef)->first();
    expect($order)->not->toBeNull()
        ->and($order->platform_warehouse_id)->toBe('7392489215199020821')
        ->and($order->commerce_platform)->toBe('TIKTOK_SHOP')
        ->and($order->detail_enriched_at)->not->toBeNull()
        ->and($order->detail_enrich_error)->toBeNull();
});

it('reserves on_order after shopee detail enrich when push had no item_list', function () {
    $shopRef = '76610113';
    $orderRef = 'SHOPEE-ENRICH-ON-ORDER';
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Gudang Online Test']);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'IDZ',
        'platform_warehouse_name' => 'Pusat',
        'warehouse_id' => $warehouse->id,
    ]);

    $shopeeItemId = 88077001;
    $shopeeModelId = 88077002;
    $item = Item::factory()->create([
        'code' => 'SKU-ENRICH-ON-ORDER',
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $shopeeModelId,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 30,
        'on_order' => 0,
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'message' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderRef,
                        'order_status' => 'PROCESSED',
                        'item_list' => [
                            [
                                'model_sku' => 'SKU-ENRICH-ON-ORDER',
                                'item_id' => $shopeeItemId,
                                'model_id' => $shopeeModelId,
                                'model_quantity_purchased' => 3,
                                'product_location_id' => ['IDZ'],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    // Detail enrich path (cron / post-push), not page refresh shadow-first — that can hydrate warehouse from shadow without item_list and skip on_order lines.
    app(MarketplaceChannelOrderDetailEnricher::class)->enrichOrder($order, forceRefresh: true);

    $order->refresh();

    $row = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->first();

    expect((float) $row->on_order)->toBe(3.0)
        ->and(MarketplaceOnOrderReservation::count())->toBe(1);
});

it('enriches shopee warehouse keys from mocked get_order_detail', function () {
    $shopRef = '76610113';
    $orderRef = 'SHOPEE-ENRICH-132';
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Gudang Online Test']);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'IDZ',
        'platform_warehouse_name' => 'Pusat',
        'warehouse_id' => $warehouse->id,
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'message' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderRef,
                        'order_status' => 'PROCESSED',
                        'item_list' => [
                            ['product_location_id' => ['IDZ']],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    (new EnrichMarketplaceChannelOrderJob(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, $orderRef))
        ->handle(app(OmnichannelOrdersPageRefreshService::class));

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderRef)->first();
    expect($order)->not->toBeNull()
        ->and($order->platform_location_id)->toBe('IDZ')
        ->and((int) $order->aria_warehouse_id)->toBe($warehouse->id)
        ->and($order->detail_enriched_at)->not->toBeNull();
});

it('records enrich error when shopee detail api returns empty', function () {
    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => 'error',
            'message' => 'not found',
            'response' => ['order_list' => []],
        ]),
    ]);

    $orderRef = 'SHOPEE-ENRICH-FAIL';
    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '76610113',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    (new EnrichMarketplaceChannelOrderJob(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, $orderRef))
        ->handle(app(OmnichannelOrdersPageRefreshService::class));

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderRef)->first();
    expect($order->detail_enriched_at)->toBeNull()
        ->and($order->detail_enrich_error)->not->toBeNull();
});

it('does not dispatch enrich on duplicate webhook idempotency', function () {
    Bus::fake([EnrichMarketplaceChannelOrderJob::class]);

    $payload = [
        'type' => 1,
        'tts_notification_id' => 'dup-enrich-132',
        'shop_id' => '100',
        'data' => [
            'order_id' => 'ORD-DUP-ENRICH',
            'order_status' => 'UNPAID',
        ],
    ];

    $recorder = app(MarketplaceWebhookRecorder::class);
    $recorder->recordTikTok($payload, true);
    $recorder->recordTikTok($payload, true);

    Bus::assertNotDispatched(EnrichMarketplaceChannelOrderJob::class);
});