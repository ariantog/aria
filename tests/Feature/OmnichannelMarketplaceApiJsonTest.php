<?php

use App\Models\MarketplaceOrderShadow;
use App\Models\Omnichannel;
use App\Models\Setting;
use App\Models\User;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    Permission::firstOrCreate(['name' => Omnichannel::getPermissions()['orders'], 'guard_name' => 'web']);

    config([
        'marketplace.webhook.unified_storage' => true,
        'tiktok_shop.driver' => 'mock',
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

it('returns shopee api json structure when get_order_detail is mocked', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderRef = 'SHOPEE-API-JSON-1';
    $shopRef = '76610113';

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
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
                        'shipping_carrier' => 'J&T Express',
                    ],
                ],
            ],
        ]),
    ]);

    $json = $this->actingAs($user)
        ->getJson(route('omnichannel.shopee.api-json', ['ordersn' => $orderRef]))
        ->assertOk()
        ->json();

    expect($json)->toHaveKeys(['ok', 'fetched_at', 'source', 'body'])
        ->and($json['ok'])->toBeTrue()
        ->and($json['source'])->toBe('get_order_detail')
        ->and($json['body']['response']['order_list'][0]['shipping_carrier'])->toBe('J&T Express');
});

it('persists shopee shadow line summary on force refresh api json post', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderRef = 'SHOPEE-API-JSON-PERSIST';
    $shopRef = '76610113';

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'shop_id' => (int) $shopRef,
        'last_push_code' => 3,
        'channel_payload' => [
            'response' => [
                'order_list' => [['order_sn' => $orderRef, 'order_status' => 'PROCESSED']],
            ],
        ],
        'last_event_at' => now(),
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
                        'item_list' => [[
                            'item_sku' => 'PERSIST-SHOPEE-SKU',
                            'model_quantity_purchased' => 2,
                            'model_discounted_price' => 10000,
                        ]],
                    ],
                ],
            ],
        ]),
    ]);

    $this->actingAs($user)
        ->postJson(route('omnichannel.shopee.api-json', ['ordersn' => $orderRef]))
        ->assertOk();

    $shadow = MarketplaceOrderShadow::query()
        ->where('external_order_sn', $orderRef)
        ->first();

    expect($shadow)->not->toBeNull()
        ->and($shadow->line_summary['lines'] ?? [])->toHaveCount(1)
        ->and($shadow->line_summary['lines'][0]['sku'] ?? null)->toBe('PERSIST-SHOPEE-SKU');
});

it('returns tiktok api json structure when getOrderDetail is mocked', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderRef = 'TIKTOK-API-JSON-1';

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => $orderRef,
        'shop_ref' => 'shop-mock-1',
        'order_status' => 'AWAITING_SHIPMENT',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $json = $this->actingAs($user)
        ->getJson(route('omnichannel.tiktok.api-json', ['orderRef' => $orderRef]))
        ->assertOk()
        ->json();

    expect($json)->toHaveKeys(['ok', 'fetched_at', 'source', 'body'])
        ->and($json['source'])->toBe('getOrderDetail');
});

it('denies shopee api json without omnichannel orders permission', function () {
    $orderRef = 'SHOPEE-API-JSON-403';

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'shop_id' => 76610113,
        'last_push_code' => 3,
        'last_event_at' => now(),
    ]);

    $user = User::factory()->create(['id' => 99]);

    $this->actingAs($user)
        ->getJson(route('omnichannel.shopee.api-json', ['ordersn' => $orderRef]))
        ->assertForbidden();
});

it('denies tiktok api json without omnichannel orders permission', function () {
    $orderRef = 'TIKTOK-API-JSON-403';
    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => $orderRef,
        'shop_ref' => 'shop-1',
        'order_status' => 'AWAITING_SHIPMENT',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $user = User::factory()->create(['id' => 100]);

    $this->actingAs($user)
        ->getJson(route('omnichannel.tiktok.api-json', ['orderRef' => $orderRef]))
        ->assertForbidden();
});

it('returns shopee shipping parameter json for superadmin with pickup preview', function () {
    $superadmin = User::factory()->create(['id' => 1]);
    $superadmin->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderRef = 'SHOPEE-SHIP-PARAM-1';
    $shopRef = '76610113';

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_parameter*' => Http::response([
            'error' => '',
            'response' => [
                'info_needed' => [
                    'pickup' => ['address_id', 'pickup_time_id'],
                ],
                'pickup' => [
                    'address_list' => [
                        [
                            'address_id' => 987654,
                            'address' => 'Test pickup addr',
                            'time_slot_list' => [
                                ['pickup_time_id' => 'slot-1'],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $json = $this->actingAs($superadmin)
        ->getJson(route('omnichannel.shopee.shipping-parameter-json', ['ordersn' => $orderRef]))
        ->assertOk()
        ->json();

    expect($json['ok'])->toBeTrue()
        ->and($json['source'])->toBe('get_shipping_parameter')
        ->and($json['query'])->toBe(['order_sn' => $orderRef])
        ->and($json['aria_ship_order_preview']['pickup']['address_id'])->toBe(987654)
        ->and($json['aria_ship_order_preview']['pickup']['pickup_time_id'])->toBe('slot-1');

    $order = \App\Models\MarketplaceChannelOrder::query()
        ->where('channel', 'shopee')
        ->where('order_ref', $orderRef)
        ->first();
    $entry = app(\App\Services\Marketplace\ShopeeShippingParameterSnapshot::class)->entryForPackage(
        $order?->shopee_shipping_parameter_snapshot,
        null,
    );
    expect($entry)->not->toBeNull()
        ->and($entry['captured_via'])->toBe('order_detail_api')
        ->and($entry['aria_ship_order_body']['pickup']['address_id'])->toBe(987654);
});

it('denies shopee shipping parameter json for non-superadmin', function () {
    $user = User::factory()->create(['id' => 50]);
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderRef = 'SHOPEE-SHIP-PARAM-403';

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => '76610113',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->actingAs($user)
        ->getJson(route('omnichannel.shopee.shipping-parameter-json', ['ordersn' => $orderRef]))
        ->assertForbidden();
});

it('renders shopee shipping parameter panel only for superadmin on detail page', function () {
    $orderRef = 'SHOPEE-SHIP-PARAM-PANEL';

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => '76610113',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'shop_id' => 76610113,
        'last_push_code' => 3,
        'last_event_at' => now(),
    ]);

    $regular = User::factory()->create(['id' => 51]);
    $regular->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $this->actingAs($regular)
        ->get(route('omnichannel.shopee.show', ['ordersn' => $orderRef]))
        ->assertOk()
        ->assertDontSee('data-testid="omnichannel-shopee-shipping-parameter-load"', false);

    $superadmin = User::factory()->create(['id' => 1]);
    $superadmin->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $this->actingAs($superadmin)
        ->get(route('omnichannel.shopee.show', ['ordersn' => $orderRef]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-shopee-shipping-parameter-load"', false)
        ->assertSee('Lihat parameter pengiriman', false);
});

it('renders marketplace api json panel on shopee detail page', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderRef = 'SHOPEE-API-JSON-PANEL';

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => '76610113',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'shop_id' => 76610113,
        'last_push_code' => 3,
        'last_event_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('omnichannel.shopee.show', ['ordersn' => $orderRef]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-marketplace-api-json-load"', false)
        ->assertSee('Muat JSON marketplace');
});