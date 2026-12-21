<?php

use App\Models\MarketplaceChannelOrder;
use App\Models\Setting;
use App\Models\User;
use App\Services\PermissionGenerator;
use App\Services\TikTokShop\TikTokShopOAuthService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');

    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_document_requested_at')) {
        $this->artisan('migrate', [
            '--path' => 'database/migrations/2026_11_24_220000_add_awb_document_ready_columns_to_marketplace_channel_orders.php',
        ]);
    }
});

it('marks tiktok gojek awaiting shipment ready when platform never returns doc_url', function () {
    config([
        'tiktok_shop.driver' => 'live',
        'tiktok_shop.app_key' => 'test-app-key',
        'tiktok_shop.app_secret' => 'test-app-secret',
        'tiktok_shop.shop_cipher' => 'test-shop-cipher',
        'tiktok_shop.api_base_url' => 'https://open-api.tiktokglobalshop.com',
        'tiktok_shop.order_api_version' => '202507',
        'tiktok_shop.fulfillment_api_version' => '202309',
        'tiktok_shop.awb_document_poll_seconds' => 1,
        'tiktok_shop.awb_fallback_integrated_label' => true,
    ]);

    Setting::query()->updateOrCreate(
        ['slug' => TikTokShopOAuthService::OAUTH_SETTING_SLUG],
        [
            'group' => 'tiktok_shop',
            'name' => 'TikTok Shop OAuth',
            'value' => [
                'access_token' => 'live-access-token',
                'refresh_token' => 'refresh-token',
                'expires_at' => now()->addHours(2)->toIso8601String(),
            ],
        ]
    );

    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $orderId = '587641397936358981';
    $packageId = 'PKG-GOJEK-INSTANT';

    MarketplaceChannelOrder::query()->create([
        'channel' => 'tiktok',
        'order_ref' => $orderId,
        'shop_ref' => 'test-shop-cipher',
        'order_status' => 'AWAITING_SHIPMENT',
        'shipping_agent' => 'GoSend Instant',
        'tracking_number' => 'GK-1-901983289',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    Http::fake(function (\Illuminate\Http\Client\Request $request) use ($orderId, $packageId) {
        $url = (string) $request->url();

        if (str_contains($url, '/order/202507/orders')) {
            return Http::response([
                'code' => 0,
                'data' => [
                    'orders' => [
                        [
                            'id' => $orderId,
                            'order_status' => 'AWAITING_SHIPMENT',
                            'tracking_number' => 'GK-1-901983289',
                            'packages' => [['id' => $packageId]],
                            'line_items' => [
                                [
                                    'package_id' => $packageId,
                                    'product_name' => 'Test SKU',
                                    'seller_sku' => 'SKU-1',
                                    'quantity' => 1,
                                ],
                            ],
                        ],
                    ],
                ],
            ]);
        }

        if (str_contains($url, '/packages/'.$packageId.'/shipping_documents')) {
            return Http::response(['code' => 0, 'data' => ['doc_url' => '']]);
        }

        if (str_contains($url, '/packages/'.$packageId.'/ship') && $request->method() === 'POST') {
            return Http::response(['code' => 0, 'data' => []]);
        }

        return Http::response(['code' => 999, 'message' => 'unexpected '.$url], 400);
    });

    $this->actingAs($user)
        ->post(route('omnichannel.orders.shipping-documents.request'), [
            'rows' => [
                ['channel' => 'tiktok', 'order_ref' => $orderId, 'shop_ref' => 'test-shop-cipher'],
            ],
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderId)->first();
    expect($order->awb_document_ready_at)->not->toBeNull()
        ->and($order->awb_document_requested_at)->not->toBeNull();
});

it('does not leave menunggu label when minta awb fails before prepare completes', function () {
    config([
        'tiktok_shop.driver' => 'live',
        'tiktok_shop.app_key' => 'test-app-key',
        'tiktok_shop.app_secret' => 'test-app-secret',
        'tiktok_shop.shop_cipher' => 'test-shop-cipher',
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
                'access_token' => 'live-access-token',
                'refresh_token' => 'refresh-token',
                'expires_at' => now()->addHours(2)->toIso8601String(),
            ],
        ]
    );

    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $orderId = '587641397936358982';
    MarketplaceChannelOrder::query()->create([
        'channel' => 'tiktok',
        'order_ref' => $orderId,
        'shop_ref' => 'test-shop-cipher',
        'order_status' => 'AWAITING_COLLECTION',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    Http::fake(function (\Illuminate\Http\Client\Request $request) {
        $url = (string) $request->url();

        if (str_contains($url, '/order/202507/orders')) {
            return Http::response([
                'code' => 0,
                'data' => [
                    'orders' => [
                        [
                            'id' => '587641397936358982',
                            'order_status' => 'AWAITING_COLLECTION',
                            'packages' => [],
                        ],
                    ],
                ],
            ]);
        }

        return Http::response(['code' => 1, 'message' => 'hard fail'], 400);
    });

    $this->actingAs($user)
        ->post(route('omnichannel.orders.shipping-documents.request'), [
            'rows' => [
                ['channel' => 'tiktok', 'order_ref' => $orderId, 'shop_ref' => 'test-shop-cipher'],
            ],
        ])
        ->assertRedirect()
        ->assertSessionHas('error');

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderId)->first();
    expect($order->awb_document_requested_at)->toBeNull()
        ->and($order->awb_document_ready_at)->toBeNull();
});

it('renders minta awb toolbar with client-side reset hooks on fresh page load', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => '587641397936358981',
        'order_status' => 'AWAITING_SHIPMENT',
        'tracking_number' => 'GK-1-901983289',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', ['view' => 'orders']))
        ->assertSuccessful()
        ->assertSee('resetAwbToolbarBusy', false)
        ->assertSee('data-testid="omnichannel-awb-request-button"', false)
        ->assertSee("awbRequesting ? 'Memproses…' : 'Minta AWB'", false);
});