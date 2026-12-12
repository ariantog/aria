<?php

use App\Models\MarketplaceChannelOrder;
use App\Models\Setting;
use App\Models\User;
use App\Services\Marketplace\OmnichannelShopeeAwbStaleHeal;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\Shopee\ShopeeShippingDocumentService;
use App\Services\TikTokShop\TikTokShopShippingDocumentService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');

    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_document_requested_at')) {
        $this->artisan('migrate', [
            '--path' => 'database/migrations/2026_11_24_220000_add_awb_document_ready_columns_to_marketplace_channel_orders.php',
        ]);
    }

    config([
        'services.shopee_admin.partner_id' => '2053195',
        'services.shopee_admin.partner_key' => 'test-admin-partner-key',
        'services.shopee_admin.base_url' => 'https://partner.shopeemobile.com',
        'services.shopee_admin.primary_shop_id' => 100,
        'services.shopee_admin.shipping_document_type' => 'NORMAL_AIR_WAYBILL',
        'services.shopee_admin.awb_document_poll_seconds' => 1,
    ]);

    Setting::query()->updateOrCreate(
        ['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG],
        [
            'group' => 'shopee_admin',
            'name' => 'Shopee Admin OAuth',
            'value' => [
                'shop_id' => 100,
                'access_token' => 'access-main',
                'refresh_token' => 'refresh-main',
                'expires_at' => now()->addHours(2)->toIso8601String(),
            ],
        ]
    );
});

it('minta awb flashes success when post-batch heal marks shopee document ready', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $orderSn = 'SHOPEE-MINTA-HEAL-MOCK';
    $tracking = 'RESI-MINTA-MOCK';

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'shop_ref' => '100',
        'order_status' => 'READY_TO_SHIP',
        'tracking_number' => $tracking,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    $this->mock(ShopeeShippingDocumentService::class, function ($mock) use ($orderSn, $tracking) {
        $mock->shouldReceive('resolveShopId')->andReturn(100);
        $mock->shouldReceive('prepareShippingDocumentsForShop')
            ->once()
            ->andThrow(new RuntimeException('Minta poll timeout'));
        $mock->shouldReceive('orderRefsWithAllPackagesReady')
            ->once()
            ->with(100, [$orderSn])
            ->andReturn([$orderSn]);
        $mock->shouldReceive('collectTrackingForOrderSns')
            ->once()
            ->with(100, [$orderSn])
            ->andReturn([$orderSn => $tracking]);
    });

    $this->mock(TikTokShopShippingDocumentService::class, function ($mock) {
        $mock->shouldReceive('resolveShopCipher')->andReturnNull();
    });

    $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents.request'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSn, 'shop_ref' => '100'],
        ],
    ])
        ->assertRedirect()
        ->assertSessionHas('success')
        ->assertSessionHas('warning');

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderSn)->first();
    expect($order->awb_document_ready_at)->not->toBeNull()
        ->and($order->awb_document_requested_at)->not->toBeNull();
});

it('auto heals stale menunggu label before unduh awb download', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $orderSn = 'SHOPEE-UNDUH-HEAL-READY';
    $tracking = 'RESI-UNDUH-HEAL';

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'shop_ref' => '100',
        'order_status' => 'READY_TO_SHIP',
        'tracking_number' => $tracking,
        'awb_document_requested_at' => now()->subHours(2),
        'awb_document_ready_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    [
                        'order_sn' => $orderSn,
                        'suggest_shipping_document_type' => 'NORMAL_AIR_WAYBILL',
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderSn,
                        'order_status' => 'READY_TO_SHIP',
                        'tracking_number' => $tracking,
                        'package_list' => [],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::sequence()
            ->push([
                'error' => '',
                'response' => [
                    'result_list' => [
                        ['order_sn' => $orderSn, 'status' => 'READY'],
                    ],
                ],
            ])
            ->push([
                'error' => '',
                'response' => [
                    'result_list' => [
                        ['order_sn' => $orderSn, 'status' => 'READY'],
                    ],
                ],
            ]),
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response(
            '%PDF-1.4 healed-download',
            200,
            ['Content-Type' => 'application/pdf'],
        ),
    ]);

    $response = $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSn, 'shop_ref' => '100'],
        ],
    ]);

    $response->assertOk()->assertHeader('content-type', 'application/pdf');

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderSn)->first();
    expect($order->awb_document_ready_at)->not->toBeNull()
        ->and($order->awb_printed_at)->not->toBeNull();
});

it('clears awb requested when shopee minta awb times out before ready', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

  // Production-style symptom: resi visible while document still PROCESSING (fixture name only).
    $orderSn = 'SHOPEE-JY2442768540-RESI-STUCK';
    $tracking = 'JY2442768540';

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'shop_ref' => '100',
        'order_status' => 'READY_TO_SHIP',
        'tracking_number' => $tracking,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderSn,
                        'order_status' => 'READY_TO_SHIP',
                        'tracking_number' => $tracking,
                        'package_list' => [],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_tracking_number*' => Http::response([
            'error' => '',
            'response' => ['tracking_number' => $tracking],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    [
                        'order_sn' => $orderSn,
                        'status' => 'PROCESSING',
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => '',
            'response' => ['result_list' => [['order_sn' => $orderSn]]],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/ship_order*' => Http::response(['error' => '', 'response' => []]),
        'partner.shopeemobile.com/api/v2/logistics/update_shipping_order*' => Http::response(['error' => '', 'response' => []]),
    ]);

    $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents.request'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSn, 'shop_ref' => '100'],
        ],
    ])
        ->assertRedirect()
        ->assertSessionHas('error');

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderSn)->first();
    expect($order->awb_document_requested_at)->toBeNull()
        ->and($order->awb_document_ready_at)->toBeNull();
});

