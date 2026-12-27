<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceOnOrderCancelRelease;
use App\Services\Marketplace\MarketplaceWebhookRecorder;

beforeEach(function () {
    config(['marketplace.on_order.enabled' => true]);
});

it('releases on_order and removes reservation ledger on terminal cancel', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create();

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 100,
        'on_order' => 5,
    ]);

    MarketplaceOnOrderReservation::create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'CANCEL-REL-1',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 5,
    ]);

    app(MarketplaceOnOrderCancelRelease::class)->releaseForOrder(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'CANCEL-REL-1',
    );

    expect(MarketplaceOnOrderReservation::count())->toBe(0)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(0.0);
});

it('cancel release is idempotent when ledger already consumed', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create();

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    $service = app(MarketplaceOnOrderCancelRelease::class);
    $service->releaseForOrder(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'CANCEL-IDEMP');
    $service->releaseForOrder(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'CANCEL-IDEMP');

    expect((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(0.0);
});

it('releases on_order when channel order summary becomes terminal cancelled', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create();

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 40,
        'on_order' => 3,
    ]);

    MarketplaceOnOrderReservation::create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'TT-CANCEL-99',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 3,
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'TT-CANCEL-99',
        'shop_ref' => 'shop-1',
        'order_status' => 'AWAITING_SHIPMENT',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $order->order_status = 'CANCEL';
    $order->save();

    expect(MarketplaceOnOrderReservation::count())->toBe(0)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(0.0);
});

it('heals stale reservations when terminal cancelled order is saved without status change', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create();
    $orderRef = 'CANCEL-HEAL-1';

    $order = MarketplaceChannelOrder::withoutEvents(fn () => MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9',
        'order_status' => 'CANCELLED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]));

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 4,
    ]);

    WarehouseItem::query()->create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 20,
        'on_order' => 4,
    ]);

    $order->forceFill(['shop_ref' => '9'])->save();

    expect(MarketplaceOnOrderReservation::query()->where('order_ref', $orderRef)->count())->toBe(0)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(0.0);
});

it('retains on_order ledger for shopee request batal in_cancel', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create();
    $orderRef = 'IN-CANCEL-KEEP-1';

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9',
        'order_status' => 'IN_CANCEL',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 3,
    ]);

    expect(app(\App\Services\Marketplace\MarketplaceOnOrderLedgerSync::class)->activeQty($warehouse->id, $item->id))
        ->toBe(3.0);
});