<?php

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
use App\Models\Shopeesync;
use App\Models\User;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher;
use App\Services\Marketplace\OmnichannelReadyToShipClearService;
use App\Services\PermissionGenerator;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');

    $paths = [
        'database/migrations/2026_11_24_220000_add_awb_document_ready_columns_to_marketplace_channel_orders.php',
        'database/migrations/2026_12_05_180000_add_awb_scan_columns_to_marketplace_channel_orders.php',
        'database/migrations/2026_12_05_200000_add_ready_to_ship_cleared_columns_to_marketplace_channel_orders.php',
        'database/migrations/2026_12_03_140000_add_ops_bucket_and_kpi_flags_to_marketplace_channel_orders.php',
        'database/migrations/2026_12_24_160000_add_workflow_status_columns_to_marketplace_channel_orders.php',
    ];
    foreach ($paths as $path) {
        $this->artisan('migrate', ['--path' => $path]);
    }
});

it('removes shopee order from ready_to_ship ops bucket after clear', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::query()->create([
        'shop_id' => 88001,
        'warehouse_id' => $warehouse->id,
        'shopee_location_id' => 'LOC-CLR',
        'shopee_warehouse_id' => 88001,
        'shopee_warehouse_name' => 'CLR WH',
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'RTS-CLEAR-1',
        'shop_ref' => '88001',
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $warehouse->id,
        'awb_document_requested_at' => now()->subHour(),
        'awb_document_ready_at' => now(),
        'awb_printed_at' => now(),
        'awb_scanned_at' => now(),
        'awb_scanned_by' => $user->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    expect($order->workflow_status)->toBe('ready_to_ship')
        ->and($ops->resolveOpsBucketCodeForOrder($order->fresh()))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.clear-ready-to-ship', ['channel' => 'shopee', 'orderRef' => 'RTS-CLEAR-1']))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    expect($order->ready_to_ship_cleared_at)->not->toBeNull()
        ->and($order->ready_to_ship_cleared_by)->toBe($user->id)
        ->and($ops->resolveOpsBucketCodeForOrder($order))->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);

    expect($order->ops_bucket_code)->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);

    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP,
        ]))
        ->assertSuccessful()
        ->assertSee('RTS-CLEAR-1', false);
});

it('keeps tiktok order in ready_to_ship after sudah diserahkan kurir', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'TT-RTS-CLEAR-1',
        'shop_ref' => 'shop-tt-1',
        'order_status' => 'AWAITING_COLLECTION',
        'awb_scanned_at' => now(),
        'awb_scanned_by' => $user->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    expect($ops->resolveOpsBucketCodeForOrder($order->fresh()))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.clear-ready-to-ship', ['channel' => 'tiktok', 'orderRef' => 'TT-RTS-CLEAR-1']))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    expect($order->ready_to_ship_cleared_at)->not->toBeNull()
        ->and($order->ready_to_ship_cleared_by)->toBe($user->id)
        ->and($ops->resolveOpsBucketCodeForOrder($order))->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);

    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP,
        ]))
        ->assertSuccessful()
        ->assertSee('TT-RTS-CLEAR-1', false);
});

it('clears tokopedia URL channel for tiktok storage row', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'commerce_platform' => 'TOKOPEDIA',
        'order_ref' => 'TP-RTS-CLEAR-1',
        'shop_ref' => 'shop-tp-1',
        'order_status' => 'AWAITING_COLLECTION',
        'awb_scanned_at' => now(),
        'awb_scanned_by' => $user->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.clear-ready-to-ship', ['channel' => 'tokopedia', 'orderRef' => 'TP-RTS-CLEAR-1']))
        ->assertRedirect()
        ->assertSessionHas('success');
});

it('resolves tokopedia in_transit with handoff to siap kirim not need_awb_print', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'commerce_platform' => 'TOKOPEDIA',
        'order_ref' => '587580447102895996',
        'shop_ref' => 'shop-tp-stale',
        'order_status' => 'IN_TRANSIT',
        'awb_document_requested_at' => now()->subHour(),
        'awb_document_ready_at' => now(),
        'awb_printed_at' => null,
        'ready_to_ship_cleared_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    MarketplaceChannelOrder::query()->whereKey($order->id)->update([
        'ops_bucket_code' => MarketplaceChannelOrderOpsBucket::BUCKET_NEED_AWB_PRINT,
    ]);
    $order->refresh();

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    expect($ops->resolveOpsBucketCodeForOrder($order))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);

    app(OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($order->fresh());
    $order->refresh();

    expect($order->ops_bucket_code)->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);

    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP,
        ]))
        ->assertSuccessful()
        ->assertSee('587580447102895996', false);
});

