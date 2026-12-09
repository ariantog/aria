<?php

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWarehouseSync;
use App\Models\MarketplaceWebhookEvent;
use App\Models\Setting;
use App\Models\Shopeesync;
use App\Models\TiktokShopSync;
use App\Models\User;
use App\Services\Marketplace\MarketplaceOrderRefPullService;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    config([
        'marketplace.webhook.unified_storage' => true,
        'services.shopee_admin.partner_id' => '2053195',
        'services.shopee_admin.partner_key' => 'test-admin-partner-key',
        'services.shopee_admin.base_url' => 'https://partner.shopeemobile.com',
        'services.shopee_push.shadow_enabled' => false,
        'services.shopee_push.precreate_jubelio_queue' => false,
        'tiktok_shop.driver' => 'mock',
    ]);

    $this->user = User::factory()->create();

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
                'shops' => [
                    '501' => [
                        'shop_id' => 501,
                        'access_token' => 'access-501',
                        'refresh_token' => 'refresh-501',
                        'expires_at' => now()->addHours(2)->toIso8601String(),
                    ],
                ],
            ],
        ]
    );
});

it('renders fetch order page for omnichannel orders permission', function () {
    $this->actingAs($this->user)
        ->get(route('omnichannel.fetch-order.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-fetch-order-page"', false);
});

it('pulls shopee order by ref via service and records unified webhook', function () {
    if (! Schema::hasTable('shopee_syncs')) {
        $this->markTestSkipped('shopee_syncs missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Fetch Shopee WH']);
    Shopeesync::query()->create([
        'shop_id' => 501,
        'warehouse_id' => $warehouse->id,
    ]);
    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => '501',
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'IDPICK',
        'platform_warehouse_name' => 'Pickup',
        'warehouse_id' => $warehouse->id,
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => 'FETCH-SHP-001',
                        'order_status' => 'PROCESSED',
                        'create_time' => 1_700_000_100,
                        'pay_time' => 1_700_000_150,
                        'update_time' => 1_700_000_200,
                        'item_list' => [
                            ['product_location_id' => ['IDPICK']],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $result = app(MarketplaceOrderRefPullService::class)->pull('shopee', 'FETCH-SHP-001', '501');

    expect($result['ok'])->toBeTrue()
        ->and($result['webhook_event'])->toBeTrue()
        ->and($result['shop_ref'])->toBe('501');

    expect(MarketplaceWebhookEvent::query()
        ->where('channel', 'shopee')
        ->where('order_ref', 'FETCH-SHP-001')
        ->exists())->toBeTrue();

    $order = MarketplaceChannelOrder::query()
        ->where('channel', 'shopee')
        ->where('order_ref', 'FETCH-SHP-001')
        ->first();

    expect($order)->not->toBeNull()
        ->and($order->shop_ref)->toBe('501')
        ->and($order->order_status)->toBe('PROCESSED')
        ->and($order->platform_location_id)->toBe('IDPICK')
        ->and((int) $order->aria_warehouse_id)->toBe($warehouse->id)
        ->and($order->marketplace_ordered_at)->not->toBeNull()
        ->and($order->last_event_at)->not->toBeNull()
        ->and($order->first_received_at)->not->toBeNull();
});

it('repairs missing marketplace_channel_orders row when fetch repeats same webhook idempotency key', function () {
    if (! Schema::hasTable('shopee_syncs')) {
        $this->markTestSkipped('shopee_syncs missing');
    }

    Shopeesync::query()->create([
        'shop_id' => 501,
        'warehouse_id' => 1,
    ]);

    $updateTime = 1_700_000_250;
    $payload = [
        'code' => 3,
        'shop_id' => 501,
        'timestamp' => $updateTime,
        'data' => [
            'order_sn' => 'FETCH-REPAIR-001',
            'ordersn' => 'FETCH-REPAIR-001',
            'status' => 'SHIPPED',
            'update_time' => $updateTime,
            'create_time' => 1_700_000_240,
        ],
        'source' => 'shopee_pull',
    ];
    $idempotencyKey = MarketplaceWebhookRecorder::shopeeIdempotencyKey(501, 3, 'FETCH-REPAIR-001', $payload, 'SHIPPED');

    MarketplaceWebhookEvent::query()->create([
        'channel' => 'shopee',
        'idempotency_key' => $idempotencyKey,
        'event_type' => '3',
        'shop_ref' => '501',
        'order_ref' => 'FETCH-REPAIR-001',
        'order_status' => 'SHIPPED',
        'signature_ok' => true,
        'payload' => $payload,
        'received_at' => now()->subHour(),
    ]);

    expect(MarketplaceChannelOrder::query()->where('order_ref', 'FETCH-REPAIR-001')->exists())->toBeFalse();

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => 'FETCH-REPAIR-001',
                        'order_status' => 'SHIPPED',
                        'create_time' => 1_700_000_240,
                        'update_time' => $updateTime,
                    ],
                ],
            ],
        ]),
    ]);

    $result = app(MarketplaceOrderRefPullService::class)->pull('shopee', 'FETCH-REPAIR-001', '501');

    expect($result['ok'])->toBeTrue();

    $order = MarketplaceChannelOrder::query()
        ->where('channel', 'shopee')
        ->where('order_ref', 'FETCH-REPAIR-001')
        ->first();

    expect($order)->not->toBeNull()
        ->and($order->shop_ref)->toBe('501')
        ->and($order->order_status)->toBe('SHIPPED')
        ->and($order->marketplace_ordered_at)->not->toBeNull();
});

