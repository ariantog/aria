<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderPendingLine;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelOnOrderReconcileService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    if (! Schema::hasTable('marketplace_on_order_reservations')) {
        $this->markTestSkipped('marketplace_on_order_reservations missing');
    }

    config(['marketplace.on_order.enabled' => true]);
});

it('dry-run performs zero database writes', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'RECON-SKU-1']);

    $row = WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 20,
        'on_order' => 1,
    ]);

    MarketplaceOnOrderReservation::withoutEvents(fn () => MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'RECON-ORD-1',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 4,
    ]));

    DB::flushQueryLog();
    DB::enableQueryLog();

    $this->artisan('omnichannel:reconcile-on-order')
        ->expectsOutputToContain('dry-run')
        ->assertSuccessful();

    $mutating = collect(DB::getQueryLog())->filter(function (array $q) {
        $sql = strtoupper($q['query']);

        return str_contains($sql, 'UPDATE ')
            || str_contains($sql, 'INSERT INTO ')
            || str_contains($sql, 'DELETE FROM ');
    });

    expect($mutating)->toBeEmpty();

    $row->refresh();
    expect((float) $row->on_order)->toBe(1.0)
        ->and((float) $row->quantity)->toBe(20.0);
});

it('execute increases on_order without force', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'RECON-SKU-2']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 30,
        'on_order' => 0,
    ]);

    MarketplaceOnOrderReservation::withoutEvents(fn () => MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'RECON-TT-1',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 3,
    ]));

    $this->artisan('omnichannel:reconcile-on-order', [
        '--execute' => true,
        '--warehouse-id' => $warehouse->id,
    ])->assertSuccessful();

    $row = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->first();

    expect((float) $row->on_order)->toBe(3.0)
        ->and((float) $row->quantity)->toBe(30.0);
});

it('does not decrease on_order without force', function () {
    if (! Schema::hasTable('marketplace_channel_orders')) {
        $this->markTestSkipped('marketplace_channel_orders missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'RECON-NOFORCE']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 5,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'RECON-OPEN',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 1,
    ]);

    Artisan::call('omnichannel:reconcile-on-order', ['--execute' => true]);

    $row = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->first();

    expect((float) $row->on_order)->toBe(5.0);
});

it('force allows decrease toward active ledger after excluding stale posted orders', function () {
    if (! Schema::hasTable('marketplace_channel_orders')) {
        $this->markTestSkipped('marketplace_channel_orders missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'RECON-STALE']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 2,
    ]);

    $orderRef = 'RECON-POSTED';

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'order_status' => 'SHIPPED',
        'posted_transaction_id' => 99,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOnOrderReservation::withoutEvents(fn () => MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 2,
    ]));

    MarketplaceOnOrderReservation::withoutEvents(fn () => MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'RECON-OPEN',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 1,
    ]));

    Artisan::call('omnichannel:reconcile-on-order', ['--execute' => true, '--force' => true]);

    $row = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->first();

    expect((float) $row->on_order)->toBe(1.0)
        ->and((float) $row->quantity)->toBe(10.0);
});

it('warehouse filter does not touch other gudang bins for same sku', function () {
    $whA = Addrbook::factory()->warehouse()->create(['name' => 'WH-A']);
    $whB = Addrbook::factory()->warehouse()->create(['name' => 'WH-B']);
    $item = Item::factory()->create(['code' => 'RECON-MULTI']);

    WarehouseItem::create([
        'warehouse_id' => $whA->id,
        'item_id' => $item->id,
        'quantity' => 8,
        'on_order' => 0,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $whB->id,
        'item_id' => $item->id,
        'quantity' => 12,
        'on_order' => 0,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'RECON-A',
        'warehouse_id' => $whA->id,
        'item_id' => $item->id,
        'qty' => 2,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'RECON-B',
        'warehouse_id' => $whB->id,
        'item_id' => $item->id,
        'qty' => 6,
    ]);

    Artisan::call('omnichannel:reconcile-on-order', [
        '--execute' => true,
        '--warehouse-id' => $whA->id,
    ]);

    $rowA = WarehouseItem::query()->where('warehouse_id', $whA->id)->where('item_id', $item->id)->first();
    $rowB = WarehouseItem::query()->where('warehouse_id', $whB->id)->where('item_id', $item->id)->first();

    expect((float) $rowA->on_order)->toBe(2.0)
        ->and((float) $rowB->on_order)->toBe(0.0);
});

it('item filter scopes reservation sums', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $itemA = Item::factory()->create(['code' => 'RECON-IA']);
    $itemB = Item::factory()->create(['code' => 'RECON-IB']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $itemA->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);
    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $itemB->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'R-A',
        'warehouse_id' => $warehouse->id,
        'item_id' => $itemA->id,
        'qty' => 3,
    ]);
    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'R-B',
        'warehouse_id' => $warehouse->id,
        'item_id' => $itemB->id,
        'qty' => 9,
    ]);

    Artisan::call('omnichannel:reconcile-on-order', [
        '--execute' => true,
        '--item-id' => $itemA->id,
    ]);

    expect((float) WarehouseItem::query()->where('item_id', $itemA->id)->value('on_order'))->toBe(3.0)
        ->and((float) WarehouseItem::query()->where('item_id', $itemB->id)->value('on_order'))->toBe(0.0);
});

