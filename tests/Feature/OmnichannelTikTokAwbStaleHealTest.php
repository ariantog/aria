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

    if (! Schema::hasColumn('marketplace_channel_orders', 'ops_bucket_code')) {
        $this->artisan('migrate', [
            '--path' => 'database/migrations/2026_12_03_140000_add_ops_bucket_and_kpi_flags_to_marketplace_channel_orders.php',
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

it('unduh awb selection auto heals stale tiktok menunggu rows', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    config(['tiktok_shop.driver' => 'mock', 'tiktok_shop.shop_cipher' => 'MOCK_TTS_SHOP_CIPHER']);

    $orderId = 'TT-UNDUH-HEAL-STALE';

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => $orderId,
        'shop_ref' => 'MOCK_TTS_SHOP_CIPHER',
        'order_status' => 'AWAITING_COLLECTION',
        'tracking_number' => 'JY-HEAL-UNDUH',
        'awb_document_requested_at' => now()->subDay(),
        'awb_document_ready_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(2),
    ]);

    Http::fake([
        'https://mock.tiktok.local/*' => Http::response('%PDF-1.4 mock-tiktok-label', 200, ['Content-Type' => 'application/pdf']),
    ]);

    $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'tiktok', 'order_ref' => $orderId, 'shop_ref' => 'MOCK_TTS_SHOP_CIPHER'],
        ],
    ])->assertOk();

    expect(MarketplaceChannelOrder::query()->where('order_ref', $orderId)->value('awb_document_ready_at'))
        ->not->toBeNull();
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
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED);
});

it('heal artisan command marks ready for stale menunggu rows', function () {
    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'HEAL-CMD-1',
        'order_status' => 'AWAITING_COLLECTION',
        'tracking_number' => 'RESI12345',
        'awb_document_requested_at' => now()->subDay(),
        'awb_document_ready_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(2),
    ]);

    $this->artisan('omnichannel:heal-tiktok-awb-stale', [
        '--order-ref' => 'HEAL-CMD-1',
        '--no-enrich' => true,
    ])->assertSuccessful();

    expect(MarketplaceChannelOrder::query()->where('order_ref', 'HEAL-CMD-1')->value('awb_document_ready_at'))
        ->not->toBeNull();
});

it('heal artisan command by order ref heals in transit without requested at', function () {
    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'HEAL-IN-TRANSIT-1',
        'order_status' => 'IN_TRANSIT',
        'tracking_number' => 'JY999',
        'awb_document_requested_at' => null,
        'awb_document_ready_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(2),
    ]);

    $this->artisan('omnichannel:heal-tiktok-awb-stale', [
        '--order-ref' => 'HEAL-IN-TRANSIT-1',
        '--no-enrich' => true,
    ])
        ->assertSuccessful()
        ->expectsOutputToContain('disembuhkan: 1');

    $order->refresh();
    expect($order->awb_document_ready_at)->not->toBeNull()
        ->and($order->awb_document_requested_at)->not->toBeNull();
});

it('heal artisan command enriches awaiting collection to in transit then marks awb ready', function () {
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

    $orderRef = '587448129058866288';

    Http::fake(function (\Illuminate\Http\Client\Request $request) use ($orderRef) {
        if (str_contains((string) $request->url(), '/order/202507/orders')) {
            return Http::response([
                'code' => 0,
                'data' => [
                    'orders' => [
                        [
                            'id' => $orderRef,
                            'order_status' => 'IN_TRANSIT',
                            'tracking_number' => 'JY2442768540',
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
        'tracking_number' => 'JY2442768540',
        'awb_document_requested_at' => now()->subDays(3),
        'awb_document_ready_at' => null,
        'last_event_at' => now()->subDays(3),
        'first_received_at' => now()->subDays(4),
    ]);

    $this->artisan('omnichannel:heal-tiktok-awb-stale', ['--order-ref' => $orderRef])
        ->assertSuccessful()
        ->expectsOutputToContain('disembuhkan: 1');

    $order->refresh();
    $ops = app(MarketplaceChannelOrderOpsBucket::class);

    expect(strtoupper((string) $order->order_status))->toBe('IN_TRANSIT')
        ->and($order->awb_document_ready_at)->not->toBeNull()
        ->and($order->ops_bucket_code)->not->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP)
        ->and($ops->resolveOpsBucketCodeForOrder($order))->not->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);
});

it('sync command persists in transit when awb already ready', function () {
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

    $orderRef = '587448129058866288';

    Http::fake(function (\Illuminate\Http\Client\Request $request) use ($orderRef) {
        if (str_contains((string) $request->url(), '/order/202507/orders')) {
            return Http::response([
                'code' => 0,
                'data' => [
                    'orders' => [
                        [
                            'id' => $orderRef,
                            'order_status' => 'IN_TRANSIT',
                            'tracking_number' => 'JY2442768540',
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
        'tracking_number' => 'JY2442768540',
        'awb_document_requested_at' => now()->subDays(2),
        'awb_document_ready_at' => now()->subDay(),
        'ops_bucket_code' => MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP,
        'last_event_at' => now()->subDays(2),
        'first_received_at' => now()->subDays(3),
    ]);

    $this->artisan('omnichannel:sync-channel-order-status', [
        '--channel' => 'tiktok',
        '--order-ref' => $orderRef,
    ])
        ->assertSuccessful()
        ->expectsOutputToContain('IN_TRANSIT');

    $order->refresh();
    expect(strtoupper((string) $order->order_status))->toBe('IN_TRANSIT')
        ->and($order->ops_bucket_code)->not->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);
});

it('heal by order ref syncs status when awb already ready', function () {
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

    $orderRef = 'STUCK-AWB-READY-1';

    Http::fake(function (\Illuminate\Http\Client\Request $request) use ($orderRef) {
        if (str_contains((string) $request->url(), '/order/202507/orders')) {
            return Http::response([
                'code' => 0,
                'data' => [
                    'orders' => [
                        [
                            'id' => $orderRef,
                            'order_status' => 'IN_TRANSIT',
                            'tracking_number' => 'JY1',
                        ],
                    ],
                ],
            ]);
        }

        return Http::response(['code' => 0, 'data' => []]);
    });

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => $orderRef,
        'shop_ref' => 'test-shop-cipher',
        'order_status' => 'AWAITING_COLLECTION',
        'tracking_number' => 'JY1',
        'awb_document_ready_at' => now(),
        'ops_bucket_code' => MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    $this->artisan('omnichannel:heal-tiktok-awb-stale', ['--order-ref' => $orderRef])
        ->assertSuccessful();

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderRef)->first();
    expect(strtoupper((string) $order->order_status))->toBe('IN_TRANSIT')
        ->and($order->ops_bucket_code)->not->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);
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

it('does not sync lagging awaiting_shipment from api detail when awb already printed', function () {
    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'TT-AWB-NO-DOWNGRADE',
        'shop_ref' => 'shop-cipher-1',
        'order_status' => 'AWAITING_COLLECTION',
        'awb_document_requested_at' => now()->subHour(),
        'awb_printed_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    $synced = app(OmnichannelTikTokAwbStaleHeal::class)->syncOrderStatusFromApiDetail($order, [
        'data' => [
            'orders' => [
                [
                    'id' => 'TT-AWB-NO-DOWNGRADE',
                    'order_status' => 'AWAITING_SHIPMENT',
                ],
            ],
        ],
    ]);

    expect($synced)->toBeFalse();
    expect($order->fresh()->order_status)->toBe('AWAITING_COLLECTION');
});