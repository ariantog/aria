<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Shopeesync;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Models\Omnichannel;
use App\Services\Marketplace\MarketplaceChannelOrderWarehousePersist;
use App\Services\Marketplace\MarketplaceListingStockPusher;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelOnOrderCrossChannelListingSync;
use App\Services\Marketplace\OmnichannelOnOrderListingSyncSettings;
use App\Services\Marketplace\OmnichannelSettingStore;
use App\Services\Marketplace\ShopeePushWebhookOnOrderApplicator;

beforeEach(function () {
    app(\App\Services\PermissionGenerator::class)->generateForModule('Omnichannel');
    config([
        'marketplace.on_order.enabled' => true,
        'marketplace.on_order.cross_channel_listing_sync' => false,
    ]);
});

it('excludes origin and peer domestic shopee from cross channel listing targets', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();

    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $warehouse->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '10',
        'platform_location_id' => 'ORIGIN',
        'platform_warehouse_id' => '1',
    ]);
    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $warehouse->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '20',
        'platform_location_id' => 'PEER-ID',
        'platform_warehouse_id' => '2',
    ]);
    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $warehouse->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => 'tiktok-a',
        'shop_cipher' => 'cipher',
        'platform_warehouse_id' => 'wh1',
    ]);

    /** @var OmnichannelOnOrderCrossChannelListingSync $sync */
    $sync = app(OmnichannelOnOrderCrossChannelListingSync::class);
    $targets = $sync->targetsAfterReserve(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        '10',
        $warehouse->id,
    );
    $keys = collect($targets)->map(fn ($t) => strtolower((string) $t['channel']).':'.($t['shop_ref'] ?? ''))->all();

    expect($keys)->toContain('tiktok:tiktok-a')
        ->and($keys)->not->toContain('shopee:10')
        ->and($keys)->not->toContain('shopee:20');
});

it('tiktok origin includes shopee shops but excludes originating tiktok shop', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();

    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $warehouse->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '99',
        'platform_location_id' => 'ID',
        'platform_warehouse_id' => '1',
    ]);
    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $warehouse->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => 'origin-tiktok',
        'shop_cipher' => 'c1',
        'platform_warehouse_id' => 'w1',
    ]);
    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $warehouse->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => 'other-tiktok',
        'shop_cipher' => 'c2',
        'platform_warehouse_id' => 'w2',
    ]);

    $sync = app(OmnichannelOnOrderCrossChannelListingSync::class);
    $targets = $sync->targetsAfterReserve(
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'origin-tiktok',
        $warehouse->id,
    );
    $keys = collect($targets)->map(fn ($t) => strtolower((string) $t['channel']).':'.($t['shop_ref'] ?? ''))->all();

    expect($keys)->toContain('shopee:99')
        ->and($keys)->toContain('tiktok:other-tiktok')
        ->and($keys)->not->toContain('tiktok:origin-tiktok');
});

it('settings gate disables cross channel push after domestic shopee reserve', function () {
    config(['marketplace.on_order.cross_channel_listing_sync' => true]);

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'SKU-CROSS-OFF', 'shopee_item_id' => 88001, 'shopee_model_id' => 88002]);

    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 55,
        'shopee_location_id' => 'LOC-55',
        'shopee_warehouse_id' => 55,
        'shopee_warehouse_name' => 'WH55',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 30,
        'on_order' => 0,
    ]);

    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC,
        '0',
    );

    $pusher = Mockery::mock(MarketplaceListingStockPusher::class);
    $pusher->shouldNotReceive('pushOnOrderCrossChannelTarget');
    app()->instance(MarketplaceListingStockPusher::class, $pusher);

    app(ShopeePushWebhookOnOrderApplicator::class)->applyFromShopeeContext(
        55,
        'DOM-SHP-NO-LIST',
        'PROCESSED',
        [
            'item_list' => [
                [
                    'model_sku' => 'SKU-CROSS-OFF',
                    'item_id' => 88001,
                    'model_id' => 88002,
                    'model_quantity_purchased' => 1,
                ],
            ],
        ],
        null,
        $warehouse->id,
    );
});

