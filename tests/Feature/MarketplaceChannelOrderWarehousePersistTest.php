<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWarehouseSync;
use App\Models\MarketplaceWebhookEvent;
use App\Models\Setting;
use App\Models\Shopeesync;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderWarehousePersist;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\MarketplaceWebhookShopWarehouseResolver;
use App\Services\Marketplace\OmnichannelPostSellShopeeWarehouseRefresher;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'platform_location_id')) {
        $this->markTestSkipped('Run migration 2026_11_24_140000_add_warehouse_persist_columns_to_marketplace_channel_orders');
    }

    config(['marketplace.webhook.unified_storage' => true]);
});

it('hydrates shopee order list row from shadow snapshot and persists warehouse fields', function () {
    $admin = User::factory()->create();
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Gudang - Online Sambisari']);
    $shopRef = '76610113';
    $orderRef = '261115C41C7BCD';

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'IDZ',
        'platform_warehouse_name' => 'Toko pusat',
        'warehouse_id' => $warehouse->id,
    ]);

    $event = MarketplaceWebhookEvent::query()->create([
        'channel' => 'shopee',
        'idempotency_key' => 'shopee:'.$shopRef.':3:'.$orderRef.':light',
        'event_type' => '3',
        'shop_ref' => $shopRef,
        'order_ref' => $orderRef,
        'order_status' => 'PROCESSED',
        'signature_ok' => true,
        'payload' => ['data' => ['ordersn' => $orderRef, 'order_status' => 'PROCESSED']],
        'received_at' => now(),
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'last_webhook_event_id' => $event->id,
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => (int) $shopRef,
        'external_order_sn' => $orderRef,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_MATCHED,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderRef,
                        'order_status' => 'PROCESSED',
                        'item_list' => [
                            ['product_location_id' => ['IDZ']],
                        ],
                    ],
                ],
            ],
        ],
    ]);

    $index = $this->actingAs($admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'order_ref' => $orderRef]))
        ->assertOk();

    expect($index->getContent())->toContain('Gudang - Online Sambisari');

    $this->actingAs($admin)
        ->postJson(route('omnichannel.orders.warehouse-labels'), ['ids' => [$order->id]])
        ->assertOk()
        ->assertJsonPath('labels.'.$order->id.'.aria_name', 'Gudang - Online Sambisari')
        ->assertJsonPath('labels.'.$order->id.'.platform_wh', 'Toko pusat');

    $order->refresh();
    expect($order->platform_location_id)->toBe('IDZ')
        ->and((int) $order->aria_warehouse_id)->toBe($warehouse->id);
});

it('does not call live shopee api during list cache hydrate', function () {
    $shopRef = '76610113';
    $orderRef = '2611244JK1AF1E';

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => (int) $shopRef,
        'external_order_sn' => $orderRef,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->mock(\App\Services\Marketplace\ShopeeOrderShadowRecorder::class, function ($mock): void {
        $mock->shouldNotReceive('recordFromPush');
    });

    app(MarketplaceChannelOrderWarehousePersist::class)->hydrateListPage(collect([$order]));

    $order->refresh();
    expect(filled($order->platform_location_id))->toBeFalse()
        ->and((int) $order->aria_warehouse_id)->toBe(0);
});

it('hydrates shopee aria warehouse when only platform location is already stored', function () {
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Online - WTC']);
    $shopRef = '76610113';
    $orderRef = '2611244JK1AF1E';

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'ID00UUL4Z',
        'platform_warehouse_name' => 'Online - WTC',
        'warehouse_id' => $warehouse->id,
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'platform_location_id' => 'ID00UUL4Z',
        'aria_warehouse_id' => 0,
    ]);

    app(MarketplaceChannelOrderWarehousePersist::class)->hydrateListPage(collect([$order]));

    $order->refresh();
    expect((int) $order->aria_warehouse_id)->toBe($warehouse->id);

    $resolver = app(MarketplaceWebhookShopWarehouseResolver::class);
    $names = $resolver->warehouseOptions();
    expect($resolver->warehouseNameForListRow($order, [], $names))->toBe('Online - WTC');
});