it('qualifies for clear when stored ops bucket is ready_to_ship but live status is in transit', function () {
    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'commerce_platform' => 'TOKOPEDIA',
        'order_ref' => '587580447102895996-RTS',
        'shop_ref' => 'shop-tp-stale',
        'order_status' => 'IN_TRANSIT',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    MarketplaceChannelOrder::query()->whereKey($order->id)->update([
        'ops_bucket_code' => MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP,
    ]);
    $order->refresh();

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    expect($order->workflow_status)->toBe('ready_to_process')
        ->and($ops->resolveOpsBucketCodeForOrder($order))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED);

    expect(app(OmnichannelReadyToShipClearService::class)->qualifiesForClear($order))->toBeTrue();
});

it('clears tokopedia row stuck on ready_to_ship tab with in_transit status', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'commerce_platform' => 'TOKOPEDIA',
        'order_ref' => 'TP-STALE-RTS-1',
        'shop_ref' => 'shop-tp-stale-2',
        'order_status' => 'IN_TRANSIT',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    MarketplaceChannelOrder::query()->whereKey($order->id)->update([
        'ops_bucket_code' => MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP,
    ]);

    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP,
        ]))
        ->assertSuccessful()
        ->assertDontSee('TP-STALE-RTS-1', false);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.clear-ready-to-ship', ['channel' => 'tokopedia', 'orderRef' => 'TP-STALE-RTS-1']))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    $ops = app(MarketplaceChannelOrderOpsBucket::class);

    expect($order->ready_to_ship_cleared_at)->not->toBeNull()
        ->and($order->ops_bucket_code)->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP)
        ->and($ops->resolveOpsBucketCodeForOrder($order))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);

    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP,
        ]))
        ->assertSuccessful()
        ->assertSee('TP-STALE-RTS-1', false);
});

it('clears tiktok row with stale ready_to_ship ops bucket and in_transit status', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'TT-STALE-RTS-1',
        'shop_ref' => 'shop-tt-stale',
        'order_status' => 'IN_TRANSIT',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    MarketplaceChannelOrder::query()
        ->where('order_ref', 'TT-STALE-RTS-1')
        ->update(['ops_bucket_code' => MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP]);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.clear-ready-to-ship', ['channel' => 'tiktok', 'orderRef' => 'TT-STALE-RTS-1']))
        ->assertRedirect()
        ->assertSessionHas('success');
});

it('clears legacy old order without awb outside ready_to_ship tab', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    config(['marketplace.ready_to_ship_clear.legacy_handoff_min_age_days' => 7]);

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => '261203UPN7XP6R',
        'shop_ref' => '88002',
        'order_status' => 'TO_RETURN',
        'marketplace_ordered_at' => now()->subDays(30),
        'last_event_at' => now()->subDays(5),
        'first_received_at' => now()->subDays(30),
    ]);

    MarketplaceChannelOrder::query()->whereKey($order->id)->update([
        'ops_bucket_code' => 'other',
    ]);

    $clearService = app(OmnichannelReadyToShipClearService::class);
    expect($clearService->qualifiesForLegacyCourierHandoff($order->fresh()))->toBeTrue()
        ->and($clearService->qualifiesForClear($order->fresh()))->toBeTrue();

    $this->actingAs($user)
        ->post(route('omnichannel.orders.clear-ready-to-ship', [
            'channel' => 'shopee',
            'orderRef' => '261203UPN7XP6R',
        ]))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    expect($order->ready_to_ship_cleared_at)->not->toBeNull();
});

it('qualifies legacy handoff when minta awb was requested but no resi or label', function () {
    config(['marketplace.ready_to_ship_clear.legacy_handoff_min_age_days' => 7]);

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => '261203UPN7XP6R-MINTA',
        'order_status' => 'TO_RETURN',
        'marketplace_ordered_at' => now()->subDays(30),
        'last_event_at' => now()->subDays(5),
        'first_received_at' => now()->subDays(30),
        'awb_document_requested_at' => now()->subDays(20),
        'awb_document_ready_at' => null,
        'awb_printed_at' => null,
        'tracking_number' => null,
    ]);

    $policy = app(\App\Services\Marketplace\OmnichannelLegacyCourierHandoffPolicy::class);
    expect($policy->orderHasMaterialAwbTrail($order))->toBeFalse()
        ->and(app(OmnichannelReadyToShipClearService::class)->qualifiesForLegacyCourierHandoff($order))->toBeTrue();
});

