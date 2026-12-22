<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Omnichannel;
use App\Models\Setting;
use App\Models\ShopeeFlexiShop;
use App\Models\Shopeesync;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\JubelioService;
use App\Services\Marketplace\MarketplaceListingStockPusher;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelFlexiStagingMovePostSyncSettings;
use App\Services\Marketplace\OmnichannelSettingStore;
use App\Services\Marketplace\ShopeeFlexiAwbStagingMoveCoordinator;
use App\Services\Marketplace\ShopeeFlexiOnOrderListingSync;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;

beforeEach(function () {
    config(['marketplace.on_order.enabled' => true]);
    User::factory()->create();
});

function flexiPostSyncSetup(): array
{
    ShopeeFlexiShop::query()->create([
        'shop_id' => 9999,
        'invoice_prefix' => 'SPMY',
        'direct_order_ingest' => true,
    ]);

    $pickup = Addrbook::factory()->warehouse()->create(['name' => 'MY Pickup Post Sync']);
    $staging = Addrbook::factory()->warehouse()->create(['name' => 'FLEXI Staging Post Sync', 'arrangement_enabled' => true]);
    $item = Item::factory()->create([
        'code' => 'SKU-FLEXI-POST-SYNC',
        'price' => 50000,
        'shopee_item_id' => 88060001,
        'shopee_model_id' => 88060002,
        'jubelio_item_id' => 88001,
    ]);

    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_FLEXI_STAGING_WAREHOUSE_ID,
        (string) $staging->id,
    );

    foreach ([$pickup, $staging] as $wh) {
        WarehouseItem::create([
            'warehouse_id' => $wh->id,
            'warehouse_type' => $wh->type,
            'item_id' => $item->id,
            'quantity' => 25,
            'on_order' => 0,
        ]);
        Jubeliosync::create([
            'jubelio_store_id' => 1,
            'jubelio_store_name' => 'Store',
            'jubelio_location_id' => 100 + (int) $wh->id,
            'jubelio_location_name' => 'Jubelio '.$wh->name,
            'warehouse_id' => $wh->id,
            'customer_id' => Addrbook::factory()->create(['type' => Addrbook::TYPE_CUSTOMER])->id,
            'bin_id' => 1,
        ]);
    }

    Shopeesync::create([
        'warehouse_id' => $pickup->id,
        'shop_id' => 9999,
        'shopee_location_id' => 'MY-WH',
        'shopee_warehouse_id' => 701,
        'shopee_warehouse_name' => 'MY',
    ]);

    return compact('pickup', 'staging', 'item');
}

function fakeJubelioForFlexiPostSync(): void
{
    config([
        'services.jubelio.active' => true,
        'services.jubelio.url' => 'https://api.jubelio.com/login',
        'services.jubelio.email' => 'test@example.com',
        'services.jubelio.password' => 'secret',
        'services.jubelio.verify_ssl' => false,
    ]);

    Setting::create([
        'group' => 'Jubelio',
        'name' => 'Jubelio Token',
        'slug' => JubelioService::TOKEN_SETTING_SLUG,
        'value' => [
            'token' => 'test-token',
            'expires_at' => now()->addHours(5)->toDateTimeString(),
        ],
    ]);
}

function applyFlexiOnOrder(string $orderRef, array $setup): void
{
    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9999',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $setup['pickup']->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'updated_at' => now(),
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9999,
        'external_order_sn' => $orderRef,
        'channel_status' => 'PROCESSED',
        'compare_status' => 'pending',
        'line_summary' => [
            'lines' => [
                [
                    'sku' => $setup['item']->code,
                    'qty' => 1,
                    'amount' => 1000,
                    'shopee_item_id' => (int) $setup['item']->shopee_item_id,
                    'shopee_model_id' => (int) $setup['item']->shopee_model_id,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    app(ShopeeFlexiAwbStagingMoveCoordinator::class)->afterAwbPrepareSucceeded(9999, $orderRef);
}

it('persists flexi staging move post-sync settings from fulfillment form', function () {
    $user = User::factory()->create();
    app(\App\Services\PermissionGenerator::class)->generateForModule('Omnichannel');
    $user->givePermissionTo([
        Omnichannel::getPermissions()['settings'],
        Omnichannel::getPermissions()['settings-edit'],
    ]);

    $this->actingAs($user)
        ->post(route('omnichannel.settings.flexi-staging-move-post-sync.update'), [
            'flexi_staging_move_sync_jubelio' => '1',
            'flexi_staging_move_sync_tiktok' => '0',
        ])
        ->assertRedirect(route('omnichannel.settings.index', ['tab' => 'fulfillment']));

    $store = app(OmnichannelSettingStore::class);
    expect($store->getString(OmnichannelSettingStore::KEY_FLEXI_STAGING_MOVE_SYNC_JUBELIO))->toBe('1')
        ->and($store->getString(OmnichannelSettingStore::KEY_FLEXI_STAGING_MOVE_SYNC_TIKTOK))->toBe('0')
        ->and(app(OmnichannelFlexiStagingMovePostSyncSettings::class)->jubelioEnabled())->toBeTrue()
        ->and(app(OmnichannelFlexiStagingMovePostSyncSettings::class)->tiktokEnabled())->toBeFalse();
});

it('pushes jubelio both sides after flexi staging move when enabled', function () {
    fakeJubelioForFlexiPostSync();
    Http::fake([
        'https://api2.jubelio.com/inventory/adjustments/warehouse' => Http::sequence()
            ->push(['item_adj_id' => 501], 200)
            ->push(['item_adj_id' => 502], 200),
    ]);

    $setup = flexiPostSyncSetup();
    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_FLEXI_STAGING_MOVE_SYNC_JUBELIO,
        '1',
    );

    applyFlexiOnOrder('FLEXI-JUB-SYNC', $setup);

    $move = Transaction::query()
        ->where('type', Transaction::TYPE_MOVE)
        ->where('invoice', 'FLEXI-STG-FLEXI-JUB-SYNC')
        ->first();

    expect($move)->not->toBeNull()
        ->and((int) $move->a_submit_by)->toBeGreaterThan(0)
        ->and((int) $move->b_submit_by)->toBeGreaterThan(0)
        ->and((int) $move->a_reference_id)->toBe(501)
        ->and((int) $move->b_reference_id)->toBe(502)
        ->and((int) $move->a_submit_by)->toBe((int) User::query()->orderBy('id')->value('id'));

    Http::assertSentCount(2);
});

it('skips jubelio post-sync when toggle off', function () {
    fakeJubelioForFlexiPostSync();
    Http::fake();

    $setup = flexiPostSyncSetup();
    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_FLEXI_STAGING_MOVE_SYNC_JUBELIO,
        '0',
    );

    applyFlexiOnOrder('FLEXI-JUB-OFF', $setup);

    $move = Transaction::query()
        ->where('invoice', 'FLEXI-STG-FLEXI-JUB-OFF')
        ->first();

    expect($move)->not->toBeNull()
        ->and($move->a_submit_by)->toBeNull()
        ->and($move->b_submit_by)->toBeNull();

    Http::assertNothingSent();
});

it('still posts move when jubelio post-sync fails', function () {
    fakeJubelioForFlexiPostSync();
    Http::fake([
        'https://api2.jubelio.com/inventory/adjustments/warehouse' => Http::response(['message' => 'rejected'], 200),
    ]);

    $setup = flexiPostSyncSetup();
    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_FLEXI_STAGING_MOVE_SYNC_JUBELIO,
        '1',
    );

    applyFlexiOnOrder('FLEXI-JUB-FAIL', $setup);

    $move = Transaction::query()
        ->where('invoice', 'FLEXI-STG-FLEXI-JUB-FAIL')
        ->first();

    expect($move)->not->toBeNull()
        ->and((float) $move->total_items)->toBe(1.0);
});

