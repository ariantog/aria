<?php

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWarehouseSync;
use App\Models\MarketplaceWebhookEvent;
use App\Models\Omnichannel;
use App\Models\Shopeesync;
use App\Models\TiktokShopSync;
use App\Models\User;
use App\Services\Marketplace\OmnichannelSettingStore;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
});

it('renders sidebar omnichannel group with child links for superadmin', function () {
    $admin = User::factory()->create();
    expect($admin->is_superadmin)->toBeTrue();

    $webhooksUrl = route('omnichannel.orders.index', ['view' => 'events']);
    $currentOrdersUrl = route('omnichannel.orders.index', ['view' => 'orders']);

    $this->actingAs($admin)
        ->get(route('omnichannel.orders.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-orders-page"', false)
        ->assertSee('data-testid="omnichannel-orders-pill-bar"', false)
        ->assertDontSee('data-testid="omnichannel-events-current-orders-callout"', false)
        ->assertSee('data-testid="omnichannel-orders-filters"', false)
        ->assertSee('data-testid="toggle-omnichannel-orders-filters"', false)
        ->assertSee('Filters', false)
        ->assertSee("showFilters ? 'Hide' : 'Show'", false)
        ->assertSee(route('omnichannel.orders.index', ['view' => 'orders']), false)
        ->assertSee($webhooksUrl, false)
        ->assertSee($currentOrdersUrl, false)
        ->assertSeeInOrder(['Current orders', 'Webhooks'], false)
        ->assertSee('Current orders', false)
        ->assertSee('Webhooks', false)
        ->assertDontSee('Webhook Inbox', false)
        ->assertSee(route('omnichannel.index'), false)
        ->assertSee(route('omnichannel.settings.index'), false);
});

it('does not show events callout on current orders view', function () {
    $admin = User::factory()->create();

    $this->actingAs($admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders']))
        ->assertOk()
        ->assertDontSee('data-testid="omnichannel-events-current-orders-callout"', false);
});

it('forbids omnichannel orders without permission', function () {
    $user = User::factory()->create(['id' => 50]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');

    $this->actingAs($user)
        ->get(route('omnichannel.orders.index'))
        ->assertForbidden();
});

it('shows mapped gudang in aria warehouse column on current orders', function () {
    $admin = User::factory()->create();
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Gudang Demo']);

    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 100,
        'shopee_location_id' => 'LOC-A',
        'shopee_warehouse_id' => 1,
        'shopee_warehouse_name' => 'Pickup A',
    ]);

    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 200,
        'shopee_location_id' => 'LOC-B',
        'shopee_warehouse_id' => 2,
        'shopee_warehouse_name' => 'Pickup B',
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'GUDANG-SN-1',
        'shop_ref' => '100',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'commerce_platform' => 'TOKOPEDIA',
        'order_ref' => 'GUDANG-TOKO-1',
        'shop_ref' => 'unmapped-shop',
        'order_status' => 'AWAITING_SHIPMENT',
        'last_event_at' => now(),
        'first_received_at' => now()->subMinutes(10),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => 'tiktok',
        'idempotency_key' => 'tiktok:unmapped-shop:1:GUDANG-TOKO-1:1',
        'event_type' => '1',
        'shop_ref' => 'unmapped-shop',
        'order_ref' => 'GUDANG-TOKO-1',
        'order_status' => 'AWAITING_SHIPMENT',
        'signature_ok' => true,
        'payload' => [],
        'received_at' => now(),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => 'shopee',
        'idempotency_key' => 'shopee:200:3:OTHER:1',
        'event_type' => '3',
        'shop_ref' => '200',
        'order_ref' => 'OTHER',
        'order_status' => 'PROCESSED',
        'signature_ok' => true,
        'payload' => [],
        'received_at' => now(),
    ]);

    $this->actingAs($admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders']))
        ->assertOk()
        ->assertSee('Gudang Demo', false)
        ->assertSee('Tokopedia', false)
        ->assertSee('Not mapped', false)
        ->assertSee('unmapped-shop', false)
        ->assertSee('>Shop</th>', false)
        ->assertSee('>Aria warehouse</th>', false)
        ->assertDontSee('>Platform WH</th>', false);
});