it('bulk clears legacy TO_RETURN row like 261203UPN7XP6R', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    config(['marketplace.ready_to_ship_clear.legacy_handoff_min_age_days' => 7]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => '261203UPN7XP6R',
        'shop_ref' => '88002',
        'order_status' => 'TO_RETURN',
        'marketplace_ordered_at' => now()->subDays(30),
        'last_event_at' => now()->subDays(5),
        'awb_document_requested_at' => now()->subDays(25),
        'first_received_at' => now()->subDays(30),
    ]);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.bulk-clear-ready-to-ship'), [
            'rows' => [
                ['channel' => 'shopee', 'order_ref' => '261203UPN7XP6R', 'shop_ref' => '88002'],
            ],
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(MarketplaceChannelOrder::query()->where('order_ref', '261203UPN7XP6R')->value('ready_to_ship_cleared_at'))
        ->not->toBeNull();
});

it('qualifies TO_RETURN 261203UPN7XP6R without 14 day wait when no material awb', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    config(['marketplace.ready_to_ship_clear.legacy_handoff_min_age_days' => 14]);

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => '261203UPN7XP6R',
        'shop_ref' => '88002',
        'order_status' => 'TO_RETURN',
        'marketplace_ordered_at' => now()->subDays(5),
        'last_event_at' => now()->subDays(2),
        'first_received_at' => now()->subDays(5),
        'awb_document_requested_at' => now()->subDays(4),
    ]);

    MarketplaceChannelOrder::query()->whereKey($order->id)->update([
        'ops_bucket_code' => 'other',
    ]);
    $order->refresh();

    $clearService = app(OmnichannelReadyToShipClearService::class);
    expect($clearService->qualifiesForLegacyCourierHandoff($order))->toBeTrue()
        ->and($clearService->qualifiesForClear($order))->toBeTrue();

    $this->actingAs($user)
        ->post(route('omnichannel.orders.bulk-clear-ready-to-ship'), [
            'rows' => [
                ['channel' => 'shopee', 'order_ref' => '261203UPN7XP6R', 'shop_ref' => '88002'],
            ],
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($order->fresh()->ready_to_ship_cleared_at)->not->toBeNull();
});

it('succeeds idempotently when order already handoff cleared', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'RTS-ALREADY-HANDOFF',
        'order_status' => 'TO_RETURN',
        'ready_to_ship_cleared_at' => now()->subDay(),
        'ready_to_ship_cleared_by' => $user->id,
        'marketplace_ordered_at' => now()->subDays(5),
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(5),
    ]);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.bulk-clear-ready-to-ship'), [
            'rows' => [
                ['channel' => 'shopee', 'order_ref' => 'RTS-ALREADY-HANDOFF'],
            ],
        ])
        ->assertRedirect()
        ->assertSessionHas('success');
});

it('clears tiktok order already in transit with awb trail without siap kirim tab membership', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => '587641397936358981',
        'shop_ref' => 'shop-tt-shipped',
        'order_status' => 'IN_TRANSIT',
        'tracking_number' => 'JX123456789ID',
        'awb_document_ready_at' => now()->subHours(2),
        'awb_scanned_at' => now()->subHours(3),
        'awb_scanned_by' => $user->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    MarketplaceChannelOrder::query()->whereKey($order->id)->update([
        'ops_bucket_code' => MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT,
    ]);

    $clearService = app(OmnichannelReadyToShipClearService::class);
    expect($order->fresh()->workflow_status)->toBe('ready_to_ship')
        ->and($clearService->qualifiesForPlatformShippedHandoff($order->fresh()))->toBeFalse()
        ->and($clearService->qualifiesForClear($order->fresh()))->toBeTrue()
        ->and($clearService->qualifiesForLegacyCourierHandoff($order->fresh()))->toBeFalse();

    $this->actingAs($user)
        ->post(route('omnichannel.orders.clear-ready-to-ship', [
            'channel' => 'tiktok',
            'orderRef' => '587641397936358981',
        ]))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($order->fresh()->ready_to_ship_cleared_at)->not->toBeNull();
});

it('clears tokopedia row already in transit with awb trail', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'commerce_platform' => 'TOKOPEDIA',
        'order_ref' => '587641397936358981',
        'shop_ref' => 'shop-tp-shipped',
        'order_status' => 'IN_TRANSIT',
        'tracking_number' => 'JX123456789ID',
        'awb_document_ready_at' => now()->subHours(2),
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    MarketplaceChannelOrder::query()->whereKey($order->id)->update([
        'ops_bucket_code' => MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT,
    ]);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.clear-ready-to-ship', [
            'channel' => 'tokopedia',
            'orderRef' => '587641397936358981',
        ]))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($order->fresh()->ready_to_ship_cleared_at)->not->toBeNull();
});