it('pulls tiktok order by ref via mock api', function () {
    if (! Schema::hasTable('tiktok_shop_syncs')) {
        $this->markTestSkipped('tiktok_shop_syncs missing');
    }

    TiktokShopSync::query()->create([
        'shop_ref' => '7490000000000000123',
        'shop_cipher' => 'MOCK_TTS_SHOP_CIPHER',
        'warehouse_id' => 1,
    ]);

    $result = app(MarketplaceOrderRefPullService::class)->pull(
        'tiktok',
        'ONORDER-PULL-001',
        '7490000000000000123',
    );

    expect($result['ok'])->toBeTrue()
        ->and($result['webhook_event'])->toBeTrue();

    $order = MarketplaceChannelOrder::query()
        ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
        ->where('order_ref', 'ONORDER-PULL-001')
        ->first();

    expect($order)->not->toBeNull()
        ->and($order->order_status)->toBe('AWAITING_SHIPMENT');
});

it('posts fetch order form and shows result panel on fetch page', function () {
    if (! Schema::hasTable('shopee_syncs')) {
        $this->markTestSkipped('shopee_syncs missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Gudang Fetch Test']);
    Shopeesync::query()->create([
        'shop_id' => 501,
        'warehouse_id' => $warehouse->id,
        'shopee_warehouse_name' => 'Pickup BSD',
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => 'FORM-PULL-001',
                        'order_status' => 'SHIPPED',
                        'update_time' => 1_700_000_300,
                    ],
                ],
            ],
        ]),
    ]);

    $this->actingAs($this->user)
        ->post(route('omnichannel.fetch-order.store'), [
            'channel' => 'shopee',
            'order_ref' => 'FORM-PULL-001',
            'shop_ref' => '501',
        ])
        ->assertRedirect(route('omnichannel.fetch-order.index', ['channel' => 'shopee']))
        ->assertSessionHas('fetch_result.ok', true);

    $this->actingAs($this->user)
        ->get(route('omnichannel.fetch-order.index', ['channel' => 'shopee']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-fetch-order-result"', false)
        ->assertSee('data-testid="fetch-order-result-detail-link"', false)
        ->assertSee('Shopee · Pickup BSD · shop 501', false);
});

it('skips duplicate shopee fetch when webhook snapshot and channel order already exist', function () {
    if (! Schema::hasTable('shopee_syncs')) {
        $this->markTestSkipped('shopee_syncs missing');
    }

    Shopeesync::query()->create([
        'shop_id' => 501,
        'warehouse_id' => 1,
    ]);

    $updateTime = 1_700_001_000;
    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => 'FETCH-DEDUP-001',
                        'order_status' => 'SHIPPED',
                        'update_time' => $updateTime,
                    ],
                ],
            ],
        ]),
    ]);

    $service = app(MarketplaceOrderRefPullService::class);
    $first = $service->pull('shopee', 'FETCH-DEDUP-001', '501');
    $second = $service->pull('shopee', 'FETCH-DEDUP-001', '501');

    expect($first['ok'])->toBeTrue()
        ->and($first['skipped_duplicate'])->toBeFalse()
        ->and($second['ok'])->toBeTrue()
        ->and($second['skipped_duplicate'])->toBeTrue()
        ->and($second['refreshed_from_api'])->toBeTrue()
        ->and($second['outcome'])->toBe('refreshed')
        ->and($second['webhook_event'])->toBeFalse();

    expect(MarketplaceWebhookEvent::query()->where('order_ref', 'FETCH-DEDUP-001')->count())->toBe(1);
});