it('pushes tiktok listings at pickup and staging after move when enabled', function () {
    $setup = flexiPostSyncSetup();
    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $setup['pickup']->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => 'tiktok-post-sync',
        'shop_cipher' => 'cipher',
        'platform_warehouse_id' => 'wh1',
    ]);
    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $setup['staging']->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => 'tiktok-staging',
        'shop_cipher' => 'cipher2',
        'platform_warehouse_id' => 'wh2',
    ]);

    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_FLEXI_STAGING_MOVE_SYNC_TIKTOK,
        '1',
    );

    $this->mock(MarketplaceListingStockPusher::class, function (MockInterface $mock) use ($setup) {
        $mock->shouldReceive('pushAllChannelsForItemAtWarehouse')
            ->twice()
            ->withArgs(function ($item, $warehouseId, $trigger, $orderRef, $channelOnly) use ($setup) {
                return (int) $item->id === (int) $setup['item']->id
                    && in_array((int) $warehouseId, [(int) $setup['pickup']->id, (int) $setup['staging']->id], true)
                    && $trigger === MarketplaceListingStockPusher::TRIGGER_FLEXI_STAGING_MOVE
                    && $channelOnly === 'tiktok';
            })
            ->andReturn(['pushed' => 1, 'skipped' => 0, 'errors' => []]);
    });

    applyFlexiOnOrder('FLEXI-TT-SYNC', $setup);

    expect(Transaction::query()->where('invoice', 'FLEXI-STG-FLEXI-TT-SYNC')->exists())->toBeTrue();
});

it('excludes tiktok from flexi on_order listing when post-move tiktok sync enabled', function () {
    $setup = flexiPostSyncSetup();
    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $setup['pickup']->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => 'tiktok-skip-on-order',
        'shop_cipher' => 'cipher',
        'platform_warehouse_id' => 'wh1',
    ]);
    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $setup['pickup']->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '9999',
        'platform_location_id' => 'MY-HUB',
        'platform_warehouse_id' => '2',
    ]);

    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_FLEXI_STAGING_MOVE_SYNC_TIKTOK,
        '1',
    );
    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC,
        '1',
    );

    $tiktokCalls = 0;
    $shopeeCalls = 0;
    $this->mock(MarketplaceListingStockPusher::class, function (MockInterface $mock) use (&$tiktokCalls, &$shopeeCalls) {
        $mock->shouldReceive('pushFlexiOnOrderReserveTarget')
            ->andReturnUsing(function ($item, $target) use (&$tiktokCalls, &$shopeeCalls) {
                if (strtolower((string) ($target['channel'] ?? '')) === 'tiktok') {
                    $tiktokCalls++;
                }
                if (strtolower((string) ($target['channel'] ?? '')) === 'shopee') {
                    $shopeeCalls++;
                }

                return ['pushed' => 1, 'skipped' => 0, 'errors' => []];
            });
    });

    /** @var ShopeeFlexiOnOrderListingSync $sync */
    $sync = app(ShopeeFlexiOnOrderListingSync::class);
    $sync->pushForReservedItems($setup['pickup']->id, [(int) $setup['item']->id], 'ORDER-REF');

    expect($tiktokCalls)->toBe(0)
        ->and($shopeeCalls)->toBe(1);
});
