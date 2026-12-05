<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubelioorder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\Setting;
use App\Models\Shopeesync;
use App\Models\WarehouseItem;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\Shopee\ShopeePushSignatureVerifier;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'services.shopee_push.partner_key' => 'test-partner-key',
        'services.shopee_push.verify_signature' => true,
        'services.shopee_push.shadow_enabled' => false,
        'services.shopee_push.store_inbox' => false,
        'services.shopee_push.precreate_jubelio_queue' => false,
        'marketplace.on_order.enabled' => true,
    ]);
});

it('increases on_order without jubelio placeholder when push includes item_list', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 9,
        'shopee_location_id' => 'IDZ',
        'shopee_warehouse_id' => 1,
        'shopee_warehouse_name' => 'Test WH',
    ]);

    $shopeeItemId = 77010001;
    $shopeeModelId = 77010002;
    $item = Item::factory()->create([
        'code' => 'SKU-SHP-ON-1',
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $shopeeModelId,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 50,
        'on_order' => 0,
    ]);

    $body = json_encode([
        'data' => [
            'ordersn' => 'SHPONORDER1',
            'status' => 'PROCESSED',
            'item_list' => [
                [
                    'model_sku' => 'SKU-SHP-ON-1',
                    'item_id' => $shopeeItemId,
                    'model_id' => $shopeeModelId,
                    'model_quantity_purchased' => 3,
                    'product_location_id' => ['IDZ'],
                ],
            ],
        ],
        'shop_id' => 9,
        'code' => 3,
        'timestamp' => 1660123127,
    ], JSON_THROW_ON_ERROR);

    $callbackUrl = url(route('shopee.push', [], false));
    $authorization = app(ShopeePushSignatureVerifier::class)->sign($callbackUrl, $body);

    $this->call('POST', route('shopee.push'), [], [], [], [
        'HTTP_AUTHORIZATION' => $authorization,
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertOk();

    expect(Jubelioorder::count())->toBe(0);

    $row = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->first();

    expect($row)->not->toBeNull()
        ->and((float) $row->quantity)->toBe(50.0)
        ->and((float) $row->on_order)->toBe(3.0)
        ->and(MarketplaceOnOrderReservation::count())->toBe(1);
});

it('does not double on_order on duplicate shopee push when reservations exist', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 9,
        'shopee_location_id' => 'IDZ',
        'shopee_warehouse_id' => 1,
        'shopee_warehouse_name' => 'Test WH',
    ]);

    $shopeeItemId = 77020001;
    $shopeeModelId = 77020002;
    $item = Item::factory()->create([
        'code' => 'SKU-SHP-IDEM',
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $shopeeModelId,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 20,
        'on_order' => 0,
    ]);

    $body = json_encode([
        'data' => [
            'ordersn' => 'SHP_IDEM',
            'status' => 'PROCESSED',
            'item_list' => [[
                'model_sku' => 'SKU-SHP-IDEM',
                'item_id' => $shopeeItemId,
                'model_id' => $shopeeModelId,
                'model_quantity_purchased' => 2,
                'product_location_id' => ['IDZ'],
            ]],
        ],
        'shop_id' => 9,
        'code' => 3,
        'timestamp' => 1,
    ], JSON_THROW_ON_ERROR);
    $callbackUrl = url(route('shopee.push', [], false));
    $authorization = app(ShopeePushSignatureVerifier::class)->sign($callbackUrl, $body);
    $headers = [
        'HTTP_AUTHORIZATION' => $authorization,
        'CONTENT_TYPE' => 'application/json',
    ];

    $this->call('POST', route('shopee.push'), [], [], [], $headers, $body)->assertOk();
    $this->call('POST', route('shopee.push'), [], [], [], $headers, $body)->assertOk();

    $row = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->first();

    expect((float) $row->on_order)->toBe(2.0)
        ->and(MarketplaceOnOrderReservation::count())->toBe(1);
});