it('skips lazy hydrate when warehouse snapshot already persisted', function () {
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Already Stored WH']);
    $order = MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => 'PERSISTED-WH-1',
        'shop_ref' => '1',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'platform_location_id' => 'IDZ',
        'aria_warehouse_id' => $warehouse->id,
    ]);

    $resolver = app(MarketplaceWebhookShopWarehouseResolver::class);
    $names = $resolver->warehouseOptions();

    expect($resolver->warehouseNameForListRow($order, [], $names))->toBe('Already Stored WH');

    app(MarketplaceChannelOrderWarehousePersist::class)->hydrateListPage(collect([$order]));

    $order->refresh();
    expect($order->platform_location_id)->toBe('IDZ')
        ->and((int) $order->aria_warehouse_id)->toBe($warehouse->id);
});

it('persists warehouse fields from webhook on record', function () {
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Webhook WH']);
    $shopRef = '99';
    $orderRef = 'WH-PERSIST-1';

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'IDZ',
        'platform_warehouse_name' => 'WH Label',
        'warehouse_id' => $warehouse->id,
    ]);

    $recorder = app(\App\Services\Marketplace\MarketplaceWebhookRecorder::class);
    $recorder->recordShopee(
        [
            'item_list' => [
                ['product_location_id' => ['IDZ']],
            ],
        ],
        true,
        (int) $shopRef,
        3,
        $orderRef,
        'PROCESSED',
    );

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderRef)->first();
    expect($order)->not->toBeNull()
        ->and($order->platform_location_id)->toBe('IDZ')
        ->and((int) $order->aria_warehouse_id)->toBe($warehouse->id);
});

it('hydrates shopee aria warehouse when only platform_warehouse_id is stored', function () {
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Online - CITOS']);
    $shopRef = '76610113';
    $orderRef = '261128EDE2C07E';
    $platformWh = '100028423';

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => $platformWh,
        'platform_location_id' => '',
        'platform_warehouse_name' => 'Online - CITOS',
        'warehouse_id' => $warehouse->id,
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'platform_warehouse_id' => $platformWh,
        'aria_warehouse_id' => 0,
    ]);

    expect(app(MarketplaceChannelOrderWarehousePersist::class)
        ->resolveAndPersistAriaWarehouseFromAvailableContext($order))->toBeTrue();

    $order->refresh();
    expect((int) $order->aria_warehouse_id)->toBe($warehouse->id);
});

it('overwrites wrong wtc mapping when shopee item_list carries citos pickup', function () {
    $wtc = Addrbook::factory()->warehouse()->create(['name' => 'Online - WTC']);
    $citos = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS']);
    $shopRef = '76610113';
    $orderRef = '261203UH3RU99V';

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'ID00UUL4Z',
        'platform_warehouse_name' => 'Online - WTC',
        'warehouse_id' => $wtc->id,
    ]);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'ID00XPBYZ',
        'platform_warehouse_name' => 'Store - CITOS',
        'warehouse_id' => $citos->id,
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'platform_location_id' => 'ID00UUL4Z',
        'aria_warehouse_id' => $wtc->id,
    ]);

    app(MarketplaceChannelOrderWarehousePersist::class)->applyResolvedFields($order, [
        'item_list' => [
            ['product_location_id' => ['ID00XPBYZ']],
        ],
    ], save: true);

    $order->refresh();
    expect($order->platform_location_id)->toBe('ID00XPBYZ')
        ->and((int) $order->aria_warehouse_id)->toBe($citos->id);
});