it('sums multiple reservation rows for one pair without double-counting warehouse scope', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'RECON-SUM']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 40,
        'on_order' => 0,
    ]);

    foreach (['ORD-1', 'ORD-2'] as $ref) {
        MarketplaceOnOrderReservation::query()->create([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'order_ref' => $ref,
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
            'qty' => 2,
        ]);
    }

    Artisan::call('omnichannel:reconcile-on-order', ['--execute' => true]);

    expect((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(4.0);
});

it('is idempotent on second execute', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'RECON-IDEM']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 15,
        'on_order' => 0,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'IDEM-1',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 2,
    ]);

    Artisan::call('omnichannel:reconcile-on-order', ['--execute' => true]);
    Artisan::call('omnichannel:reconcile-on-order', ['--execute' => true]);

    $row = WarehouseItem::query()->where('item_id', $item->id)->first();
    expect((float) $row->on_order)->toBe(2.0);

    $drift = app(OmnichannelOnOrderReconcileService::class)->buildDriftRows($warehouse->id, $item->id);
    expect($drift)->toBeEmpty();
});

it('skips virtual warehouse reservations', function () {
    $physical = Addrbook::factory()->warehouse()->create();
    $virtual = Addrbook::factory()->create(['type' => Addrbook::TYPE_V_WAREHOUSE]);
    $item = Item::factory()->create(['code' => 'RECON-VWH']);

    WarehouseItem::create([
        'warehouse_id' => $virtual->id,
        'item_id' => $item->id,
        'quantity' => 3,
        'on_order' => 7,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'VWH-1',
        'warehouse_id' => $virtual->id,
        'item_id' => $item->id,
        'qty' => 7,
    ]);

    Artisan::call('omnichannel:reconcile-on-order', [
        '--execute' => true,
        '--force' => true,
        '--warehouse-id' => $virtual->id,
    ]);

    $row = WarehouseItem::query()->where('warehouse_id', $virtual->id)->where('item_id', $item->id)->first();
    expect((float) $row->on_order)->toBe(7.0);

    $driftPhysical = app(OmnichannelOnOrderReconcileService::class)->buildDriftRows($physical->id);
    expect($driftPhysical->pluck('warehouse_id'))->not->toContain($virtual->id);
});

it('does not double-subtract posted cancelled orders from active target', function () {
    if (! Schema::hasTable('marketplace_channel_orders')) {
        $this->markTestSkipped('marketplace_channel_orders missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'RECON-DBL']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'POST-CANCEL',
        'order_status' => 'CANCELLED',
        'posted_transaction_id' => 50,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOnOrderReservation::withoutEvents(fn () => MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'POST-CANCEL',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 3,
    ]));

    $active = app(\App\Services\Marketplace\OmnichannelOnOrderReconcileService::class)
        ->activeReservationQtyTotal($warehouse->id);

    expect($active)->toBe(0.0);
});

