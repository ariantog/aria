<?php

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Setting;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\ShopeeOrderShadowRecorder;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
beforeEach(function () {
    config([
        'marketplace.on_order.enabled' => false,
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
});

it('cron enrich command defaults scan limit to 60', function () {
    $command = $this->app->make(\App\Console\Commands\OmnichannelEnrichChannelOrdersCommand::class);

    expect((int) $command->getDefinition()->getOption('limit')->getDefault())->toBe(60);
});

it('cron enrich command persists shopee warehouse from get_order_detail fixture', function () {
    $shopRef = '76610113';
    $orderRef = 'CRON-ENRICH-1';
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Gudang Cron']);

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
                        'shipping_carrier' => 'JNE',
                        'item_list' => [
                            [
                                'model_sku' => 'SKU-CRON',
                                'model_quantity_purchased' => 1,
                                'product_location_id' => ['IDZ'],
                            ],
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

    $this->mock(ShopeeOrderShadowRecorder::class, function ($mock) use ($shopRef, $orderRef): void {
        $mock->shouldReceive('recordFromPush')
            ->once()
            ->withArgs(fn ($shopId, $sn) => (int) $shopId === (int) $shopRef && $sn === $orderRef);
    });

    expect(Artisan::call('omnichannel:enrich-channel-orders', [
        '--order-ref' => $orderRef,
        '--sync' => true,
    ]))->toBe(0);

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderRef)->first();
    expect($order)->not->toBeNull()
        ->and((int) $order->aria_warehouse_id)->toBe($warehouse->id)
        ->and($order->detail_enriched_at)->not->toBeNull();
});

it('cron enrich selects incomplete orders outside recent complete window', function () {
    $shopRef = '76610113';
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Gudang Complete']);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'IDZ',
        'platform_warehouse_name' => 'Pusat',
        'warehouse_id' => $warehouse->id,
    ]);

    for ($i = 1; $i <= 5; $i++) {
        $orderRef = 'COMPLETE-'.$i;
        MarketplaceChannelOrder::query()->create([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'order_ref' => $orderRef,
            'shop_ref' => $shopRef,
            'order_status' => 'PROCESSED',
            'aria_warehouse_id' => $warehouse->id,
            'shipping_agent' => 'JNE',
            'detail_enriched_at' => now(),
            'last_event_at' => now()->subMinutes($i),
            'first_received_at' => now(),
        ]);

        MarketplaceOrderShadow::query()->create([
            'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
            'shop_id' => (int) $shopRef,
            'external_order_sn' => $orderRef,
            'channel_status' => 'PROCESSED',
            'compare_status' => MarketplaceOrderShadow::COMPARE_MATCHED,
            'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
            'line_summary' => ['lines' => [['sku' => 'SKU-OK', 'qty' => 1]]],
        ]);
    }

    $oldIncompleteRef = 'OLD-INCOMPLETE';
    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $oldIncompleteRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'last_event_at' => now()->subDays(30),
        'first_received_at' => now()->subDays(30),
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'message' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $oldIncompleteRef,
                        'order_status' => 'PROCESSED',
                        'shipping_carrier' => 'JNE',
                        'item_list' => [
                            [
                                'model_sku' => 'SKU-OLD',
                                'model_quantity_purchased' => 1,
                                'product_location_id' => ['IDZ'],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $this->mock(ShopeeOrderShadowRecorder::class, function ($mock) use ($shopRef, $oldIncompleteRef): void {
        $mock->shouldReceive('recordFromPush')
            ->once()
            ->withArgs(fn ($shopId, $sn) => (int) $shopId === (int) $shopRef && $sn === $oldIncompleteRef);
    });

    expect(Artisan::call('omnichannel:enrich-channel-orders', [
        '--limit' => 1,
        '--sync' => true,
    ]))->toBe(0);

    $order = MarketplaceChannelOrder::query()->where('order_ref', $oldIncompleteRef)->first();
    expect($order)->not->toBeNull()
        ->and((int) $order->aria_warehouse_id)->toBe($warehouse->id)
        ->and($order->detail_enriched_at)->not->toBeNull();
});

it('webhook recorder upsert does not call shopee get_order_detail', function () {
    config(['marketplace.webhook.unified_storage' => true]);

    Http::fake();

    $recorder = app(\App\Services\Marketplace\MarketplaceWebhookRecorder::class);
    $recorder->recordShopee(
        [
            'data' => ['ordersn' => 'PUSH-NO-API', 'status' => 'PROCESSED'],
            'shop_id' => 9,
            'code' => 3,
        ],
        true,
        9,
        3,
        'PUSH-NO-API',
        'PROCESSED',
    );

    Http::assertNothingSent();
});