<?php

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
use App\Models\Setting;
use App\Models\Shopeesync;
use App\Models\User;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\OmnichannelMarketplaceOrderTrackingPersist;
use App\Services\Marketplace\OmnichannelShopeeOrderTrackingPersist;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\TikTokShop\TikTokShopOAuthService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at')) {
        $this->artisan('migrate', [
            '--path' => 'database/migrations/2026_12_05_180000_add_awb_scan_columns_to_marketplace_channel_orders.php',
        ]);
    }
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_document_requested_at')) {
        $this->artisan('migrate', [
            '--path' => 'database/migrations/2026_11_24_220000_add_awb_document_ready_columns_to_marketplace_channel_orders.php',
        ]);
    }
});

it('requires omnichannel-orders permission for awb scan options', function () {
    User::factory()->create();
    $user = User::factory()->create();

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/mobile/v1/omnichannel/awb-scan/options')
        ->assertForbidden();
});

it('scans shopee order by tracking and moves ops bucket to ready to ship', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'WH Scan']);

    Shopeesync::query()->create([
        'shop_id' => 90001,
        'warehouse_id' => $warehouse->id,
        'shopee_location_id' => 'LOC-SCAN',
        'shopee_warehouse_id' => 90001,
        'shopee_warehouse_name' => 'Shopee Test',
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => '241205ABC123',
        'shop_ref' => '90001',
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $warehouse->id,
        'awb_document_requested_at' => now()->subHours(2),
        'awb_printed_at' => now()->subHour(),
        'tracking_number' => 'SPX-SCAN-001',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    expect($ops->resolveOpsBucketCodeForOrder($order->fresh()))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_NEED_AWB_PRINT);

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/mobile/v1/omnichannel/awb-scan', [
        'warehouse_id' => $warehouse->id,
        'barcodes' => ['SPX-SCAN-001'],
    ]);

    $response->assertCreated()
        ->assertJsonCount(1, 'created')
        ->assertJsonPath('created.0.order_ref', '241205ABC123');

    $order->refresh();
    expect($order->awb_scanned_at)->not->toBeNull()
        ->and($order->awb_scanned_by)->toBe($user->id)
        ->and($ops->resolveOpsBucketCodeForOrder($order))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);
});

it('skips shopee scan when minta awb not done', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::query()->create([
        'shop_id' => 90002,
        'warehouse_id' => $warehouse->id,
        'shopee_location_id' => 'LOC-2',
        'shopee_warehouse_id' => 90002,
        'shopee_warehouse_name' => 'Shopee Test 2',
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'NO-AWB-PRINT',
        'shop_ref' => '90002',
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->actingAs($user, 'sanctum')->postJson('/api/mobile/v1/omnichannel/awb-scan', [
        'warehouse_id' => $warehouse->id,
        'barcodes' => ['NO-AWB-PRINT'],
    ])
        ->assertOk()
        ->assertJsonCount(0, 'created')
        ->assertJsonCount(1, 'skipped')
        ->assertJsonPath('skipped.0.reason', 'Minta AWB dulu di Current orders.');
});

it('accepts tiktok scan for audit without awb printed', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::query()->create([
        'shop_id' => 90003,
        'warehouse_id' => $warehouse->id,
        'shopee_location_id' => 'LOC-3',
        'shopee_warehouse_id' => 90003,
        'shopee_warehouse_name' => 'Shopee Map TikTok WH',
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'TT-AUDIT-1',
        'shop_ref' => 'cipher-1',
        'order_status' => 'AWAITING_COLLECTION',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->actingAs($user, 'sanctum')->postJson('/api/mobile/v1/omnichannel/awb-scan', [
        'warehouse_id' => $warehouse->id,
        'barcodes' => ['TT-AUDIT-1'],
    ])
        ->assertCreated()
        ->assertJsonCount(1, 'created');

    $order->refresh();
    expect($order->awb_scanned_at)->not->toBeNull();

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    expect($ops->resolveOpsBucketCodeForOrder($order))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);
});

it('resolves order by order_ref barcode', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::query()->create([
        'shop_id' => 90004,
        'warehouse_id' => $warehouse->id,
        'shopee_location_id' => 'LOC-4',
        'shopee_warehouse_id' => 90004,
        'shopee_warehouse_name' => 'Shopee Ref',
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'ORDERSN-55',
        'shop_ref' => '90004',
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $warehouse->id,
        'awb_document_requested_at' => now()->subHour(),
        'awb_printed_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->actingAs($user, 'sanctum')->postJson('/api/mobile/v1/omnichannel/awb-scan', [
        'warehouse_id' => $warehouse->id,
        'barcodes' => ['SP-ORDERSN-55'],
    ])
        ->assertCreated()
        ->assertJsonPath('created.0.order_ref', 'ORDERSN-55');
});

