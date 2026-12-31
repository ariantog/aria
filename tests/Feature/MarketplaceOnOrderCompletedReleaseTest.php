<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\Transaction;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceOnOrderCompletedRelease;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelOnOrderReconcileService;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    config(['marketplace.on_order.enabled' => true]);
});

it('keeps the reservation and quantity when a shopee order completes without a sell', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create();

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 50,
        'on_order' => 4,
    ]);

    MarketplaceOnOrderReservation::create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'SP-COMPLETE-1',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 4,
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'SP-COMPLETE-1',
        'shop_ref' => 'shop-1',
        'order_status' => 'SHIPPED',
        'posted_transaction_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $order->order_status = 'COMPLETED';
    $order->save();

    expect(MarketplaceOnOrderReservation::count())->toBe(1)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('quantity'))->toBe(46.0)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(4.0);
});

it('keeps the reservation and quantity when a tiktok order completes without a sell', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create();

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 25,
        'on_order' => 2,
    ]);

    MarketplaceOnOrderReservation::create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'TT-COMPLETE-2',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 2,
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'TT-COMPLETE-2',
        'shop_ref' => 'tt-shop',
        'order_status' => 'IN_TRANSIT',
        'posted_transaction_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $order->order_status = 'COMPLETED';
    $order->save();

    expect(MarketplaceOnOrderReservation::count())->toBe(1)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('quantity'))->toBe(23.0)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(2.0);
});

it('completed without a sell keeps units out of quantity on repeat saves', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create();

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 1,
    ]);

    MarketplaceOnOrderReservation::create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'TT-COMPLETE-IDEMP',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 1,
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'TT-COMPLETE-IDEMP',
        'order_status' => 'DELIVERED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $order->order_status = 'COMPLETED';
    $order->save();
    $order->touch();

    expect((float) WarehouseItem::query()->where('item_id', $item->id)->value('quantity'))->toBe(9.0)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(1.0);
});

it('posted completed order deletes stale ledger without decrementing on_order again', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
        $this->markTestSkipped('posted_transaction_id missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create();

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 100,
        'on_order' => 0,
    ]);

    MarketplaceOnOrderReservation::create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'SP-COMPLETE-POSTED',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 3,
    ]);

    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-SP-COMPLETE-POSTED',
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'SP-COMPLETE-POSTED',
        'order_status' => 'SHIPPED',
        'posted_transaction_id' => $sell->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $order->order_status = 'COMPLETED';
    $order->save();

    expect(MarketplaceOnOrderReservation::count())->toBe(0)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(0.0);
});

it('completed release service ledger-only path for posted orders', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create();

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 40,
        'on_order' => 5,
    ]);

    MarketplaceOnOrderReservation::create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'SP-COMPLETE-SVC',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 3,
    ]);

    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-SP-COMPLETE-SVC',
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'SP-COMPLETE-SVC',
        'order_status' => 'COMPLETED',
        'posted_transaction_id' => $sell->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    app(MarketplaceOnOrderCompletedRelease::class)->releaseForOrder($order);

    expect(MarketplaceOnOrderReservation::count())->toBe(0)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(0.0);
});

it('reconcile active target excludes unposted completed reservations', function () {
    if (! Schema::hasTable('marketplace_channel_orders')) {
        $this->markTestSkipped('marketplace_channel_orders missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'RECON-COMPLETE']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 4,
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'COMPLETE-HIST',
        'order_status' => 'COMPLETED',
        'posted_transaction_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOnOrderReservation::withoutEvents(fn () => MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'COMPLETE-HIST',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 3,
    ]));

    $active = app(OmnichannelOnOrderReconcileService::class)
        ->activeReservationQtyTotal($warehouse->id);

    expect($active)->toBe(0.0);

    $drift = app(OmnichannelOnOrderReconcileService::class)->buildDriftRows($warehouse->id, $item->id);
    expect($drift)->toHaveCount(1)
        ->and($drift->first()->target_on_order)->toBe(0.0)
        ->and($drift->first()->requires_force)->toBeTrue();
});