it('realigns on_order reservations when shopee pickup moves from wtc to citos on persist', function () {
    config(['marketplace.on_order.enabled' => true]);

    $wtc = Addrbook::factory()->warehouse()->create(['name' => 'Online - WTC']);
    $citos = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS']);
    $shopRef = '76610113';
    $orderRef = '261210REALIGN01';

    foreach ([[$wtc, 'ID00UUL4Z'], [$citos, 'ID00XPBYZ']] as [$wh, $loc]) {
        Shopeesync::create([
            'warehouse_id' => $wh->id,
            'shop_id' => 0,
            'shopee_location_id' => $loc,
            'shopee_warehouse_id' => $loc === 'ID00UUL4Z' ? 1497 : 100028423,
            'shopee_warehouse_name' => $loc === 'ID00UUL4Z' ? 'WTC' : 'CITOS',
        ]);
    }

    $item = Item::factory()->create(['code' => 'REALIGN-SKU-1']);

    WarehouseItem::create([
        'warehouse_id' => $wtc->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 2,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $citos->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'warehouse_id' => $wtc->id,
        'item_id' => $item->id,
        'qty' => 2,
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'platform_location_id' => 'ID00UUL4Z',
        'aria_warehouse_id' => $wtc->id,
    ]);

    app(MarketplaceChannelOrderWarehousePersist::class)->persistFromDetail($order, [
        'item_list' => [
            ['product_location_id' => ['ID00XPBYZ']],
        ],
    ]);

    $order->refresh();
    expect((int) $order->aria_warehouse_id)->toBe($citos->id);

    expect(MarketplaceOnOrderReservation::query()
        ->where('order_ref', $orderRef)
        ->where('warehouse_id', $wtc->id)
        ->exists())->toBeFalse();

    $reservation = MarketplaceOnOrderReservation::query()
        ->where('order_ref', $orderRef)
        ->where('warehouse_id', $citos->id)
        ->first();
    expect($reservation)->not->toBeNull()
        ->and((float) $reservation->qty)->toBe(2.0);

    $wtcStock = WarehouseItem::query()
        ->where('warehouse_id', $wtc->id)
        ->where('item_id', $item->id)
        ->first();
    expect((float) $wtcStock->quantity)->toBe(10.0)
        ->and((float) $wtcStock->on_order)->toBe(0.0);

    $citosStock = WarehouseItem::query()
        ->where('warehouse_id', $citos->id)
        ->where('item_id', $item->id)
        ->first();
    expect((float) $citosStock->quantity)->toBe(10.0)
        ->and((float) $citosStock->on_order)->toBe(2.0);
});

it('replays shopee webhook with array pickup and overwrites wtc before post', function () {
    $wtc = Addrbook::factory()->warehouse()->create(['name' => 'Online - WTC']);
    $citos = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS']);
    $shopRef = '76610113';
    $orderRef = '261203UH3RU99V';

    Shopeesync::create([
        'warehouse_id' => $wtc->id,
        'shop_id' => 0,
        'shopee_location_id' => 'ID00UUL4Z',
        'shopee_warehouse_id' => 1497,
        'shopee_warehouse_name' => 'WTC',
    ]);

    Shopeesync::create([
        'warehouse_id' => $citos->id,
        'shop_id' => 0,
        'shopee_location_id' => 'ID00XPBYZ',
        'shopee_warehouse_id' => 100028423,
        'shopee_warehouse_name' => 'CITOS',
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'last_event_at' => now()->subHour(),
        'first_received_at' => now()->subDay(),
        'platform_location_id' => 'ID00UUL4Z',
        'aria_warehouse_id' => $wtc->id,
    ]);

    $recorder = app(MarketplaceWebhookRecorder::class);

    $recorder->recordShopee(
        [
            'code' => 3,
            'shop_id' => (int) $shopRef,
            'timestamp' => 1_796_345_725,
            'data' => [
                'ordersn' => $orderRef,
                'status' => 'PROCESSED',
                'update_time' => 1_796_345_725,
            ],
        ],
        true,
        (int) $shopRef,
        3,
        $orderRef,
        'PROCESSED',
    );

    $recorder->recordShopee(
        [
            'code' => 3,
            'shop_id' => (int) $shopRef,
            'timestamp' => 1_796_347_187,
            'data' => [
                'ordersn' => $orderRef,
                'status' => 'PROCESSED',
                'update_time' => 1_796_347_187,
                'item_list' => [
                    [
                        'model_sku' => 'FABRICBAND-04-WHITEMARBLE-LIGHT',
                        'model_quantity_purchased' => 1,
                        'product_location_id' => ['ID00XPBYZ'],
                    ],
                ],
            ],
        ],
        true,
        (int) $shopRef,
        3,
        $orderRef,
        'PROCESSED',
    );

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderRef)->first();
    expect($order)->not->toBeNull()
        ->and($order->platform_location_id)->toBe('ID00XPBYZ')
        ->and((int) $order->aria_warehouse_id)->toBe($citos->id);

    $log = is_array($order->warehouse_relocation_log) ? $order->warehouse_relocation_log : [];
    expect($log)->not->toBeEmpty()
        ->and((int) ($log[0]['prev_aria_warehouse_id'] ?? 0))->toBe($wtc->id)
        ->and((int) ($log[0]['aria_warehouse_id'] ?? 0))->toBe($citos->id)
        ->and($log[0]['prev_platform_location_id'] ?? null)->toBe('ID00UUL4Z')
        ->and($log[0]['platform_location_id'] ?? null)->toBe('ID00XPBYZ');

    $beforeJson = is_array($log[0]['before_json'] ?? null) ? $log[0]['before_json'] : [];
    $afterJson = is_array($log[0]['after_json'] ?? null) ? $log[0]['after_json'] : [];
    expect((int) ($beforeJson['aria_warehouse_id'] ?? 0))->toBe($wtc->id)
        ->and($beforeJson['platform_location_id'] ?? null)->toBe('ID00UUL4Z')
        ->and((int) ($afterJson['aria_warehouse_id'] ?? 0))->toBe($citos->id)
        ->and($afterJson['platform_location_id'] ?? null)->toBe('ID00XPBYZ')
        ->and($afterJson['shopee']['product_location_ids'] ?? null)->toBe(['ID00XPBYZ']);
});