it('resolves tiktok gudang on orders list from last webhook payload and matrix', function () {
    $admin = User::factory()->create();
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Matrix CITOS']);
    $shopRef = '7495540735365777507';
    $platformWhId = '7392489215199020821';

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => $platformWhId,
        'platform_location_id' => '',
        'platform_warehouse_name' => 'TTS Hub CITOS',
        'warehouse_id' => $warehouse->id,
    ]);

    $event = MarketplaceWebhookEvent::query()->create([
        'channel' => 'tiktok',
        'idempotency_key' => 'tiktok:'.$shopRef.':1:TIKTOK-WH-LIST-1:1',
        'event_type' => '1',
        'shop_ref' => $shopRef,
        'order_ref' => 'TIKTOK-WH-LIST-1',
        'order_status' => 'AWAITING_SHIPMENT',
        'signature_ok' => true,
        'payload' => [
            'data' => [
                'warehouse_id' => $platformWhId,
            ],
        ],
        'received_at' => now(),
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'TIKTOK-WH-LIST-1',
        'shop_ref' => $shopRef,
        'order_status' => 'AWAITING_SHIPMENT',
        'last_event_at' => now(),
        'first_received_at' => now()->subMinutes(5),
        'last_webhook_event_id' => $event->id,
    ]);

    $this->actingAs($admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'order_ref' => 'TIKTOK-WH-LIST-1']))
        ->assertOk()
        ->assertSee('Matrix CITOS', false)
        ->assertSee('TTS Hub CITOS', false)
        ->assertSee('data-testid="omnichannel-order-gudang-'.$order->id.'"', false);
});

it('shows shop ref in shop column not aria warehouse on current orders', function () {
    $admin = User::factory()->create();
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Only In Aria Col']);

    TiktokShopSync::create([
        'shop_ref' => '7495540735365777507',
        'shop_cipher' => 'cipher',
        'shop_name' => 'TTS',
        'warehouse_id' => $warehouse->id,
    ]);

    TiktokShopSync::create([
        'shop_ref' => '7495540735365777508',
        'shop_cipher' => 'cipher-2',
        'shop_name' => 'TTS Two',
        'warehouse_id' => $warehouse->id,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'SHOP-COL-1',
        'shop_ref' => '7495540735365777507',
        'order_status' => 'AWAITING_SHIPMENT',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->actingAs($admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'order_ref' => 'SHOP-COL-1']))
        ->assertOk()
        ->assertSee('Only In Aria Col', false)
        ->assertSee('data-testid="omnichannel-order-shop-ref-'.$order->id.'"', false)
        ->assertSeeInOrder([
            'data-testid="omnichannel-order-shop-ref-'.$order->id.'"',
            '7495540735365777507',
            'data-testid="omnichannel-order-gudang-'.$order->id.'"',
            'Only In Aria Col',
        ], false);
});

it('hides shop column and shop filter on current orders when only one shop ref exists', function () {
    $admin = User::factory()->create();
    $warehouse = Addrbook::factory()->warehouse()->create();

    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 100,
        'shopee_location_id' => 'LOC',
        'shopee_warehouse_id' => 1,
        'shopee_warehouse_name' => 'WH',
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'SINGLE-SHOP-1',
        'shop_ref' => '100',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => 'shopee',
        'idempotency_key' => 'shopee:100:3:SINGLE-SHOP-1:1',
        'event_type' => '3',
        'shop_ref' => '100',
        'order_ref' => 'SINGLE-SHOP-1',
        'order_status' => 'PROCESSED',
        'signature_ok' => true,
        'payload' => [],
        'received_at' => now(),
    ]);

    $this->actingAs($admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'ops_bucket' => 'unprocessed']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-orders-table"', false)
        ->assertDontSee('data-testid="omnichannel-order-shop-ref-', false)
        ->assertDontSee('data-testid="omnichannel-filter-shop-ref"', false);
});

it('renders orders list without calling shopee admin api', function () {
    $admin = User::factory()->create();
    $mock = Mockery::mock(ShopeeAdminOpenApiService::class);
    $mock->shouldNotReceive('buildAuthorizeUrl');
    $mock->shouldNotReceive('getOrderDetail');
    $this->instance(ShopeeAdminOpenApiService::class, $mock);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'LIST-SN-1',
        'shop_ref' => '100',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
    ]);

    $this->actingAs($admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders']))
        ->assertOk()
        ->assertSee('LIST-SN-1', false)
        ->assertSee('data-testid="omnichannel-orders-table"', false);
});

