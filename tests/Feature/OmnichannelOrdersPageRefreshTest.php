<?php

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Shopeesync;
use App\Models\User;
use App\Services\Marketplace\MarketplaceChannelOrderDetailEnricher;
use App\Services\Marketplace\MarketplaceChannelOrderWarehousePersist;
use App\Jobs\EnrichMarketplaceChannelOrderJob;
use App\Services\Marketplace\OmnichannelOrdersPageRefreshService;
use App\Services\Marketplace\ShopeeOrderShadowRecorder;
use App\Services\PermissionGenerator;
use Illuminate\Support\Facades\Bus;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    config(['marketplace.on_order.enabled' => false]);
    Bus::fake([EnrichMarketplaceChannelOrderJob::class]);
});

it('does not hydrate or enrich on orders index GET', function () {
    $admin = User::factory()->create();

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => 'INDEX-NO-HYDRATE-1',
        'shop_ref' => '76610113',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->mock(MarketplaceChannelOrderDetailEnricher::class, function ($mock): void {
        $mock->shouldNotReceive('enrichOrder');
    });
    $this->actingAs($admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'order_ref' => 'INDEX-NO-HYDRATE-1']))
        ->assertOk();
});

it('refresh data route updates shopee citos warehouse via shadow api path', function () {
    $admin = User::factory()->create();
    $shopRef = '76610113';
    $orderRef = '261203UH3RU99V';

    $citos = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS']);
    $wtc = Addrbook::factory()->warehouse()->create(['name' => 'Online - WTC']);

    foreach ([
        ['ID00UUL4Z', 'Online - WTC', $wtc->id],
        ['ID00XPBYZ', 'Store - CITOS', $citos->id],
    ] as [$loc, $label, $whId]) {
        MarketplaceWarehouseSync::query()->create([
            'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
            'shop_ref' => $shopRef,
            'platform_warehouse_id' => '0',
            'platform_location_id' => $loc,
            'platform_warehouse_name' => $label,
            'warehouse_id' => $whId,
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

    $this->mock(ShopeeOrderShadowRecorder::class, function ($mock) use ($shopRef, $orderRef): void {
        $mock->shouldReceive('recordFromPush')
            ->once()
            ->withArgs(fn ($shopId, $sn) => (int) $shopId === (int) $shopRef && $sn === $orderRef);
    });

    $this->mock(MarketplaceChannelOrderDetailEnricher::class, function ($mock) use ($order): void {
        $mock->shouldReceive('enrichOrder')
            ->once()
            ->withArgs(fn ($arg, $force) => $arg->id === $order->id && $force === true);
    });

    $this->actingAs($admin)
        ->post(route('omnichannel.orders.refresh-data'), [
            'ids' => [$order->id],
            'redirect' => ['view' => 'orders', 'order_ref' => $orderRef],
        ])
        ->assertRedirect(route('omnichannel.orders.index', ['view' => 'orders', 'order_ref' => $orderRef]))
        ->assertSessionHas('success');
});

it('leaves shopee warehouse empty on index when push omits pickup on multi-gudang shop', function () {
    $admin = User::factory()->create();
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Online - WTC']);
    $shopRef = '76610113';

    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => (int) $shopRef,
        'shopee_location_id' => 'ID00UUL4Z',
        'shopee_warehouse_id' => 1,
        'shopee_warehouse_name' => 'WTC',
    ]);

    Shopeesync::create([
        'warehouse_id' => Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS'])->id,
        'shop_id' => (int) $shopRef,
        'shopee_location_id' => 'ID00XPBYZ',
        'shopee_warehouse_id' => 2,
        'shopee_warehouse_name' => 'CITOS',
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => '261203NOLOC2',
        'shop_ref' => $shopRef,
        'order_status' => 'UNPAID',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    expect((int) $order->fresh()->aria_warehouse_id)->toBe(0);

    $html = $this->actingAs($admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'order_ref' => $order->order_ref]))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('data-testid="omnichannel-order-gudang-'.$order->id.'"')
        ->and($html)->not->toMatch('/data-testid="omnichannel-order-gudang-'.$order->id.'"[^>]*>[\s\S]*?Online - WTC/');
});

it('refresh data skips complete rows unless refresh_all', function () {
    $admin = User::factory()->create();
    $shopRef = '76610113';
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS']);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'ID00XPBYZ',
        'platform_warehouse_name' => 'Store - CITOS',
        'warehouse_id' => $warehouse->id,
    ]);

    $completeRef = 'COMPLETE-SKIP-1';
    $incompleteRef = 'INCOMPLETE-SKIP-1';

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => (int) $shopRef,
        'external_order_sn' => $completeRef,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_MATCHED,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'line_summary' => [['sku' => 'SKU-A', 'qty' => 1, 'amount' => 1000]],
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $completeRef,
                        'item_list' => [
                            ['product_location_id' => ['ID00XPBYZ'], 'model_sku' => 'SKU-A', 'model_quantity_purchased' => 1],
                        ],
                        'shipping_carrier' => 'JNE',
                    ],
                ],
            ],
        ],
    ]);

    $complete = MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $completeRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $warehouse->id,
        'platform_location_id' => 'ID00XPBYZ',
        'shipping_agent' => 'JNE',
        'detail_enriched_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $incomplete = MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $incompleteRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->mock(ShopeeOrderShadowRecorder::class, function ($mock) use ($incompleteRef): void {
        $mock->shouldReceive('recordFromPush')
            ->once()
            ->withArgs(fn ($shopId, $sn) => $sn === $incompleteRef);
    });

    $this->mock(MarketplaceChannelOrderDetailEnricher::class, function ($mock) use ($incomplete): void {
        $mock->shouldReceive('enrichOrder')
            ->once()
            ->withArgs(fn ($arg, $force) => $arg->id === $incomplete->id && $force === true);
    });

    $this->actingAs($admin)
        ->post(route('omnichannel.orders.refresh-data'), [
            'ids' => [$complete->id, $incomplete->id],
            'redirect' => ['view' => 'orders'],
        ])
        ->assertRedirect()
        ->assertSessionHas('success');
});

it('maps citos only when item_list pickup present after page refresh service', function () {
    $shopRef = '76610113';
    $orderRef = '261203CITOS1';
    $citos = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS']);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'ID00XPBYZ',
        'platform_warehouse_name' => 'Store - CITOS',
        'warehouse_id' => $citos->id,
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
                            ['product_location_id' => ['ID00XPBYZ']],
                        ],
                    ],
                ],
            ],
        ],
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->mock(ShopeeOrderShadowRecorder::class, function ($mock) use ($shopRef, $orderRef): void {
        $mock->shouldReceive('recordFromPush')->once();
    });

    app(OmnichannelOrdersPageRefreshService::class)->refreshOne($order);

    $order->refresh();
    expect((int) $order->aria_warehouse_id)->toBe($citos->id)
        ->and($order->platform_location_id)->toBe('ID00XPBYZ');
});