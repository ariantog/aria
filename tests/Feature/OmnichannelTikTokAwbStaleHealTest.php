<?php

use App\Models\MarketplaceChannelOrder;
use App\Models\Setting;
use App\Models\User;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\OmnichannelTikTokAwbStaleHeal;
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

it('clears awb requested when tiktok minta awb prepare fails', function () {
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

    $orderId = '587448129058866299';
    MarketplaceChannelOrder::query()->create([
        'channel' => 'tiktok',
        'order_ref' => $orderId,
        'shop_ref' => 'test-shop-cipher',
        'order_status' => 'AWAITING_COLLECTION',
        'tracking_number' => 'JY2442768540',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    $packageId = 'PKG-FAIL-MINTA';
    Http::fake(function (\Illuminate\Http\Client\Request $request) use ($orderId, $packageId) {
        $url = (string) $request->url();

        if (str_contains($url, '/order/202507/orders')) {
            return Http::response([
                'code' => 0,
                'data' => [
                    'orders' => [
                        [
                            'id' => $orderId,
                            'order_status' => 'AWAITING_COLLECTION',
                            'packages' => [['id' => $packageId]],
                        ],
                    ],
                ],
            ]);
        }

        if (str_contains($url, '/packages/'.$packageId.'/shipping_documents')) {
            return Http::response(['code' => 0, 'data' => ['doc_url' => '']]);
        }

        if (str_contains($url, '/packages/'.$packageId.'/ship') && $request->method() === 'POST') {
            return Http::response([
                'code' => 1,
                'message' => 'Arrange shipment failed, If multiple retry have failed, please contact the platform for assistance',
            ], 400);
        }

        return Http::response(['code' => 999, 'message' => 'unexpected '.$url], 400);
    });

    $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents.request'), [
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

it('heals awaiting collection with tracking into awb ready', function () {
    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => '587448129058866288',
        'order_status' => 'AWAITING_COLLECTION',
        'tracking_number' => 'JY2442768540',
        'awb_document_requested_at' => now()->subDays(5),
        'awb_document_ready_at' => null,
        'last_event_at' => now()->subDays(5),
        'first_received_at' => now()->subDays(6),
    ]);

    $healed = app(OmnichannelTikTokAwbStaleHeal::class)->healOrder($order);

    expect($healed)->toBeTrue();

    $order->refresh();
    expect($order->awb_document_ready_at)->not->toBeNull()
        ->and($order->awb_document_requested_at)->not->toBeNull();

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    expect($ops->resolveOpsBucketCodeForOrder($order))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_NEED_AWB_PRINT);
});

it('heal artisan command marks ready for stale menunggu rows', function () {
    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'HEAL-CMD-1',
        'order_status' => 'AWAITING_COLLECTION',
        'tracking_number' => 'RESI12345',
        'awb_document_requested_at' => now()->subDay(),
        'awb_document_ready_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(2),
    ]);

    $this->artisan('omnichannel:heal-tiktok-awb-stale', ['--order-ref' => 'HEAL-CMD-1'])
        ->assertSuccessful();

    expect($order->fresh()->awb_document_ready_at)->not->toBeNull();
});

it('persists in transit status from tiktok detail enrich', function () {
    config([
        'tiktok_shop.driver' => 'live',
        'tiktok_shop.app_key' => 'test-app-key',
        'tiktok_shop.app_secret' => 'test-app-secret',
        'tiktok_shop.shop_cipher' => 'test-shop-cipher',
        'tiktok_shop.api_base_url' => 'https://open-api.tiktokglobalshop.com',
        'tiktok_shop.order_api_version' => '202507',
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

    $orderRef = 'STATUS-ENRICH-1';

    Http::fake(function (\Illuminate\Http\Client\Request $request) use ($orderRef) {
        if (str_contains((string) $request->url(), '/order/202507/orders')) {
            return Http::response([
                'code' => 0,
                'data' => [
                    'orders' => [
                        [
                            'id' => $orderRef,
                            'order_status' => 'IN_TRANSIT',
                            'tracking_number' => 'TRACK-1',
                        ],
                    ],
                ],
            ]);
        }

        return Http::response(['code' => 0, 'data' => []]);
    });

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => $orderRef,
        'shop_ref' => 'test-shop-cipher',
        'order_status' => 'AWAITING_COLLECTION',
        'tracking_number' => 'TRACK-1',
        'awb_document_ready_at' => now(),
        'last_event_at' => now()->subDay(),
        'first_received_at' => now()->subDays(2),
    ]);

    app(\App\Services\Marketplace\MarketplaceChannelOrderDetailEnricher::class)
        ->enrichOrder($order, forceRefresh: true);

    $order->refresh();
    expect(strtoupper((string) $order->order_status))->toBe('IN_TRANSIT');
});