it('heals menunggu label when shopee document result is ready', function () {
    $orderSn = 'SHOPEE-JY2442768540-HEAL-READY';
    $tracking = 'JY2442768540';

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'shop_ref' => '100',
        'order_status' => 'READY_TO_SHIP',
        'tracking_number' => $tracking,
        'awb_document_requested_at' => now()->subHour(),
        'awb_document_ready_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderSn,
                        'order_status' => 'READY_TO_SHIP',
                        'tracking_number' => $tracking,
                        'package_list' => [],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    [
                        'order_sn' => $orderSn,
                        'status' => 'READY',
                    ],
                ],
            ],
        ]),
    ]);

    expect(app(OmnichannelShopeeAwbStaleHeal::class)->attemptHeal($order))->toBeTrue();

    $order->refresh();
    expect($order->awb_document_ready_at)->not->toBeNull();
});

it('batch heals pending refs for a shop in one probe pass', function () {
    $pendingSn = 'BATCH-HEAL-PENDING';
    $readySn = 'BATCH-HEAL-READY';

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $pendingSn,
        'shop_ref' => '100',
        'order_status' => 'READY_TO_SHIP',
        'awb_document_requested_at' => now()->subHour(),
        'awb_document_ready_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $readySn,
        'shop_ref' => '100',
        'order_status' => 'READY_TO_SHIP',
        'tracking_number' => 'BATCH-TRACK',
        'awb_document_requested_at' => now()->subHour(),
        'awb_document_ready_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => function ($request) use ($pendingSn, $readySn) {
            $url = $request->url();
            $sn = str_contains($url, $pendingSn) ? $pendingSn : $readySn;

            return Http::response([
                'error' => '',
                'response' => [
                    'order_list' => [
                        [
                            'order_sn' => $sn,
                            'order_status' => 'READY_TO_SHIP',
                            'package_list' => [],
                        ],
                    ],
                ],
            ]);
        },
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => function ($request) use ($pendingSn, $readySn) {
            $body = $request->data();
            $sns = array_column($body['order_list'] ?? [], 'order_sn');

            $results = [];
            foreach ($sns as $sn) {
                $results[] = [
                    'order_sn' => $sn,
                    'status' => $sn === $readySn ? 'READY' : 'PROCESSING',
                ];
            }

            return Http::response([
                'error' => '',
                'response' => ['result_list' => $results],
            ]);
        },
    ]);

    $healed = app(OmnichannelShopeeAwbStaleHeal::class)->attemptHealOrderRefsForShop(100, [$pendingSn, $readySn]);

    expect($healed)->toBe([$readySn]);
    expect(MarketplaceChannelOrder::query()->where('order_ref', $readySn)->value('awb_document_ready_at'))
        ->not->toBeNull();
    expect(MarketplaceChannelOrder::query()->where('order_ref', $pendingSn)->value('awb_document_ready_at'))
        ->toBeNull();
});

it('does not heal while shopee document is still processing', function () {
    $orderSn = 'SHOPEE-STILL-PROCESSING';

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'shop_ref' => '100',
        'order_status' => 'READY_TO_SHIP',
        'awb_document_requested_at' => now()->subHour(),
        'awb_document_ready_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderSn,
                        'order_status' => 'READY_TO_SHIP',
                        'package_list' => [],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    [
                        'order_sn' => $orderSn,
                        'status' => 'PROCESSING',
                    ],
                ],
            ],
        ]),
    ]);

    expect(app(OmnichannelShopeeAwbStaleHeal::class)->attemptHeal($order))->toBeFalse();
    expect($order->fresh()->awb_document_ready_at)->toBeNull();
});

it('orderShippingDocumentsReady probe returns true only for ready status', function () {
    $orderSn = 'PROBE-READY-SN';

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderSn,
                        'order_status' => 'READY_TO_SHIP',
                        'package_list' => [],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    ['order_sn' => $orderSn, 'status' => 'READY'],
                ],
            ],
        ]),
    ]);

    expect(app(ShopeeShippingDocumentService::class)->orderShippingDocumentsReady(100, $orderSn))->toBeTrue();
});

it('syncs channel order status forward from get_order_detail row', function () {
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'SYNC-STATUS-SN',
        'shop_ref' => '100',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    $synced = app(OmnichannelShopeeAwbStaleHeal::class)->syncOrderStatusFromOrderRow($order, [
        'order_sn' => 'SYNC-STATUS-SN',
        'order_status' => 'READY_TO_SHIP',
    ]);

    expect($synced)->toBeTrue();
    expect($order->fresh()->order_status)->toBe('READY_TO_SHIP');
});

it('does not sync lagging processed from get_order_detail when awb already printed', function () {
    // Regression: 2612054BY5NJSV — Siap kirim must not revert to Siap proses on Ambil data.
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => '2612054BY5NJSV-SYNC',
        'shop_ref' => '100',
        'order_status' => 'READY_TO_SHIP',
        'awb_document_requested_at' => now()->subHour(),
        'awb_printed_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    $synced = app(OmnichannelShopeeAwbStaleHeal::class)->syncOrderStatusFromOrderRow($order, [
        'order_sn' => '2612054BY5NJSV-SYNC',
        'order_status' => 'PROCESSED',
        'shipping_carrier' => 'SPX Express',
    ]);

    expect($synced)->toBeFalse();
    expect($order->fresh()->order_status)->toBe('READY_TO_SHIP');
});