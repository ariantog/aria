<?php

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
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