it('runs cross channel push when settings enabled', function () {
    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC,
        '1',
    );

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'SKU-TTS-CROSS']);
    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $warehouse->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => 'peer-tiktok',
        'shop_cipher' => 'cipher',
        'platform_warehouse_id' => 'w1',
    ]);

    $pusher = Mockery::mock(MarketplaceListingStockPusher::class);
    $pusher->shouldReceive('pushOnOrderCrossChannelTarget')->once()->andReturn([
        'pushed' => 1,
        'skipped' => 0,
        'errors' => [],
    ]);
    app()->instance(MarketplaceListingStockPusher::class, $pusher);

    app(OmnichannelOnOrderCrossChannelListingSync::class)->pushAfterReserve(
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'origin-tiktok',
        $warehouse->id,
        [(int) $item->id],
        'TTS-CROSS-ORDER',
    );
});

it('does not push listing on duplicate reserve attempt', function () {
    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC,
        '1',
    );

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'SKU-DUP', 'shopee_item_id' => 88101, 'shopee_model_id' => 88102]);
    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 66,
        'shopee_location_id' => 'L66',
        'shopee_warehouse_id' => 66,
        'shopee_warehouse_name' => 'WH66',
    ]);
    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $warehouse->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => 'peer-tts',
        'shop_cipher' => 'c',
        'platform_warehouse_id' => 'w1',
    ]);
    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    $pusher = Mockery::mock(MarketplaceListingStockPusher::class);
    $pusher->shouldReceive('pushOnOrderCrossChannelTarget')->once()->andReturn([
        'pushed' => 0,
        'skipped' => 1,
        'errors' => [],
    ]);
    app()->instance(MarketplaceListingStockPusher::class, $pusher);

    $applicator = app(ShopeePushWebhookOnOrderApplicator::class);
    $lines = [[
        'model_sku' => 'SKU-DUP',
        'item_id' => 88101,
        'model_id' => 88102,
        'model_quantity_purchased' => 1,
    ]];

    $applicator->applyFromShopeeContext(66, 'DUP-RES', 'PROCESSED', ['item_list' => $lines], null, $warehouse->id);
    $applicator->applyFromShopeeContext(66, 'DUP-RES', 'PROCESSED', ['item_list' => $lines], null, $warehouse->id);
});

it('does not push after pickup realign when realign listing toggle is off', function () {
    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC,
        '1',
    );

    $oldWarehouse = Addrbook::factory()->warehouse()->create();
    $newWarehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'SKU-REALIGN-OFF']);

    $pusher = Mockery::mock(MarketplaceListingStockPusher::class);
    $pusher->shouldNotReceive('pushOnOrderCrossChannelTarget');
    app()->instance(MarketplaceListingStockPusher::class, $pusher);

    app(OmnichannelOnOrderCrossChannelListingSync::class)->pushAfterPickupRealign(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        '55',
        $oldWarehouse->id,
        $newWarehouse->id,
        [(int) $item->id],
        'REALIGN-LIST-OFF',
    );
});

it('pushes both warehouses after pickup realign when toggles enabled', function () {
    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC,
        '1',
    );
    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC_SHOPEE_PICKUP_REALIGN,
        '1',
    );

    $oldWarehouse = Addrbook::factory()->warehouse()->create();
    $newWarehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'SKU-REALIGN-ON']);

    foreach ([$oldWarehouse, $newWarehouse] as $warehouse) {
        MarketplaceWarehouseSync::query()->create([
            'warehouse_id' => $warehouse->id,
            'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            'shop_ref' => 'peer-'.$warehouse->id,
            'shop_cipher' => 'cipher-'.$warehouse->id,
            'platform_warehouse_id' => 'w-'.$warehouse->id,
        ]);
    }

    $pusher = Mockery::mock(MarketplaceListingStockPusher::class);
    $pusher->shouldReceive('pushOnOrderCrossChannelTarget')->twice()->andReturn([
        'pushed' => 1,
        'skipped' => 0,
        'errors' => [],
    ]);
    app()->instance(MarketplaceListingStockPusher::class, $pusher);

    app(OmnichannelOnOrderCrossChannelListingSync::class)->pushAfterPickupRealign(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        '77',
        $oldWarehouse->id,
        $newWarehouse->id,
        [(int) $item->id],
        'REALIGN-LIST-ON',
    );
});