it('scans shopee by tracking after minta persist simulation', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::query()->create([
        'shop_id' => 90100,
        'warehouse_id' => $warehouse->id,
        'shopee_location_id' => 'LOC-PERSIST',
        'shopee_warehouse_id' => 90100,
        'shopee_warehouse_name' => 'Shopee Persist',
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => '241205PERSIST',
        'shop_ref' => '90100',
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $warehouse->id,
        'awb_document_requested_at' => now()->subHour(),
        'awb_printed_at' => now(),
        'tracking_number' => null,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    app(OmnichannelShopeeOrderTrackingPersist::class)->persistForShopChannel('shopee', [
        '241205PERSIST' => 'SPX-MINTA-PERSIST',
    ]);

    $this->actingAs($user, 'sanctum')->postJson('/api/mobile/v1/omnichannel/awb-scan', [
        'warehouse_id' => $warehouse->id,
        'barcodes' => ['SPX-MINTA-PERSIST'],
    ])
        ->assertCreated()
        ->assertJsonPath('created.0.order_ref', '241205PERSIST');

    $order->refresh();
    expect($order->awb_scanned_at)->not->toBeNull()
        ->and($order->tracking_number)->toBe('SPX-MINTA-PERSIST');
});

it('matches tracking_number case insensitively', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::query()->create([
        'shop_id' => 90101,
        'warehouse_id' => $warehouse->id,
        'shopee_location_id' => 'LOC-CI',
        'shopee_warehouse_id' => 90101,
        'shopee_warehouse_name' => 'Shopee CI',
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'CASE-INS-1',
        'shop_ref' => '90101',
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $warehouse->id,
        'awb_document_requested_at' => now(),
        'awb_printed_at' => now(),
        'tracking_number' => 'spx-mixed-case',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->actingAs($user, 'sanctum')->postJson('/api/mobile/v1/omnichannel/awb-scan', [
        'warehouse_id' => $warehouse->id,
        'barcodes' => ['SPX-MIXED-CASE'],
    ])
        ->assertCreated()
        ->assertJsonPath('created.0.order_ref', 'CASE-INS-1');
});

it('resolves shopee scan via bounded tracking fallback when db tracking empty', function () {
    config([
        'services.shopee_admin.partner_id' => '2053195',
        'services.shopee_admin.partner_key' => 'test-admin-partner-key',
        'services.shopee_admin.base_url' => 'https://partner.shopeemobile.com',
        'services.shopee_admin.primary_shop_id' => 90102,
    ]);

    Setting::query()->updateOrCreate(
        ['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG],
        [
            'group' => 'shopee_admin',
            'name' => 'Shopee Admin OAuth',
            'value' => [
                'shop_id' => 90102,
                'access_token' => 'access-scan-fallback',
                'refresh_token' => 'refresh-scan-fallback',
                'expires_at' => now()->addHours(2)->toIso8601String(),
            ],
        ]
    );

    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::query()->create([
        'shop_id' => 90102,
        'warehouse_id' => $warehouse->id,
        'shopee_location_id' => 'LOC-FB',
        'shopee_warehouse_id' => 90102,
        'shopee_warehouse_name' => 'Shopee Fallback',
    ]);

    $orderSn = '241205FALLBACK';
    $tracking = 'SPX-FALLBACK-99';

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'shop_ref' => '90102',
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $warehouse->id,
        'awb_document_requested_at' => now(),
        'awb_printed_at' => now(),
        'tracking_number' => null,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderSn,
                        'order_status' => 'READY_TO_SHIP',
                        'tracking_number' => '',
                        'package_list' => [],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_tracking_number*' => Http::response([
            'error' => '',
            'response' => ['tracking_number' => $tracking],
        ]),
    ]);

    $this->actingAs($user, 'sanctum')->postJson('/api/mobile/v1/omnichannel/awb-scan', [
        'warehouse_id' => $warehouse->id,
        'barcodes' => [$tracking],
    ])
        ->assertCreated()
        ->assertJsonPath('created.0.order_ref', $orderSn);

    $order = MarketplaceChannelOrder::query()
        ->where('order_ref', $orderSn)
        ->first();

    expect($order)->not->toBeNull()
        ->and($order->tracking_number)->toBe($tracking)
        ->and($order->awb_scanned_at)->not->toBeNull();
});