it('parses json string product_location_id array on shopee webhook item_list', function () {
    $citos = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS']);
    $shopRef = '76610113';
    $orderRef = '261203JSONPICK1';

    Shopeesync::create([
        'warehouse_id' => $citos->id,
        'shop_id' => 0,
        'shopee_location_id' => 'ID00XPBYZ',
        'shopee_warehouse_id' => 100028423,
        'shopee_warehouse_name' => 'CITOS',
    ]);

    app(MarketplaceWebhookRecorder::class)->recordShopee(
        [
            'code' => 3,
            'shop_id' => (int) $shopRef,
            'timestamp' => 1_796_347_200,
            'data' => [
                'ordersn' => $orderRef,
                'status' => 'PROCESSED',
                'item_list' => [
                    [
                        'model_quantity_purchased' => 1,
                        'product_location_id' => '["ID00XPBYZ"]',
                    ],
                ],
            ],
        ],
        true,
        (int) $shopRef,
        3,
        $orderRef,
        'PROCESSED',
    );

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderRef)->first();
    expect($order)->not->toBeNull()
        ->and($order->platform_location_id)->toBe('ID00XPBYZ')
        ->and((int) $order->aria_warehouse_id)->toBe($citos->id);
});

it('prefers push item_list pickup over stale order_detail on webhook payload', function () {
    $wtc = Addrbook::factory()->warehouse()->create(['name' => 'Online - WTC']);
    $citos = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS']);
    $shopRef = '76610113';
    $orderRef = '261203PICKPREC';

    foreach ([$wtc, $citos] as $idx => $wh) {
        Shopeesync::create([
            'warehouse_id' => $wh->id,
            'shop_id' => 0,
            'shopee_location_id' => $idx === 0 ? 'ID00UUL4Z' : 'ID00XPBYZ',
            'shopee_warehouse_id' => $idx === 0 ? 1497 : 100028423,
            'shopee_warehouse_name' => $idx === 0 ? 'WTC' : 'CITOS',
        ]);
    }

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'READY_TO_SHIP',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'platform_location_id' => 'ID00UUL4Z',
        'aria_warehouse_id' => $wtc->id,
    ]);

    app(MarketplaceWebhookRecorder::class)->recordShopee(
        [
            'code' => 3,
            'shop_id' => (int) $shopRef,
            'timestamp' => 1_796_347_300,
            'data' => [
                'ordersn' => $orderRef,
                'status' => 'PROCESSED',
                'item_list' => [
                    ['product_location_id' => ['ID00XPBYZ']],
                ],
                'order_detail' => [
                    'item_list' => [
                        ['product_location_id' => 'ID00UUL4Z'],
                    ],
                ],
            ],
        ],
        true,
        (int) $shopRef,
        3,
        $orderRef,
        'PROCESSED',
    );

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderRef)->first();
    expect($order->platform_location_id)->toBe('ID00XPBYZ')
        ->and((int) $order->aria_warehouse_id)->toBe($citos->id);
});

it('does not persist aria from sole shop when shopee payload has no pickup', function () {
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Online - WTC']);

    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => (int) '76610113',
        'shopee_location_id' => 'ID00UUL4Z',
        'shopee_warehouse_id' => 1,
        'shopee_warehouse_name' => 'WTC',
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => '261203NOLOC1',
        'shop_ref' => '76610113',
        'order_status' => 'UNPAID',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    app(MarketplaceChannelOrderWarehousePersist::class)->applyResolvedFields($order, [
        'data' => ['ordersn' => '261203NOLOC1', 'status' => 'UNPAID'],
    ], save: true);

    $order->refresh();
    expect((int) $order->aria_warehouse_id)->toBe(0);
});