it('returns order detail json from stored data only', function () {
    $admin = User::factory()->create();

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'DETAIL-SN-9',
        'shop_ref' => '200',
        'order_status' => 'SHIPPED',
        'last_event_at' => now(),
        'first_received_at' => now()->subMinutes(5),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => 'shopee',
        'idempotency_key' => 'shopee:200:3:DETAIL-SN-9:1',
        'event_type' => '3',
        'shop_ref' => '200',
        'order_ref' => 'DETAIL-SN-9',
        'order_status' => 'SHIPPED',
        'signature_ok' => true,
        'payload' => ['code' => 3],
        'received_at' => now(),
    ]);

    $this->actingAs($admin)
        ->getJson(route('omnichannel.orders.show', ['channel' => 'shopee', 'orderRef' => 'DETAIL-SN-9']))
        ->assertOk()
        ->assertJsonPath('order_ref', 'DETAIL-SN-9')
        ->assertJsonCount(1, 'webhook_events');
});

it('enriches tiktok order detail with commerce_platform when driver is mock', function () {
    config(['tiktok_shop.driver' => 'mock']);

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'TOKO-ENRICH-1',
        'shop_ref' => 'shop-x',
        'order_status' => 'UNPAID',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $admin = User::factory()->create();

    $this->actingAs($admin)
        ->getJson(route('omnichannel.orders.show', ['channel' => 'tiktok', 'orderRef' => 'TOKO-ENRICH-1']))
        ->assertOk()
        ->assertJsonPath('commerce_platform', 'TOKOPEDIA');

    expect(MarketplaceChannelOrder::query()->where('order_ref', 'TOKO-ENRICH-1')->value('commerce_platform'))
        ->toBe('TOKOPEDIA');
});

