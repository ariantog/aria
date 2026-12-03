<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\Transaction;
use App\Models\WarehouseItem;
use App\Services\JubelioService;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelOnOrderJubelioAuditService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;

function seedOnOrderAuditSync(Addrbook $warehouse, int $locationId = 42): Jubeliosync
{
    return Jubeliosync::create([
        'jubelio_store_id' => 7,
        'jubelio_store_name' => 'Store',
        'jubelio_location_id' => $locationId,
        'jubelio_location_name' => 'Pusat',
        'warehouse_id' => $warehouse->id,
        'customer_id' => 0,
        'bin_id' => 0,
    ]);
}

it('flags reservation sum mismatch against warehouse_item on_order', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    seedOnOrderAuditSync($warehouse);

    $item = Item::factory()->create([
        'jubelio_item_id' => 9001,
        'code' => 'TST-SKU-01',
    ]);

    WarehouseItem::create([
        'item_id' => $item->id,
        'warehouse_id' => $warehouse->id,
        'warehouse_type' => Addrbook::class,
        'quantity' => 100,
        'on_order' => 3,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => '240101ABCDEF',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 5,
    ]);

    $rows = app(OmnichannelOnOrderJubelioAuditService::class)->buildRows(null, null, false, null);

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->item_code)->toBe('TST-SKU-01')
        ->and($rows->first()->highlight_reasons)->toContain('reservations_vs_on_order');
});

it('flags stale reservations when channel order already posted', function () {
    if (! Schema::hasTable('marketplace_channel_orders')) {
        $this->markTestSkipped('marketplace_channel_orders missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    seedOnOrderAuditSync($warehouse);

    $item = Item::factory()->create(['jubelio_item_id' => 9002]);

    WarehouseItem::create([
        'item_id' => $item->id,
        'warehouse_id' => $warehouse->id,
        'warehouse_type' => Addrbook::class,
        'quantity' => 50,
        'on_order' => 2,
    ]);

    $orderRef = '240102STALE01';
    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => 'shop-1',
        'order_status' => 'AWAITING_COLLECTION',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'posted_transaction_id' => 999,
        'posted_at' => now(),
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 2,
    ]);

    $rows = app(OmnichannelOnOrderJubelioAuditService::class)->buildRows(null, null, false, null);

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->highlight_reasons)->toContain('stale_reservation');
});

it('compares aria on_order to jubelio hub on_order when --jubelio-api', function () {
    config(['services.jubelio.active' => true]);

    $warehouse = Addrbook::factory()->warehouse()->create();
    seedOnOrderAuditSync($warehouse, locationId: 55);

    $item = Item::factory()->create(['jubelio_item_id' => 777]);

    WarehouseItem::create([
        'item_id' => $item->id,
        'warehouse_id' => $warehouse->id,
        'warehouse_type' => Addrbook::class,
        'quantity' => 10,
        'on_order' => 4,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'MATCH-01',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 4,
    ]);

    $this->mock(JubelioService::class, function (MockInterface $mock) {
        $mock->shouldReceive('fetchItemsAllStocks')
            ->once()
            ->andReturn([
                'data' => [[
                    'item_id' => 777,
                    'location_stocks' => [[
                        'location_id' => 55,
                        'on_hand' => 10,
                        'on_order' => 1,
                        'reserved' => 0,
                        'available' => 9,
                    ]],
                ]],
            ]);
    });

    $this->artisan('omnichannel:audit-on-order-vs-jubelio', ['--jubelio-api' => true])
        ->expectsOutputToContain('aria_jubelio_on_order')
        ->assertSuccessful();
});

it('prints sql and emits json without calling jubelio api', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    seedOnOrderAuditSync($warehouse);

    $item = Item::factory()->create(['jubelio_item_id' => 1]);
    WarehouseItem::create([
        'item_id' => $item->id,
        'warehouse_id' => $warehouse->id,
        'warehouse_type' => Addrbook::class,
        'quantity' => 1,
        'on_order' => 2,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'JSON-TEST',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 5,
    ]);

    $this->mock(JubelioService::class, function (MockInterface $mock) {
        $mock->shouldNotReceive('fetchItemsAllStocks');
    });

    $this->artisan('omnichannel:audit-on-order-vs-jubelio', ['--print-sql' => true])
        ->expectsOutputToContain('warehouse_item')
        ->assertSuccessful();

    $exit = Artisan::call('omnichannel:audit-on-order-vs-jubelio', [
        '--json' => true,
        '--warehouse-id' => $warehouse->id,
    ]);
    expect($exit)->toBe(0);
    expect(Artisan::output())->toContain('"highlight"');
});

it('recent native post audit flags stale reservation after marketplace sell', function () {
    Artisan::call('migrate', [
        '--path' => 'database/migrations/2026_12_03_140000_add_ops_bucket_and_kpi_flags_to_marketplace_channel_orders.php',
        '--force' => true,
    ]);

    if (! Schema::hasColumn('marketplace_channel_orders', 'native_marketplace_posted')) {
        $this->markTestSkipped('native_marketplace_posted missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    $item = Item::factory()->create(['jubelio_item_id' => 9100, 'code' => 'RECENT-NATIVE-01']);

    WarehouseItem::create([
        'item_id' => $item->id,
        'warehouse_id' => $warehouse->id,
        'warehouse_type' => Addrbook::class,
        'quantity' => 20,
        'on_order' => 3,
    ]);

    $txn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'invoice' => 'SP-RECENT-NATIVE-01',
    ]);

    $orderRef = 'RECENT-NATIVE-01';
    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => 'shop-rn',
        'order_status' => 'SHIPPED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'posted_transaction_id' => $txn->id,
        'posted_at' => now(),
        'native_marketplace_posted' => true,
        'aria_warehouse_id' => $warehouse->id,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 2,
    ]);

    $rows = app(OmnichannelOnOrderJubelioAuditService::class)->buildRecentNativePostRows(50, null);

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->stale_from_recent_posts_qty)->toBe(2.0)
        ->and($rows->first()->highlight_reasons)->toContain('stale_after_native_post');

    $this->artisan('omnichannel:audit-on-order-vs-jubelio', ['--recent-posts' => 50])
        ->expectsOutputToContain('stale_after_native_post')
        ->assertSuccessful();
});