it('enriches shopee warehouse from shadow without calling get_order_detail', function () {
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Online - Sambisari']);
    $shopRef = '76610113';
    $orderRef = '261128SHADOW01';

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'IDZ',
        'platform_warehouse_name' => 'Sambisari',
        'warehouse_id' => $warehouse->id,
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'tracking_number' => 'TRACK-SHADOW-01',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'aria_warehouse_id' => 0,
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => (int) $shopRef,
        'external_order_sn' => $orderRef,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_MATCHED,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderRef,
                        'shipping_carrier' => 'JNE Express',
                        'tracking_number' => 'TRACK-SHADOW-01',
                        'item_list' => [
                            [
                                'product_location_id' => ['IDZ'],
                                'model_sku' => 'SHADOW-SKU-1',
                                'model_quantity_purchased' => 1,
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ]);

    config(['marketplace.on_order.enabled' => false]);

    $this->mock(\App\Services\Shopee\ShopeeAdminOpenApiService::class, function ($mock): void {
        $mock->shouldNotReceive('getOrderDetail');
    });

    app(\App\Services\Marketplace\MarketplaceChannelOrderDetailEnricher::class)->enrichOrder($order);

    $order->refresh();
    expect((int) $order->aria_warehouse_id)->toBe($warehouse->id)
        ->and($order->platform_location_id)->toBe('IDZ')
        ->and($order->shipping_agent)->toBe('JNE');
});

it('enriches shopee shipping_agent from shadow without get_order_detail when kurir is in stored detail', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'shipping_agent')) {
        $this->markTestSkipped('shipping_agent column required');
    }

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Online - Kurir Shadow']);
    $shopRef = '76610113';
    $orderRef = '261205KURIRSH';

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'IDZ',
        'platform_warehouse_name' => 'Sambisari',
        'warehouse_id' => $warehouse->id,
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'tracking_number' => '11004777015931',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'aria_warehouse_id' => $warehouse->id,
        'platform_location_id' => 'IDZ',
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => (int) $shopRef,
        'external_order_sn' => $orderRef,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_MATCHED,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderRef,
                        'shipping_carrier' => 'SPX Express',
                        'item_list' => [
                            [
                                'product_location_id' => ['IDZ'],
                                'model_sku' => 'KURIR-SKU',
                                'model_quantity_purchased' => 1,
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ]);

    config(['marketplace.on_order.enabled' => false]);

    $this->mock(\App\Services\Shopee\ShopeeAdminOpenApiService::class, function ($mock): void {
        $mock->shouldNotReceive('getOrderDetail');
    });

    app(\App\Services\Marketplace\MarketplaceChannelOrderDetailEnricher::class)->enrichOrder($order);

    $order->refresh();
    expect($order->shipping_agent)->toBe('SPX Express');
});

it('calls get_order_detail when shadow has warehouse but no shipping carrier', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'shipping_agent')) {
        $this->markTestSkipped('shipping_agent column required');
    }

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Online - API Kurir']);
    $shopRef = '76610113';
    $orderRef = '261205APIKUR';

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'IDZ',
        'platform_warehouse_name' => 'Sambisari',
        'warehouse_id' => $warehouse->id,
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'tracking_number' => '11004777015931',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'aria_warehouse_id' => $warehouse->id,
        'platform_location_id' => 'IDZ',
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => (int) $shopRef,
        'external_order_sn' => $orderRef,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_MATCHED,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderRef,
                        'item_list' => [
                            [
                                'product_location_id' => ['IDZ'],
                                'model_sku' => 'NO-KURIR-SKU',
                                'model_quantity_purchased' => 1,
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ]);

    config([
        'marketplace.on_order.enabled' => false,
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
                'shop_id' => (int) $shopRef,
                'access_token' => 'access-main',
                'refresh_token' => 'refresh-main',
                'expires_at' => now()->addHours(2)->toIso8601String(),
            ],
        ]
    );

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderRef,
                        'order_status' => 'PROCESSED',
                        'shipping_carrier' => 'J&T Express',
                        'item_list' => [
                            [
                                'product_location_id' => ['IDZ'],
                                'model_sku' => 'NO-KURIR-SKU',
                                'model_quantity_purchased' => 1,
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    app(\App\Services\Marketplace\MarketplaceChannelOrderDetailEnricher::class)->enrichOrder($order);

    $order->refresh();
    expect($order->shipping_agent)->toBe('JNT');
});