it('refreshes duplicate shopee fetch from API and detects COMPLETED post-ship return signal', function () {
    if (! Schema::hasTable('shopee_syncs')) {
        $this->markTestSkipped('shopee_syncs missing');
    }

    config([
        'marketplace.post_return.channels' => ['shopee'],
        'services.shopee_push.shadow_enabled' => true,
    ]);

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::query()->create([
        'shop_id' => 501,
        'warehouse_id' => $warehouse->id,
    ]);
    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => '501',
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'IDPICK',
        'warehouse_id' => $warehouse->id,
    ]);

    $updateTime = 1_700_010_000;
    $detailFixture = [
        'error' => '',
        'response' => [
            'order_list' => [
                [
                    'order_sn' => '261202TJVBK6KY',
                    'order_status' => 'COMPLETED',
                    'update_time' => $updateTime,
                    'return_request_due_date' => 1_700_099_000,
                    'item_list' => [
                        [
                            'model_sku' => 'SKU-RET-1',
                            'model_quantity_purchased' => 1,
                            'return_requested_qty' => 1,
                            'product_location_id' => ['IDPICK'],
                        ],
                    ],
                ],
            ],
        ],
    ];

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response($detailFixture),
    ]);

    $service = app(MarketplaceOrderRefPullService::class);
    $first = $service->pull('shopee', '261202TJVBK6KY', '501');
    $second = $service->pull('shopee', '261202TJVBK6KY', '501');

    expect($first['ok'])->toBeTrue()
        ->and($first['skipped_duplicate'])->toBeFalse()
        ->and($second['ok'])->toBeTrue()
        ->and($second['skipped_duplicate'])->toBeTrue()
        ->and($second['refreshed_from_api'])->toBeTrue()
        ->and($second['outcome'])->toBe('refreshed')
        ->and($second['return_signal'])->toBeTrue()
        ->and($second['order_status'])->toBe('COMPLETED');

    $shadow = MarketplaceOrderShadow::query()
        ->where('external_order_sn', '261202TJVBK6KY')
        ->first();

    expect($shadow)->not->toBeNull()
        ->and($shadow->channel_status)->toBe('COMPLETED')
        ->and($shadow->channel_payload)->toBeArray();

    expect(MarketplaceWebhookEvent::query()->where('order_ref', '261202TJVBK6KY')->count())->toBe(1);
});

it('batch pull normalizes refs and returns per-row summary', function () {
    if (! Schema::hasTable('shopee_syncs')) {
        $this->markTestSkipped('shopee_syncs missing');
    }

    config(['marketplace.fetch_order.batch_delay_ms' => 0]);

    Shopeesync::query()->create([
        'shop_id' => 501,
        'warehouse_id' => 1,
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => 'BATCH-A',
                        'order_status' => 'PROCESSED',
                        'update_time' => 1_700_002_000,
                    ],
                ],
            ],
        ]),
    ]);

    $service = app(MarketplaceOrderRefPullService::class);
    $batch = $service->pullBatch('shopee', "BATCH-A\nBATCH-A, BATCH-A", '501');

    expect($batch['ok'])->toBeTrue()
        ->and($batch['summary']['total'])->toBe(1)
        ->and(collect($batch['results'])->first()['outcome'] ?? null)->toBe('ok');

    $batchSkipped = $service->pullBatch('shopee', 'BATCH-A', '501');

    expect($batchSkipped['summary']['refreshed'])->toBe(1)
        ->and($batchSkipped['summary']['skipped_duplicate'])->toBe(0)
        ->and(collect($batchSkipped['results'])->first()['outcome'] ?? null)->toBe('refreshed');
});

it('posts batch fetch order form and shows batch result table', function () {
    if (! Schema::hasTable('shopee_syncs')) {
        $this->markTestSkipped('shopee_syncs missing');
    }

    config(['marketplace.fetch_order.batch_delay_ms' => 0]);

    Shopeesync::query()->create([
        'shop_id' => 501,
        'warehouse_id' => 1,
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => 'FORM-BATCH-1',
                        'order_status' => 'SHIPPED',
                        'update_time' => 1_700_003_000,
                    ],
                ],
            ],
        ]),
    ]);

    $this->actingAs($this->user)
        ->post(route('omnichannel.fetch-order.store'), [
            'mode' => 'batch',
            'channel' => 'shopee',
            'shop_ref' => '501',
            'order_refs' => "FORM-BATCH-1\nFORM-BATCH-1",
        ])
        ->assertRedirect(route('omnichannel.fetch-order.index', ['channel' => 'shopee']))
        ->assertSessionHas('fetch_result.batch', true);

    $this->actingAs($this->user)
        ->get(route('omnichannel.fetch-order.index', ['channel' => 'shopee']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-fetch-order-batch-result"', false)
        ->assertSee('data-testid="fetch-order-batch-result-table"', false);
});

it('labels mapped shops on fetch order form', function () {
    if (! Schema::hasTable('shopee_syncs')) {
        $this->markTestSkipped('shopee_syncs missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'WH Label']);
    Shopeesync::query()->create([
        'shop_id' => 777,
        'warehouse_id' => $warehouse->id,
        'shopee_warehouse_name' => 'Shopee WH',
    ]);

    $this->actingAs($this->user)
        ->get(route('omnichannel.fetch-order.index', ['channel' => 'shopee']))
        ->assertOk()
        ->assertSee('Shopee · Shopee WH · shop 777', false);
});