it('clears shopee order already shipped with awb printed', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => '587641397936358981-SHOPEE',
        'shop_ref' => '88099',
        'order_status' => 'SHIPPED',
        'awb_printed_at' => now()->subDay(),
        'tracking_number' => 'SPX987654321',
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(2),
    ]);

    MarketplaceChannelOrder::query()->whereKey($order->id)->update([
        'ops_bucket_code' => MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT,
    ]);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.bulk-clear-ready-to-ship'), [
            'rows' => [
                ['channel' => 'shopee', 'order_ref' => '587641397936358981-SHOPEE'],
            ],
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($order->fresh()->ready_to_ship_cleared_at)->not->toBeNull();
});

it('still requires min age for young processed shopee without return status', function () {
    config(['marketplace.ready_to_ship_clear.legacy_handoff_min_age_days' => 14]);

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'YOUNG-PROCESSED',
        'order_status' => 'PROCESSED',
        'marketplace_ordered_at' => now()->subDays(3),
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(3),
    ]);

    expect(app(OmnichannelReadyToShipClearService::class)->qualifiesForLegacyCourierHandoff($order))->toBeFalse();
});

it('sets post_sell_shipped after legacy handoff on TO_RETURN', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $paths = [
        'database/migrations/2026_12_03_120000_add_post_sell_flags_to_marketplace_channel_orders.php',
        'database/migrations/2026_12_03_140000_add_ops_bucket_and_kpi_flags_to_marketplace_channel_orders.php',
    ];
    foreach ($paths as $path) {
        $this->artisan('migrate', ['--path' => $path]);
    }

    config(['marketplace.ready_to_ship_clear.legacy_handoff_min_age_days' => 7]);

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'LEGACY-POST-SELL-1',
        'order_status' => 'TO_RETURN',
        'marketplace_ordered_at' => now()->subDays(30),
        'last_event_at' => now()->subDays(5),
        'first_received_at' => now()->subDays(30),
        'post_sell_shipped' => false,
    ]);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.clear-ready-to-ship', [
            'channel' => 'shopee',
            'orderRef' => 'LEGACY-POST-SELL-1',
        ]))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    expect((bool) $order->post_sell_shipped)->toBeTrue();
});

it('rejects legacy handoff when order has awb printed', function () {
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'LEGACY-WITH-AWB',
        'order_status' => 'SHIPPED',
        'marketplace_ordered_at' => now()->subDays(30),
        'awb_printed_at' => now()->subDays(20),
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(30),
    ]);

    expect(app(OmnichannelReadyToShipClearService::class)->qualifiesForLegacyCourierHandoff($order))->toBeFalse();
});

it('allows legacy handoff on TO_RETURN with awb when native sell never posted', function () {
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'TO-RETURN-AWB-HANDOFF',
        'order_status' => 'TO_RETURN',
        'posted_transaction_id' => 0,
        'marketplace_ordered_at' => now()->subDays(3),
        'awb_printed_at' => now()->subDays(2),
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(3),
    ]);

    expect(app(OmnichannelReadyToShipClearService::class)->qualifiesForLegacyCourierHandoff($order))->toBeTrue();
});

it('rejects legacy handoff when tracking number exists on non-return status', function () {
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'LEGACY-WITH-RESI',
        'order_status' => 'PROCESSED',
        'marketplace_ordered_at' => now()->subDays(30),
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(30),
        'tracking_number' => 'SPX123456789',
    ]);

    expect(app(OmnichannelReadyToShipClearService::class)->qualifiesForLegacyCourierHandoff($order))->toBeFalse();
});

it('allows legacy handoff on TO_RETURN even when tracking number exists without native sell', function () {
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'TO-RETURN-WITH-RESI',
        'order_status' => 'TO_RETURN',
        'posted_transaction_id' => 0,
        'marketplace_ordered_at' => now()->subDays(5),
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(5),
        'tracking_number' => 'SPX123456789',
    ]);

    expect(app(OmnichannelReadyToShipClearService::class)->qualifiesForLegacyCourierHandoff($order))->toBeTrue();
});