it('prints ledger-empty hint when open orders lack reservations', function () {
    if (! Schema::hasTable('marketplace_channel_orders')) {
        $this->markTestSkipped('marketplace_channel_orders missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create();

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'OPEN-NO-RES',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->artisan('omnichannel:reconcile-on-order')
        ->expectsOutputToContain('reservation ledger rows')
        ->expectsOutputToContain('cannot invent on_order')
        ->assertSuccessful();
});

it('backfills reservations from shopee shadow line summary', function () {
    if (! Schema::hasTable('marketplace_channel_orders') || ! Schema::hasTable('marketplace_order_shadows')) {
        $this->markTestSkipped('channel order / shadow tables missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $shopeeItemId = 88001001;
    $shopeeModelId = 88001002;
    $item = Item::factory()->create([
        'code' => 'BFILL-SKU',
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $shopeeModelId,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 12,
        'on_order' => 0,
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'BFILL-ORD',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    \App\Models\MarketplaceOrderShadow::query()->create([
        'channel' => \App\Models\MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => 'BFILL-ORD',
        'channel_status' => 'PROCESSED',
        'compare_status' => \App\Models\MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'BFILL-SKU',
                    'qty' => 2,
                    'amount' => 0,
                    'shopee_item_id' => $shopeeItemId,
                    'shopee_model_id' => $shopeeModelId,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $this->artisan('omnichannel:reconcile-on-order', [
        '--backfill-reservations' => true,
        '--execute' => true,
    ])->assertSuccessful();

    expect(MarketplaceOnOrderReservation::count())->toBe(1)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(2.0);
});

it('backfills remaining lines when order already has partial reservations', function () {
    if (! Schema::hasTable('marketplace_channel_orders') || ! Schema::hasTable('marketplace_order_shadows')) {
        $this->markTestSkipped('channel order / shadow tables missing');
    }
    if (! Schema::hasTable('marketplace_on_order_pending_lines')) {
        $this->markTestSkipped('marketplace_on_order_pending_lines missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $linkedA = Item::factory()->create([
        'code' => 'BFILL-PART-A',
        'shopee_item_id' => 88002001,
        'shopee_model_id' => 88002002,
    ]);
    $unlinkedShopeeItemId = 88002003;
    $unlinkedShopeeModelId = 88002004;

    foreach ([$linkedA] as $linkedItem) {
        WarehouseItem::create([
            'warehouse_id' => $warehouse->id,
            'item_id' => $linkedItem->id,
            'quantity' => 10,
            'on_order' => 0,
        ]);
    }

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'BFILL-PARTIAL',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'BFILL-PARTIAL',
        'warehouse_id' => $warehouse->id,
        'item_id' => $linkedA->id,
        'qty' => 1,
    ]);
    WarehouseItem::applyOnOrderDelta($warehouse->id, $linkedA->id, 1);

    \App\Models\MarketplaceOrderShadow::query()->create([
        'channel' => \App\Models\MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => 'BFILL-PARTIAL',
        'channel_status' => 'PROCESSED',
        'compare_status' => \App\Models\MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'BFILL-PART-A',
                    'qty' => 1,
                    'amount' => 0,
                    'shopee_item_id' => 88002001,
                    'shopee_model_id' => 88002002,
                ],
                [
                    'sku' => 'BFILL-PART-B',
                    'qty' => 3,
                    'amount' => 0,
                    'shopee_item_id' => $unlinkedShopeeItemId,
                    'shopee_model_id' => $unlinkedShopeeModelId,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $this->artisan('omnichannel:reconcile-on-order', [
        '--backfill-reservations' => true,
        '--execute' => true,
    ])->assertSuccessful();

    expect(MarketplaceOnOrderReservation::query()->where('order_ref', 'BFILL-PARTIAL')->count())->toBe(1)
        ->and((float) WarehouseItem::query()->where('item_id', $linkedA->id)->value('on_order'))->toBe(1.0)
        ->and(MarketplaceOnOrderPendingLine::query()->where('order_ref', 'BFILL-PARTIAL')->count())->toBe(1);
});

it('shows no stale drift after marketplace sell clears reservation ledger', function () {
    if (! Schema::hasTable('marketplace_channel_orders')) {
        $this->markTestSkipped('marketplace_channel_orders missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create(['code' => 'RECON-LEDGER-CLR']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 2,
    ]);

    $orderRef = 'RECON-LEDGER-CLR-ORD';

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'order_status' => 'SHIPPED',
        'posted_transaction_id' => 0,
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 2,
    ]);

    $transaction = \App\Models\Transaction::factory()->create([
        'type' => \App\Models\Transaction::TYPE_SELL,
        'submit_type' => \App\Models\Transaction::SUBMIT_TYPE_MARKETPLACE,
        'invoice' => 'SP-'.$orderRef,
        'sender_id' => $warehouse->id,
        'sender_type' => $warehouse->type,
        'receiver_id' => $customer->id,
        'receiver_type' => $customer->type,
        'status' => \App\Models\Transaction::STATUS_COMPLETED,
    ]);

    \App\Models\TransactionDetail::factory()->create([
        'transaction_id' => $transaction->id,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'item_id' => $item->id,
        'quantity' => 2,
        'transaction_type' => \App\Models\Transaction::TYPE_SELL,
    ]);

    app(\App\Services\TransactionService::class)->handleTransaction($transaction->fresh('details'));

    MarketplaceChannelOrder::query()
        ->where('order_ref', $orderRef)
        ->update(['posted_transaction_id' => $transaction->id, 'posted_at' => now()]);

    expect(MarketplaceOnOrderReservation::count())->toBe(0);

    $rows = app(OmnichannelOnOrderReconcileService::class)->buildDriftRows($warehouse->id, $item->id);
    expect($rows)->toBeEmpty();
});

it('excludes cancelled channel order reservations from active target', function () {
    if (! Schema::hasTable('marketplace_channel_orders')) {
        $this->markTestSkipped('marketplace_channel_orders missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'RECON-CAN']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 4,
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'CAN-1',
        'order_status' => 'CANCELLED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOnOrderReservation::withoutEvents(fn () => MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'CAN-1',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 3,
    ]));

    MarketplaceOnOrderReservation::withoutEvents(fn () => MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'OPEN-CAN',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 1,
    ]));

    Artisan::call('omnichannel:reconcile-on-order', ['--execute' => true, '--force' => true]);

    expect((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(1.0);
});