it('scans tiktok by tracking when persisted from minta mock', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::query()->create([
        'shop_id' => 90200,
        'warehouse_id' => $warehouse->id,
        'shopee_location_id' => 'LOC-TT-PERSIST',
        'shopee_warehouse_id' => 90200,
        'shopee_warehouse_name' => 'Map TikTok WH',
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => '579111222333',
        'shop_ref' => 'cipher-persist',
        'order_status' => 'AWAITING_COLLECTION',
        'aria_warehouse_id' => $warehouse->id,
        'awb_document_requested_at' => now()->subHour(),
        'tracking_number' => null,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    app(OmnichannelMarketplaceOrderTrackingPersist::class)->persistForShopChannel('tiktok', [
        '579111222333' => '004696767175',
    ]);

    $this->actingAs($user, 'sanctum')->postJson('/api/mobile/v1/omnichannel/awb-scan', [
        'warehouse_id' => $warehouse->id,
        'barcodes' => ['004696767175'],
    ])
        ->assertCreated()
        ->assertJsonPath('created.0.order_ref', '579111222333');

    $order->refresh();
    expect($order->awb_scanned_at)->not->toBeNull()
        ->and($order->tracking_number)->toBe('004696767175');
});

it('matches tracking with spaces and dashes normalized', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::query()->create([
        'shop_id' => 90201,
        'warehouse_id' => $warehouse->id,
        'shopee_location_id' => 'LOC-NORM',
        'shopee_warehouse_id' => 90201,
        'shopee_warehouse_name' => 'Shopee Norm',
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'NORM-TRACK-1',
        'shop_ref' => '90201',
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $warehouse->id,
        'awb_document_requested_at' => now(),
        'awb_printed_at' => now(),
        'tracking_number' => 'TG 3599-572608',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->actingAs($user, 'sanctum')->postJson('/api/mobile/v1/omnichannel/awb-scan', [
        'warehouse_id' => $warehouse->id,
        'barcodes' => ['TG3599572608'],
    ])
        ->assertCreated()
        ->assertJsonPath('created.0.order_ref', 'NORM-TRACK-1');
});

it('resolves tiktok scan via bounded tracking fallback when db tracking empty', function () {
    config([
        'tiktok_shop.driver' => 'live',
        'tiktok_shop.app_key' => 'test-app-key',
        'tiktok_shop.app_secret' => 'test-app-secret',
        'tiktok_shop.api_base_url' => 'https://open-api.tiktokglobalshop.com',
        'tiktok_shop.order_api_version' => '202507',
        'tiktok_shop.fulfillment_api_version' => '202309',
    ]);

    Setting::query()->updateOrCreate(
        ['slug' => TikTokShopOAuthService::OAUTH_SETTING_SLUG],
        [
            'group' => 'tiktok_shop',
            'name' => 'TikTok Shop OAuth',
            'value' => [
                'access_token' => 'access-scan-fallback',
                'refresh_token' => 'refresh-scan-fallback',
                'expires_at' => now()->addHours(2)->toIso8601String(),
            ],
        ]
    );

    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::query()->create([
        'shop_id' => 90202,
        'warehouse_id' => $warehouse->id,
        'shopee_location_id' => 'LOC-TT-FB',
        'shopee_warehouse_id' => 90202,
        'shopee_warehouse_name' => 'Map TikTok Fallback',
    ]);

    $orderId = '579222333444';
    $shopCipher = 'cipher-fallback-scan';
    $tracking = '004699991111';
    $packageId = 'PKG-SCAN-FB';

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => $orderId,
        'shop_ref' => $shopCipher,
        'order_status' => 'AWAITING_COLLECTION',
        'aria_warehouse_id' => $warehouse->id,
        'awb_document_requested_at' => now(),
        'tracking_number' => null,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    Http::fake(function (\Illuminate\Http\Client\Request $request) use ($orderId, $shopCipher, $packageId, $tracking) {
        $url = (string) $request->url();

        if (str_contains($url, '/order/202507/orders') && str_contains($url, $orderId)) {
            return Http::response([
                'code' => 0,
                'data' => [
                    'orders' => [[
                        'id' => $orderId,
                        'tracking_number' => '',
                        'packages' => [['id' => $packageId, 'tracking_number' => $tracking]],
                    ]],
                ],
            ]);
        }

        if (str_contains($url, '/packages/'.$packageId.'/shipping_documents')) {
            return Http::response([
                'code' => 0,
                'data' => ['doc_url' => '', 'tracking_number' => $tracking],
            ]);
        }

        return Http::response(['code' => 999, 'message' => 'unexpected '.$url], 400);
    });

    $this->actingAs($user, 'sanctum')->postJson('/api/mobile/v1/omnichannel/awb-scan', [
        'warehouse_id' => $warehouse->id,
        'barcodes' => [$tracking],
    ])
        ->assertCreated()
        ->assertJsonPath('created.0.order_ref', $orderId);

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderId)->first();
    expect($order)->not->toBeNull()
        ->and($order->tracking_number)->toBe($tracking)
        ->and($order->awb_scanned_at)->not->toBeNull();
});

it('scans shopee by tracking with minta awb only without aria print', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::query()->create([
        'shop_id' => 90150,
        'warehouse_id' => $warehouse->id,
        'shopee_location_id' => 'LOC-MINTA-ONLY',
        'shopee_warehouse_id' => 90150,
        'shopee_warehouse_name' => 'Shopee Minta Only',
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'MINTA-NO-PRINT',
        'shop_ref' => '90150',
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $warehouse->id,
        'awb_document_requested_at' => now()->subHour(),
        'awb_document_ready_at' => now(),
        'awb_printed_at' => null,
        'tracking_number' => 'SPX-MINTA-ONLY-1',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->actingAs($user, 'sanctum')->postJson('/api/mobile/v1/omnichannel/awb-scan', [
        'warehouse_id' => $warehouse->id,
        'barcodes' => ['SPX-MINTA-ONLY-1'],
    ])
        ->assertCreated()
        ->assertJsonPath('created.0.order_ref', 'MINTA-NO-PRINT');
});

it('scans tokopedia-on-tiktok channel row by tracking without aria awb print', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::query()->create([
        'shop_id' => 90300,
        'warehouse_id' => $warehouse->id,
        'shopee_location_id' => 'LOC-TP',
        'shopee_warehouse_id' => 90300,
        'shopee_warehouse_name' => 'Map Tokopedia WH',
    ]);

    $orderRef = '587580121926633456';
    $tracking = '004696767175';

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'commerce_platform' => 'TOKOPEDIA',
        'order_ref' => $orderRef,
        'shop_ref' => 'tokopedia-cipher',
        'order_status' => 'AWAITING_COLLECTION',
        'aria_warehouse_id' => $warehouse->id,
        'awb_document_ready_at' => now()->subHour(),
        'awb_printed_at' => null,
        'tracking_number' => null,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    app(OmnichannelMarketplaceOrderTrackingPersist::class)->persistForShopChannel('tiktok', [
        $orderRef => $tracking,
    ]);

    $this->actingAs($user, 'sanctum')->postJson('/api/mobile/v1/omnichannel/awb-scan', [
        'warehouse_id' => $warehouse->id,
        'barcodes' => [$tracking],
    ])
        ->assertCreated()
        ->assertJsonPath('created.0.order_ref', $orderRef);

    $order->refresh();
    expect($order->awb_scanned_at)->not->toBeNull()
        ->and($order->tracking_number)->toBe($tracking);
});

it('exposes scan_omnichannel_awb in mobile actions when omnichannel-orders is granted', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $response = $this->actingAs($user, 'sanctum')->getJson('/api/mobile/v1/me');

    $response->assertSuccessful();
    expect($response->json('mobile_actions'))->toContain('scan_omnichannel_awb');
});