it('loads tiktok line summary from mock get order detail on orders expand', function () {
    config([
        'tiktok_shop.driver' => 'mock',
        'tiktok_shop.enrich_commerce_platform' => false,
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'ONORDER-DETAIL-1',
        'shop_ref' => '7495540735365777507',
        'order_status' => 'AWAITING_SHIPMENT',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $admin = User::factory()->create();

    $this->actingAs($admin)
        ->getJson(route('omnichannel.orders.show', ['channel' => 'tiktok', 'orderRef' => 'ONORDER-DETAIL-1']))
        ->assertOk()
        ->assertJsonPath('api_detail_loaded', true)
        ->assertJsonPath('line_summary.0.sku', 'SKU-TTS-ON-1')
        ->assertJsonPath('line_summary.0.qty', 2)
        ->assertJsonPath('channel_order.status', 'AWAITING_SHIPMENT');

    $this->actingAs($admin)
        ->get(route('omnichannel.orders.show', ['channel' => 'tiktok', 'orderRef' => 'ONORDER-DETAIL-1']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-tiktok-line-table"', false)
        ->assertSee('SKU-TTS-ON-1', false)
        ->assertSee('data-testid="omnichannel-webhook-log"', false);
});

it('renders tiktok channel order detail page with webhook log', function () {
    config(['tiktok_shop.driver' => 'mock', 'tiktok_shop.enrich_commerce_platform' => false]);

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'TIKTOK-PAGE-1',
        'shop_ref' => 'shop-1',
        'order_status' => 'UNPAID',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => 'tiktok',
        'idempotency_key' => 'tiktok:tiktok-page-1',
        'event_type' => '1',
        'order_ref' => 'TIKTOK-PAGE-1',
        'order_status' => 'UNPAID',
        'signature_ok' => true,
        'payload' => ['type' => 1],
        'received_at' => now(),
    ]);

    $admin = User::factory()->create();

    $this->actingAs($admin)
        ->get(route('omnichannel.tiktok.show', 'TIKTOK-PAGE-1'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-webhook-log"', false)
        ->assertSee('Order status', false);
});

it('reports tiktok api_error when live credentials are missing', function () {
    config([
        'tiktok_shop.driver' => 'live',
        'tiktok_shop.app_key' => '',
        'tiktok_shop.enrich_commerce_platform' => false,
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'LIVE-MISSING-CRED',
        'shop_ref' => 'shop-y',
        'order_status' => 'UNPAID',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $admin = User::factory()->create();

    $this->actingAs($admin)
        ->getJson(route('omnichannel.orders.show', ['channel' => 'tiktok', 'orderRef' => 'LIVE-MISSING-CRED']))
        ->assertOk()
        ->assertJsonPath('api_detail_loaded', false)
        ->assertJson(fn ($json) => $json->where('api_error', fn ($msg) => is_string($msg) && $msg !== '')->etc());
});

it('forbids omnichannel settings without permission', function () {
    $user = User::factory()->create(['id' => 51]);
    Permission::findOrCreate(Omnichannel::getPermissions()['settings'], 'web');

    $this->actingAs($user)
        ->get(route('omnichannel.settings.index'))
        ->assertForbidden();
});

it('saves shopee low stock threshold with settings-edit permission', function () {
    $user = User::factory()->create(['id' => 52]);
    $user->givePermissionTo([
        Omnichannel::getPermissions()['settings'],
        Omnichannel::getPermissions()['settings-edit'],
    ]);

    $this->actingAs($user)
        ->post(route('omnichannel.settings.low-stock.update'), [
            'shopee_low_stock_threshold' => 12,
        ])
        ->assertRedirect(route('omnichannel.settings.index', ['tab' => 'low-stock']));

    $store = app(OmnichannelSettingStore::class);
    expect($store->getInt(OmnichannelSettingStore::KEY_SHOPEE_LOW_STOCK_THRESHOLD))->toBe(12);
});

it('omnichannel warehouse settings tab has no jubelio map sections', function () {
    $user = User::factory()->create(['id' => 57]);
    $user->givePermissionTo(Omnichannel::getPermissions()['settings']);

    $this->actingAs($user)
        ->get(route('omnichannel.settings.index', ['tab' => 'warehouse']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-settings-warehouse"', false)
        ->assertSee('Shopee warehouse map', false)
        ->assertSee('TikTok Shop / Tokopedia (Partner)', false)
        ->assertDontSee('Jubelio warehouse map', false)
        ->assertDontSee('data-testid="omnichannel-settings-tokopedia"', false)
        ->assertDontSee('via Jubelio', false);
});

it('saves flexi staging warehouse with settings-edit permission', function () {
    $user = User::factory()->create(['id' => 54]);
    $user->givePermissionTo([
        Omnichannel::getPermissions()['settings'],
        Omnichannel::getPermissions()['settings-edit'],
    ]);
    $warehouse = \App\Models\Addrbook::factory()->warehouse()->create(['name' => 'FLEXI Staging Save Test']);

    $this->actingAs($user)
        ->post(route('omnichannel.settings.flexi-staging.update'), [
            'flexi_staging_warehouse_id' => $warehouse->id,
        ])
        ->assertRedirect(route('omnichannel.settings.index', ['tab' => 'warehouse']));

    $store = app(OmnichannelSettingStore::class);
    expect($store->getInt(OmnichannelSettingStore::KEY_FLEXI_STAGING_WAREHOUSE_ID))->toBe($warehouse->id);
});

it('shows shipped-only post sell gate note on fulfillment settings tab', function () {
    $user = User::factory()->create(['id' => 56]);
    $user->givePermissionTo(Omnichannel::getPermissions()['settings']);

    $this->actingAs($user)
        ->get(route('omnichannel.settings.index', ['tab' => 'fulfillment']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-post-sell-gate-shipped-only"', false)
        ->assertSee('data-testid="omnichannel-settings-on-order-listing-sync"', false)
        ->assertSee('data-testid="omnichannel-settings-on-order-listing-sync-pickup-realign-block"', false)
        ->assertSee('data-testid="omnichannel-settings-on-order-listing-sync-pickup-realign-toggle"', false)
        ->assertSee('on_order_cross_channel_listing_sync_shopee_pickup_realign', false)
        ->assertSee('data-testid="omnichannel-settings-flexi-staging-move-post-sync"', false)
        ->assertSee('platform reports shipped', false)
        ->assertDontSee('data-testid="omnichannel-jubelio-queue-cutover"', false)
        ->assertDontSee('AWB printed (Aria)', false)
        ->assertDontSee('Simpan gate', false);
});

it('forbids low stock save without settings-edit permission', function () {
    $user = User::factory()->create(['id' => 53]);
    $user->givePermissionTo(Omnichannel::getPermissions()['settings']);

    $this->actingAs($user)
        ->post(route('omnichannel.settings.low-stock.update'), [
            'shopee_low_stock_threshold' => 5,
        ])
        ->assertForbidden();
});