it('keeps ready_to_ship on shopee enrich when api lags processed but still fills kurir', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'shipping_agent')) {
        $this->markTestSkipped('shipping_agent column required');
    }

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Online - Status Guard']);
    $shopRef = '76610113';
    // User order 2612054BY5NJSV — lagging get_order_detail must not revert Siap kirim.
    $orderRef = '2612054BY5NJSV';

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'IDZ',
        'platform_warehouse_name' => 'Sambisari',
        'warehouse_id' => $warehouse->id,
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'READY_TO_SHIP',
        'tracking_number' => '11004777015931',
        'awb_document_requested_at' => now()->subHour(),
        'awb_printed_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'aria_warehouse_id' => $warehouse->id,
        'platform_location_id' => 'IDZ',
    ]);

    config([
        'marketplace.on_order.enabled' => false,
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
                'shop_id' => (int) $shopRef,
                'access_token' => 'access-main',
                'refresh_token' => 'refresh-main',
                'expires_at' => now()->addHours(2)->toIso8601String(),
            ],
        ]
    );

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderRef,
                        'order_status' => 'PROCESSED',
                        'shipping_carrier' => 'SPX Express',
                        'item_list' => [
                            [
                                'product_location_id' => ['IDZ'],
                                'model_sku' => 'SKU-GUARD',
                                'model_quantity_purchased' => 1,
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    app(\App\Services\Marketplace\MarketplaceChannelOrderDetailEnricher::class)->enrichOrder($order);

    $order->refresh();
    expect($order->order_status)->toBe('READY_TO_SHIP')
        ->and($order->shipping_agent)->toBe('SPX Express');
});

it('does not relocate shopee fulfilment gudang on enrich during awb flow', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'platform_location_id')) {
        $this->markTestSkipped('platform_location_id column required');
    }

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Gudang WTC']);
    $otherWarehouse = Addrbook::factory()->warehouse()->create(['name' => 'Gudang CITOS']);
    $shopRef = '76610113';
    $orderRef = 'ENRICH-AWB-WH-LOCK';

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'IDW',
        'platform_warehouse_name' => 'WTC',
        'warehouse_id' => $warehouse->id,
    ]);
    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'IDA',
        'platform_warehouse_name' => 'CITOS',
        'warehouse_id' => $otherWarehouse->id,
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'aria_warehouse_id' => $warehouse->id,
        'platform_location_id' => 'IDW',
        'awb_document_requested_at' => now(),
    ]);

    config([
        'marketplace.on_order.enabled' => false,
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
                'shop_id' => (int) $shopRef,
                'access_token' => 'access-main',
                'refresh_token' => 'refresh-main',
                'expires_at' => now()->addHours(2)->toIso8601String(),
            ],
        ]
    );

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderRef,
                        'order_status' => 'PROCESSED',
                        'shipping_carrier' => 'SPX Express',
                        'item_list' => [
                            [
                                'product_location_id' => ['IDA'],
                                'model_sku' => 'SKU-DRIFT',
                                'model_quantity_purchased' => 1,
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    app(\App\Services\Marketplace\MarketplaceChannelOrderDetailEnricher::class)->enrichOrder($order, forceRefresh: true);

    $order->refresh();
    expect((int) $order->aria_warehouse_id)->toBe($warehouse->id)
        ->and($order->platform_location_id)->toBe('IDW')
        ->and($order->shipping_agent)->toBe('SPX Express')
        ->and($order->warehouse_relocation_log)->toBeNull();
});

it('sets fulfilment warehouse frozen at after first authoritative shopee pickup map', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'fulfilment_warehouse_frozen_at')) {
        $this->markTestSkipped('fulfilment_warehouse_frozen_at column required');
    }

    config(['marketplace.shopee.freeze_fulfilment_warehouse_after_first_map' => true]);

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Online - WTC']);
    $shopRef = '76610113';
    $orderRef = 'FREEZE-FIRST-MAP-1';

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'ID00UUL4Z',
        'platform_warehouse_name' => 'Online - WTC',
        'warehouse_id' => $warehouse->id,
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'aria_warehouse_id' => 0,
    ]);

    app(MarketplaceChannelOrderWarehousePersist::class)->applyResolvedFields($order, [
        'item_list' => [
            ['product_location_id' => ['ID00UUL4Z']],
        ],
    ], save: true);

    $order->refresh();
    expect((int) $order->aria_warehouse_id)->toBe($warehouse->id)
        ->and($order->platform_location_id)->toBe('ID00UUL4Z')
        ->and($order->fulfilment_warehouse_frozen_at)->not->toBeNull();
});

