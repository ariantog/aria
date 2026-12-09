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