<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Shopeesync;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Models\Omnichannel;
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
        'marketplace.listing_push.allowlist_item_ids' => [],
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

it('saves on order cross channel listing toggle from fulfillment settings', function () {
    $user = User::factory()->create(['id' => 901]);
    $user->givePermissionTo([
        Omnichannel::getPermissions()['settings'],
        Omnichannel::getPermissions()['settings-edit'],
    ]);

    $this->actingAs($user)
        ->post(route('omnichannel.settings.on-order-listing-sync.update'), [
            'on_order_cross_channel_listing_sync' => '1',
        ])
        ->assertRedirect(route('omnichannel.settings.index', ['tab' => 'fulfillment']));

    expect(app(OmnichannelSettingStore::class)->getString(
        OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC,
    ))->toBe('1')
        ->and(app(OmnichannelOnOrderListingSyncSettings::class)->crossChannelEnabled())->toBeTrue();
});