it('does not relocate shopee fulfilment gudang after freeze on later pickup ingest', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'fulfilment_warehouse_frozen_at')) {
        $this->markTestSkipped('fulfilment_warehouse_frozen_at column required');
    }

    config(['marketplace.shopee.freeze_fulfilment_warehouse_after_first_map' => true]);

    $wtc = Addrbook::factory()->warehouse()->create(['name' => 'Online - WTC']);
    $citos = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS']);
    $shopRef = '76610113';
    $orderRef = 'FREEZE-BLOCK-MOVE-1';

    foreach ([[$wtc, 'ID00UUL4Z'], [$citos, 'ID00XPBYZ']] as [$wh, $loc]) {
        MarketplaceWarehouseSync::query()->create([
            'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
            'shop_ref' => $shopRef,
            'platform_warehouse_id' => '0',
            'platform_location_id' => $loc,
            'platform_warehouse_name' => $wh->name,
            'warehouse_id' => $wh->id,
        ]);
    }

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'aria_warehouse_id' => 0,
    ]);

    $persist = app(MarketplaceChannelOrderWarehousePersist::class);

    $persist->applyResolvedFields($order, [
        'item_list' => [
            ['product_location_id' => ['ID00UUL4Z']],
        ],
    ], save: true);

    $order->refresh();
    expect((int) $order->aria_warehouse_id)->toBe($wtc->id)
        ->and($order->fulfilment_warehouse_frozen_at)->not->toBeNull();

    $persist->applyResolvedFields($order, [
        'item_list' => [
            ['product_location_id' => ['ID00XPBYZ']],
        ],
    ], save: true);

    $order->refresh();
    expect((int) $order->aria_warehouse_id)->toBe($wtc->id)
        ->and($order->platform_location_id)->toBe('ID00UUL4Z')
        ->and($order->warehouse_relocation_log)->toBeNull();
});

it('post sell shopee warehouse refresher skips pickup when fulfilment warehouse frozen', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'fulfilment_warehouse_frozen_at')) {
        $this->markTestSkipped('fulfilment_warehouse_frozen_at column required');
    }

    config(['marketplace.shopee.freeze_fulfilment_warehouse_after_first_map' => true]);

    $wtc = Addrbook::factory()->warehouse()->create(['name' => 'Online - WTC']);
    $citos = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS']);
    $shopRef = '76610113';
    $orderRef = 'FREEZE-REFRESH-1';

    foreach ([[$wtc, 'ID00UUL4Z'], [$citos, 'ID00XPBYZ']] as [$wh, $loc]) {
        MarketplaceWarehouseSync::query()->create([
            'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
            'shop_ref' => $shopRef,
            'platform_warehouse_id' => '0',
            'platform_location_id' => $loc,
            'platform_warehouse_name' => $wh->name,
            'warehouse_id' => $wh->id,
        ]);
    }

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'SHIPPED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'aria_warehouse_id' => $wtc->id,
        'platform_location_id' => 'ID00UUL4Z',
        'fulfilment_warehouse_frozen_at' => now()->subHour(),
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => (int) $shopRef,
        'external_order_sn' => $orderRef,
        'channel_status' => 'SHIPPED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_MATCHED,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderRef,
                        'item_list' => [
                            ['product_location_id' => ['ID00XPBYZ']],
                        ],
                    ],
                ],
            ],
        ],
    ]);

    $this->mock(\App\Services\Marketplace\ShopeeOrderShadowRecorder::class, function ($mock): void {
        $mock->shouldNotReceive('recordFromPush');
    });

    $result = app(OmnichannelPostSellShopeeWarehouseRefresher::class)->refreshForPost($order);

    $order->refresh();
    expect($result['error'])->toBeNull()
        ->and((int) $order->aria_warehouse_id)->toBe($wtc->id)
        ->and($order->platform_location_id)->toBe('ID00UUL4Z');
});
