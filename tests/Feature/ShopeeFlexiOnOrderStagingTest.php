<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWarehouseSync;
use App\Models\ShopeeFlexiShop;
use App\Models\Shopeesync;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelAwbScanService;
use App\Services\Marketplace\OmnichannelReadyToShipClearService;
use App\Services\Marketplace\OmnichannelSettingStore;
use App\Services\Marketplace\ShopeeFlexiAwbStagingMoveCoordinator;
use App\Services\Marketplace\ShopeeFlexiOnOrderListingSync;
use App\Services\Marketplace\ShopeePushWebhookOnOrderApplicator;

beforeEach(function () {
    config(['marketplace.on_order.enabled' => true]);
});

function flexiOnOrderSetup(): array
{
    ShopeeFlexiShop::query()->create([
        'shop_id' => 9999,
        'invoice_prefix' => 'SPMY',
        'direct_order_ingest' => true,
    ]);

    $pickup = Addrbook::factory()->warehouse()->create(['name' => 'MY Pickup']);
    $staging = Addrbook::factory()->warehouse()->create(['name' => 'FLEXI Staging', 'arrangement_enabled' => true]);
    $item = Item::factory()->create([
        'code' => 'SKU-FLEXI-ON-S',
        'price' => 75000,
        'shopee_item_id' => 77060001,
        'shopee_model_id' => 77060002,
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
            'quantity' => 20,
            'on_order' => 0,
        ]);
    }

    Shopeesync::create([
        'warehouse_id' => $pickup->id,
        'shop_id' => 9999,
        'shopee_location_id' => 'MY-WH',
        'shopee_warehouse_id' => 701,
        'shopee_warehouse_name' => 'MY',
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'FLEXI-ON-001',
        'shop_ref' => '9999',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $pickup->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'updated_at' => now(),
    ]);

    \App\Models\MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9999,
        'external_order_sn' => 'FLEXI-ON-001',
        'channel_status' => 'PROCESSED',
        'compare_status' => 'pending',
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'SKU-FLEXI-ON-S',
                    'qty' => 2,
                    'amount' => 150000,
                    'shopee_item_id' => 77060001,
                    'shopee_model_id' => 77060002,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    return compact('pickup', 'staging', 'item');
}

it('does not reserve on_order or auto move when flexi webhook context is applied', function () {
    $setup = flexiOnOrderSetup();

    app(ShopeePushWebhookOnOrderApplicator::class)->applyFromShopeeContext(
        9999,
        'FLEXI-ON-001',
        'PROCESSED',
        [
            'item_list' => [
                [
                    'model_sku' => 'SKU-FLEXI-ON-S',
                    'item_id' => 77060001,
                    'model_id' => 77060002,
                    'model_quantity_purchased' => 2,
                ],
            ],
        ],
        null,
        $setup['pickup']->id,
    );

    expect((float) WarehouseItem::query()
        ->where('warehouse_id', $setup['pickup']->id)
        ->where('item_id', $setup['item']->id)
        ->value('on_order'))->toBe(0.0)
        ->and(MarketplaceOnOrderReservation::count())->toBe(0)
        ->and(Transaction::query()->where('type', Transaction::TYPE_MOVE)->count())->toBe(0);

    app(ShopeeFlexiAwbStagingMoveCoordinator::class)->afterAwbPrepareSucceeded(9999, 'FLEXI-ON-001');

    $move = Transaction::query()
        ->where('type', Transaction::TYPE_MOVE)
        ->where('invoice', 'FLEXI-STG-FLEXI-ON-001')
        ->first();

    expect($move)->not->toBeNull()
        ->and((int) $move->sender_id)->toBe($setup['pickup']->id)
        ->and((int) $move->receiver_id)->toBe($setup['staging']->id);
});

it('has no shopee shop at all in flexi on order listing targets', function () {
    $setup = flexiOnOrderSetup();
    $tiktokWh = Addrbook::factory()->warehouse()->create();

    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $setup['pickup']->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '42',
        'platform_location_id' => 'ID-HUB',
        'platform_warehouse_id' => '1',
    ]);
    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $setup['pickup']->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '9999',
        'platform_location_id' => 'MY-HUB',
        'platform_warehouse_id' => '2',
    ]);
    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $setup['pickup']->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => 'tiktok-shop-1',
        'shop_cipher' => 'cipher',
        'platform_warehouse_id' => 'wh1',
    ]);

    /** @var ShopeeFlexiOnOrderListingSync $sync */
    $sync = app(ShopeeFlexiOnOrderListingSync::class);
    $targets = $sync->targetsExcludingShopeeIndonesia($setup['pickup']->id);
    $channels = collect($targets)->map(fn ($t) => strtolower((string) $t['channel']).':'.($t['shop_ref'] ?? ''))->all();

    expect($channels)->toContain('tiktok:tiktok-shop-1')
        ->and($channels)->not->toContain('shopee:42')
        // Shopee syncs the FLEXI shop itself, and a write for it would land in the Indonesian shop.
        ->and($channels)->not->toContain('shopee:9999');
});