it('does not listing sync on shopee pickup realign persist when realign toggle off', function () {
    config(['marketplace.on_order.enabled' => true]);
    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC,
        '1',
    );

    $wtc = Addrbook::factory()->warehouse()->create(['name' => 'Online - WTC']);
    $citos = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS']);
    $orderRef = '261210REALIGN-LIST-OFF';

    foreach ([[$wtc, 'ID00UUL4Z'], [$citos, 'ID00XPBYZ']] as [$wh, $loc]) {
        Shopeesync::create([
            'warehouse_id' => $wh->id,
            'shop_id' => 0,
            'shopee_location_id' => $loc,
            'shopee_warehouse_id' => $loc === 'ID00UUL4Z' ? 1497 : 100028423,
            'shopee_warehouse_name' => $loc === 'ID00UUL4Z' ? 'WTC' : 'CITOS',
        ]);
    }

    $item = Item::factory()->create(['code' => 'REALIGN-LIST-SKU']);
    WarehouseItem::create([
        'warehouse_id' => $wtc->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 1,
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
        'qty' => 1,
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '76610113',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'platform_location_id' => 'ID00UUL4Z',
        'aria_warehouse_id' => $wtc->id,
    ]);

    $pusher = Mockery::mock(MarketplaceListingStockPusher::class);
    $pusher->shouldNotReceive('pushOnOrderCrossChannelTarget');
    app()->instance(MarketplaceListingStockPusher::class, $pusher);

    app(MarketplaceChannelOrderWarehousePersist::class)->persistFromDetail($order, [
        'item_list' => [
            ['product_location_id' => ['ID00XPBYZ']],
        ],
    ]);
});

it('listing syncs both warehouses on shopee pickup realign persist when realign toggle on', function () {
    config(['marketplace.on_order.enabled' => true]);
    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC,
        '1',
    );
    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC_SHOPEE_PICKUP_REALIGN,
        '1',
    );

    $wtc = Addrbook::factory()->warehouse()->create(['name' => 'Online - WTC']);
    $citos = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS']);
    $orderRef = '261210REALIGN-LIST-ON';

    foreach ([[$wtc, 'ID00UUL4Z'], [$citos, 'ID00XPBYZ']] as [$wh, $loc]) {
        Shopeesync::create([
            'warehouse_id' => $wh->id,
            'shop_id' => 0,
            'shopee_location_id' => $loc,
            'shopee_warehouse_id' => $loc === 'ID00UUL4Z' ? 1497 : 100028423,
            'shopee_warehouse_name' => $loc === 'ID00UUL4Z' ? 'WTC' : 'CITOS',
        ]);
        MarketplaceWarehouseSync::query()->create([
            'warehouse_id' => $wh->id,
            'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            'shop_ref' => 'tts-'.$wh->id,
            'shop_cipher' => 'c-'.$wh->id,
            'platform_warehouse_id' => 'w-'.$wh->id,
        ]);
    }

    $item = Item::factory()->create(['code' => 'REALIGN-LIST-SKU-ON']);
    WarehouseItem::create([
        'warehouse_id' => $wtc->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 1,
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
        'qty' => 1,
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '76610113',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'platform_location_id' => 'ID00UUL4Z',
        'aria_warehouse_id' => $wtc->id,
    ]);

    $pusher = Mockery::mock(MarketplaceListingStockPusher::class);
    $pusher->shouldReceive('pushOnOrderCrossChannelTarget')->twice()->andReturn([
        'pushed' => 1,
        'skipped' => 0,
        'errors' => [],
    ]);
    app()->instance(MarketplaceListingStockPusher::class, $pusher);

    app(MarketplaceChannelOrderWarehousePersist::class)->persistFromDetail($order, [
        'item_list' => [
            ['product_location_id' => ['ID00XPBYZ']],
        ],
    ]);
});

it('saves on order cross channel listing toggle from fulfillment settings', function () {
    $user = User::factory()->create(['id' => 901]);
    $user->givePermissionTo([
        Omnichannel::getPermissions()['settings'],
        Omnichannel::getPermissions()['settings-edit'],
    ]);

    $this->actingAs($user)
        ->post(route('omnichannel.settings.on-order-listing-sync.update'), [
            'on_order_cross_channel_listing_sync' => '1',
            'on_order_cross_channel_listing_sync_shopee_pickup_realign' => '1',
        ])
        ->assertRedirect(route('omnichannel.settings.index', ['tab' => 'fulfillment']));

    expect(app(OmnichannelSettingStore::class)->getString(
        OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC,
    ))->toBe('1')
        ->and(app(OmnichannelSettingStore::class)->getString(
            OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC_SHOPEE_PICKUP_REALIGN,
        ))->toBe('1')
        ->and(app(OmnichannelOnOrderListingSyncSettings::class)->crossChannelEnabled())->toBeTrue()
        ->and(app(OmnichannelOnOrderListingSyncSettings::class)->pickupRealignCrossChannelEnabled())->toBeTrue();
});