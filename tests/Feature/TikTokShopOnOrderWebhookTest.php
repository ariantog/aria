<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\TiktokShopSync;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\TikTokShopWebhookOnOrderApplicator;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use App\Services\TikTokShop\TikTokShopWebhookSignatureVerifier;
use Mockery\MockInterface;

beforeEach(function () {
    config([
        'tiktok_shop.app_key' => 'abcdef',
        'tiktok_shop.app_secret' => '123',
        'tiktok_shop.webhook.enabled' => true,
        'tiktok_shop.webhook.verify_signature' => true,
        'tiktok_shop.webhook.store_inbox' => true,
        'tiktok_shop.driver' => 'mock',
        'tiktok_shop.enrich_commerce_platform' => false,
        'marketplace.webhook.unified_storage' => false,
        'marketplace.on_order.enabled' => true,
    ]);
});

it('increases on_order and takes the units out of physical qty on tiktok awaiting shipment webhook', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    TiktokShopSync::create([
        'shop_ref' => '7495540735365777507',
        'shop_cipher' => '',
        'shop_name' => 'Test',
        'warehouse_id' => $warehouse->id,
    ]);

    $item = Item::factory()->create([
        'code' => 'SKU-TTS-ON-1',
        'tiktok_shop_product_id' => 'PROD-ONORDER-MOCK',
        'tiktok_shop_sku_id' => 'SKU-ONORDER-MOCK',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 40,
        'on_order' => 0,
    ]);

    $body = json_encode([
        'type' => 1,
        'tts_notification_id' => 'on-order-tts-1',
        'shop_id' => '7495540735365777507',
        'timestamp' => 1718305585,
        'data' => [
            'order_id' => 'ONORDER-TEST-1',
            'order_status' => 'AWAITING_SHIPMENT',
            'update_time' => 1718305585,
            'line_items' => [
                [
                    'product_id' => 'PROD-ONORDER-MOCK',
                    'sku_id' => 'SKU-ONORDER-MOCK',
                    'quantity' => 2,
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->mock(TikTokShopOpenApiService::class, function (MockInterface $mock) {
        $mock->shouldNotReceive('getOrderDetail');
    });

    $authorization = app(TikTokShopWebhookSignatureVerifier::class)->sign($body);

    $this->call(
        'POST',
        route('tiktok-shop.webhook'),
        [],
        [],
        [],
        [
            'HTTP_AUTHORIZATION' => $authorization,
            'CONTENT_TYPE' => 'application/json',
        ],
        $body,
    )->assertOk();

    $row = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->first();

    expect($row)->not->toBeNull()
        ->and((float) $row->quantity)->toBe(38.0)
        ->and((float) $row->on_order)->toBe(2.0);

    expect(MarketplaceOnOrderReservation::count())->toBe(1);

    $this->call(
        'POST',
        route('tiktok-shop.webhook'),
        [],
        [],
        [],
        [
            'HTTP_AUTHORIZATION' => $authorization,
            'CONTENT_TYPE' => 'application/json',
        ],
        $body,
    )->assertOk();

    $row->refresh();
    expect((float) $row->on_order)->toBe(2.0)
        ->and(MarketplaceOnOrderReservation::count())->toBe(1);
});

it('does not fetch getOrderDetail when tiktok webhook omits line items', function () {
    $this->mock(TikTokShopOpenApiService::class, function (MockInterface $mock) {
        $mock->shouldNotReceive('getOrderDetail');
    });

    $warehouse = Addrbook::factory()->warehouse()->create();
    TiktokShopSync::create([
        'shop_ref' => '7495540735365777507',
        'shop_cipher' => '',
        'shop_name' => 'Test',
        'warehouse_id' => $warehouse->id,
    ]);

    $item = Item::factory()->create(['code' => 'SKU-TTS-API-ON']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 25,
        'on_order' => 0,
    ]);

    $body = json_encode([
        'type' => 1,
        'tts_notification_id' => 'on-order-tts-no-lines',
        'shop_id' => '7495540735365777507',
        'timestamp' => 1718305585,
        'data' => [
            'order_id' => 'TTS-NO-LINES-1',
            'order_status' => 'AWAITING_SHIPMENT',
        ],
    ], JSON_THROW_ON_ERROR);

    $authorization = app(TikTokShopWebhookSignatureVerifier::class)->sign($body);

    $this->call('POST', route('tiktok-shop.webhook'), [], [], [], [
        'HTTP_AUTHORIZATION' => $authorization,
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertOk();

    $row = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->first();

    expect((float) $row->quantity)->toBe(25.0)
        ->and((float) $row->on_order)->toBe(0.0)
        ->and(MarketplaceOnOrderReservation::count())->toBe(0);
});

it('reserves on_order from tiktok product sku link when seller sku is empty', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create([
        'code' => 'TT-LINKED-RESERVE',
        'tiktok_shop_product_id' => 'PROD-LINK-RES',
        'tiktok_shop_sku_id' => 'SKU-LINK-RES',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 12,
        'on_order' => 0,
    ]);

    app(TikTokShopWebhookOnOrderApplicator::class)->applyLines(
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'TTS-LINK-RES-1',
        $warehouse->id,
        [[
            'qty' => 2,
            'sku' => '',
            'tiktok_shop_product_id' => 'PROD-LINK-RES',
            'tiktok_shop_sku_id' => 'SKU-LINK-RES',
        ]],
    );

    $row = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->first();

    expect((float) $row->on_order)->toBe(2.0)
        ->and(MarketplaceOnOrderReservation::count())->toBe(1);
});

it('skips on_order when feature flag is off', function () {
    config(['marketplace.on_order.enabled' => false]);

    $warehouse = Addrbook::factory()->warehouse()->create();
    TiktokShopSync::create([
        'shop_ref' => '7495540735365777507',
        'shop_cipher' => '',
        'shop_name' => 'Test',
        'warehouse_id' => $warehouse->id,
    ]);

    $item = Item::factory()->create([
        'code' => 'SKU-TTS-ON-1',
        'tiktok_shop_product_id' => 'PROD-ONORDER-MOCK',
        'tiktok_shop_sku_id' => 'SKU-ONORDER-MOCK',
    ]);
    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 40,
        'on_order' => 0,
    ]);

    $body = json_encode([
        'type' => 1,
        'tts_notification_id' => 'on-order-tts-off',
        'shop_id' => '7495540735365777507',
        'timestamp' => 1718305585,
        'data' => [
            'order_id' => 'ONORDER-TEST-2',
            'order_status' => 'AWAITING_SHIPMENT',
        ],
    ], JSON_THROW_ON_ERROR);

    $authorization = app(TikTokShopWebhookSignatureVerifier::class)->sign($body);

    $this->call('POST', route('tiktok-shop.webhook'), [], [], [], [
        'HTTP_AUTHORIZATION' => $authorization,
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertOk();

    $row = WarehouseItem::query()->where('warehouse_id', $warehouse->id)->where('item_id', $item->id)->first();
    expect((float) $row->on_order)->toBe(0.0);
});