it('does not auto move when SHOPEE_FLEXI_AUTO_STAGING_MOVE is false', function () {
    config(['marketplace.flexi.auto_staging_move' => false]);
    $setup = flexiOnOrderSetup();

    app(ShopeeFlexiAwbStagingMoveCoordinator::class)->afterAwbPrepareSucceeded(9999, 'FLEXI-ON-001');

    expect(Transaction::query()->where('type', Transaction::TYPE_MOVE)->count())->toBe(0)
        ->and((float) WarehouseItem::query()
            ->where('warehouse_id', $setup['pickup']->id)
            ->where('item_id', $setup['item']->id)
            ->value('on_order'))->toBe(0.0);
});

function flexiOnOrderOpsMigrations(): void
{
    $paths = [
        'database/migrations/2026_11_24_220000_add_awb_document_ready_columns_to_marketplace_channel_orders.php',
        'database/migrations/2026_12_05_180000_add_awb_scan_columns_to_marketplace_channel_orders.php',
        'database/migrations/2026_12_05_200000_add_ready_to_ship_cleared_columns_to_marketplace_channel_orders.php',
        'database/migrations/2026_12_03_140000_add_ops_bucket_and_kpi_flags_to_marketplace_channel_orders.php',
        'database/migrations/2026_12_24_160000_add_workflow_status_columns_to_marketplace_channel_orders.php',
    ];
    foreach ($paths as $path) {
        test()->artisan('migrate', ['--path' => $path]);
    }
}

it('posts staging move on flexi sudah diserahkan kurir handoff', function () {
    flexiOnOrderOpsMigrations();
    $setup = flexiOnOrderSetup();
    $user = User::factory()->create();

    $order = MarketplaceChannelOrder::query()
        ->where('order_ref', 'FLEXI-ON-001')
        ->first();
    $order->awb_document_requested_at = now();
    $order->awb_document_ready_at = now();
    $order->awb_scanned_at = now();
    $order->awb_scanned_by = $user->id;
    $order->order_status = 'READY_TO_SHIP';
    $order->save();

    app(OmnichannelReadyToShipClearService::class)->clear($user, $order->fresh());

    $move = Transaction::query()
        ->where('type', Transaction::TYPE_MOVE)
        ->where('invoice', 'FLEXI-STG-FLEXI-ON-001')
        ->first();

    expect($move)->not->toBeNull()
        ->and((int) $move->sender_id)->toBe($setup['pickup']->id)
        ->and((int) $move->receiver_id)->toBe($setup['staging']->id);
});

it('posts staging move on flexi lewati scan and does not duplicate after minta awb', function () {
    flexiOnOrderOpsMigrations();
    $setup = flexiOnOrderSetup();
    $user = User::factory()->create(['id' => 1, 'username' => 'superadmin']);

    $order = MarketplaceChannelOrder::query()
        ->where('order_ref', 'FLEXI-ON-001')
        ->first();
    $order->awb_document_requested_at = now();
    $order->awb_document_ready_at = now();
    $order->order_status = 'PROCESSED';
    $order->save();

    app(OmnichannelAwbScanService::class)->markScannedWithoutBarcode($user, $order->fresh());

    expect(Transaction::query()->where('type', Transaction::TYPE_MOVE)->count())->toBe(1);

    app(ShopeeFlexiAwbStagingMoveCoordinator::class)->afterAwbPrepareSucceeded(9999, 'FLEXI-ON-001');

    expect(Transaction::query()->where('type', Transaction::TYPE_MOVE)->count())->toBe(1)
        ->and((int) Transaction::query()->where('invoice', 'FLEXI-STG-FLEXI-ON-001')->value('receiver_id'))
        ->toBe($setup['staging']->id);
});

it('does not post staging move on domestic shopee handoff', function () {
    flexiOnOrderOpsMigrations();
    $pickup = Addrbook::factory()->warehouse()->create(['name' => 'ID Pickup']);
    $item = Item::factory()->create(['code' => 'SKU-DOM-HO', 'price' => 50000]);
    WarehouseItem::create([
        'warehouse_id' => $pickup->id,
        'warehouse_type' => $pickup->type,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);
    Shopeesync::create([
        'warehouse_id' => $pickup->id,
        'shop_id' => 88002,
        'shopee_location_id' => 'ID-WH',
        'shopee_warehouse_id' => 88002,
        'shopee_warehouse_name' => 'ID',
    ]);

    $user = User::factory()->create();
    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'DOM-HO-001',
        'shop_ref' => '88002',
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $pickup->id,
        'awb_document_requested_at' => now(),
        'awb_document_ready_at' => now(),
        'awb_scanned_at' => now(),
        'awb_scanned_by' => $user->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    app(OmnichannelReadyToShipClearService::class)->clear($user, $order->fresh());

    expect(Transaction::query()->where('type', Transaction::TYPE_MOVE)->count())->toBe(0);
});