it('clears stale shopee siap proses without scan and moves to siap kirim', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'RTS-NO-SCAN',
        'shop_ref' => '88001',
        'order_status' => 'READY_TO_SHIP',
        'awb_document_requested_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    expect($ops->resolveOpsBucketCodeForOrder($order))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.clear-ready-to-ship', ['channel' => 'shopee', 'orderRef' => 'RTS-NO-SCAN']))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    expect($order->ready_to_ship_cleared_at)->not->toBeNull()
        ->and($ops->resolveOpsBucketCodeForOrder($order))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP)
        ->and($order->ops_bucket_code)->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);

    $readyQuery = MarketplaceChannelOrder::query();
    $ops->applyOpsBucketFilter(
        $readyQuery,
        MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP,
        'shopee',
        false,
    );
    expect($readyQuery->where('order_ref', 'RTS-NO-SCAN')->exists())->toBeTrue();
});

it('clears stale tiktok awaiting shipment without scan via bulk into siap kirim', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'TT-STALE-UNPROC-1',
        'shop_ref' => 'shop-tt-1',
        'order_status' => 'AWAITING_SHIPMENT',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.bulk-clear-ready-to-ship'), [
            'rows' => [
                ['channel' => 'tiktok', 'order_ref' => 'TT-STALE-UNPROC-1'],
            ],
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    expect($ops->resolveOpsBucketCodeForOrder($order))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);

    $readyQuery = MarketplaceChannelOrder::query();
    $ops->applyOpsBucketFilter(
        $readyQuery,
        MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP,
        'tiktok',
        false,
    );
    expect($readyQuery->where('order_ref', 'TT-STALE-UNPROC-1')->exists())->toBeTrue();
});

it('clears stale tokopedia awaiting collection without scan to siap kirim', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'commerce_platform' => 'TOKOPEDIA',
        'order_ref' => '587641397936358981-STALE',
        'shop_ref' => 'shop-tp-unproc',
        'order_status' => 'AWAITING_COLLECTION',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.clear-ready-to-ship', [
            'channel' => 'tokopedia',
            'orderRef' => '587641397936358981-STALE',
        ]))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    expect($ops->resolveOpsBucketCodeForOrder($order))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);
});

it('bulk handoffs tiktok awaiting shipment with awb printed and partial resi like production gojek row', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => '587641397936358981',
        'shop_ref' => 'shop-tt-citos',
        'order_status' => 'AWAITING_SHIPMENT',
        'shipping_agent' => 'GoSend Instant',
        'tracking_number' => 'GK-1-9019829289',
        'awb_printed_at' => now()->subHours(4),
        'awb_document_requested_at' => now()->subHours(5),
        'awb_document_ready_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    MarketplaceChannelOrder::query()->whereKey($order->id)->update([
        'ops_bucket_code' => MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP,
    ]);

    $clearService = app(OmnichannelReadyToShipClearService::class);
    expect($clearService->qualifiesForClear($order->fresh()))->toBeTrue();

    $this->actingAs($user)
        ->post(route('omnichannel.orders.bulk-clear-ready-to-ship'), [
            'rows' => [
                ['channel' => 'tiktok', 'order_ref' => '587641397936358981', 'shop_ref' => 'shop-tt-citos'],
            ],
        ])
        ->assertRedirect()
        ->assertSessionHas('success')
        ->assertSessionMissing('warning');

    $order->refresh();
    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    expect($order->ready_to_ship_cleared_at)->not->toBeNull()
        ->and($ops->resolveOpsBucketCodeForOrder($order))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);
});

it('bulk handoffs tiktok row already marked dalam pengiriman without awb download errors', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => '587641397936358981',
        'shop_ref' => 'shop-tt-citos',
        'order_status' => 'AWAITING_SHIPMENT',
        'tracking_number' => 'GK-1-9019829289',
        'ready_to_ship_cleared_at' => now()->subHour(),
        'ready_to_ship_cleared_by' => $user->id,
        'awb_printed_at' => now()->subHours(2),
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.bulk-clear-ready-to-ship'), [
            'rows' => [
                ['channel' => 'tiktok', 'order_ref' => '587641397936358981'],
            ],
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($order->fresh()->ready_to_ship_cleared_at)->not->toBeNull();
});

it('puts completed platform status into siap kirim when handoff before sell post', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'TT-COMPLETED-HANDOFF',
        'shop_ref' => 'shop-tt-comp',
        'order_status' => 'COMPLETED',
        'last_event_at' => now(),
        'first_received_at' => now()->subWeek(),
    ]);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.clear-ready-to-ship', [
            'channel' => 'tiktok',
            'orderRef' => 'TT-COMPLETED-HANDOFF',
        ]))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    expect($ops->resolveOpsBucketCodeForOrder($order))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);
});