it('fetches get_order_detail when shopee push omits item_list', function () {
    config([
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
                'shop_id' => 9,
                'access_token' => 'access-main',
                'refresh_token' => 'refresh-main',
                'expires_at' => now()->addHours(2)->toIso8601String(),
            ],
        ]
    );

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 9,
        'shopee_location_id' => 'IDZ',
        'shopee_warehouse_id' => 1,
        'shopee_warehouse_name' => 'Test WH',
    ]);

    $shopeeItemId = 77030001;
    $shopeeModelId = 77030002;
    $item = Item::factory()->create([
        'code' => 'SKU-SHP-API-ON',
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $shopeeModelId,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 25,
        'on_order' => 0,
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'message' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => 'SHP-API-ON-1',
                        'order_status' => 'PROCESSED',
                        'item_list' => [
                            [
                                'model_sku' => 'SKU-SHP-API-ON',
                                'item_id' => $shopeeItemId,
                                'model_id' => $shopeeModelId,
                                'model_quantity_purchased' => 2,
                                'product_location_id' => ['IDZ'],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $body = json_encode([
        'data' => [
            'ordersn' => 'SHP-API-ON-1',
            'status' => 'PROCESSED',
        ],
        'shop_id' => 9,
        'code' => 3,
        'timestamp' => 1660123127,
    ], JSON_THROW_ON_ERROR);

    $callbackUrl = url(route('shopee.push', [], false));
    $authorization = app(ShopeePushSignatureVerifier::class)->sign($callbackUrl, $body);

    $this->call('POST', route('shopee.push'), [], [], [], [
        'HTTP_AUTHORIZATION' => $authorization,
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertOk();

    $row = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->first();

    expect((float) $row->quantity)->toBe(25.0)
        ->and((float) $row->on_order)->toBe(2.0)
        ->and(MarketplaceOnOrderReservation::count())->toBe(1);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'get_order_detail'));
});

it('reserves on_order for cod unpaid shopee push without jubelio', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 9,
        'shopee_location_id' => 'IDZ',
        'shopee_warehouse_id' => 1,
        'shopee_warehouse_name' => 'Test WH',
    ]);

    $item = Item::factory()->create([
        'code' => 'GLOVE-01-BLACK-M',
        'shopee_item_id' => 881100,
        'shopee_model_id' => 442200,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 12,
        'on_order' => 0,
    ]);

    $body = json_encode([
        'data' => [
            'ordersn' => '26120302JNP9NC',
            'status' => 'UNPAID',
            'cod' => true,
            'item_list' => [
                [
                    'model_sku' => 'WRONG-SELLER-SKU',
                    'item_id' => 881100,
                    'model_id' => 442200,
                    'model_quantity_purchased' => 1,
                    'product_location_id' => ['IDZ'],
                ],
            ],
        ],
        'shop_id' => 9,
        'code' => 3,
        'timestamp' => 1660123127,
    ], JSON_THROW_ON_ERROR);

    $authorization = app(ShopeePushSignatureVerifier::class)->sign(url(route('shopee.push', [], false)), $body);

    $this->call('POST', route('shopee.push'), [], [], [], [
        'HTTP_AUTHORIZATION' => $authorization,
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertOk();

    expect(Jubelioorder::count())->toBe(0);

    $row = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->first();

    expect((float) $row->on_order)->toBe(1.0)
        ->and(MarketplaceOnOrderReservation::count())->toBe(1);
});

it('applyLines resolves shopee linked sku by marketplace ids', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create([
        'code' => 'LINK-ID-SKU',
        'shopee_item_id' => 1001,
        'shopee_model_id' => 2002,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);

    app(\App\Services\Marketplace\ShopeePushWebhookOnOrderApplicator::class)->applyLines(
        'shopee',
        'APPLY-LINES-1',
        $warehouse->id,
        [
            [
                'sku' => '',
                'qty' => 2,
                'shopee_item_id' => 1001,
                'shopee_model_id' => 2002,
            ],
        ],
    );

    expect((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(2.0)
        ->and(MarketplaceOnOrderReservation::count())->toBe(1);
});

it('skips on_order when shopee push on_order flag is off', function () {
    config(['marketplace.on_order.enabled' => false]);

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 9,
        'shopee_location_id' => 'IDZ',
        'shopee_warehouse_id' => 1,
        'shopee_warehouse_name' => 'Test WH',
    ]);

    $item = Item::factory()->create(['code' => 'SKU-SHP-OFF']);
    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    $body = json_encode([
        'data' => [
            'ordersn' => 'SHP_OFF',
            'status' => 'PROCESSED',
            'item_list' => [
                ['model_sku' => 'SKU-SHP-OFF', 'model_quantity_purchased' => 5, 'product_location_id' => ['IDZ']],
            ],
        ],
        'shop_id' => 9,
        'code' => 3,
        'timestamp' => 1,
    ], JSON_THROW_ON_ERROR);

    $authorization = app(ShopeePushSignatureVerifier::class)->sign(url(route('shopee.push', [], false)), $body);

    $this->call('POST', route('shopee.push'), [], [], [], [
        'HTTP_AUTHORIZATION' => $authorization,
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertOk();

    $row = WarehouseItem::query()->where('warehouse_id', $warehouse->id)->where('item_id', $item->id)->first();
    expect((float) $row->on_order)->toBe(0.0);
});