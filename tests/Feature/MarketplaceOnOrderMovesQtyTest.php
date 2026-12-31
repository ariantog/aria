<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceListingSellableCalculator;
use App\Services\Marketplace\MarketplaceOnOrderCancelRelease;
use App\Services\Marketplace\MarketplaceOnOrderQtyMover;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelReturnVerifySellBackfill;
use App\Services\Marketplace\OmnichannelSettingStore;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;
use App\Services\Marketplace\TikTokShopWebhookOnOrderApplicator;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    config([
        'marketplace.on_order.enabled' => true,
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
        'tiktok_shop.driver' => 'mock',
        'tiktok_shop.enrich_commerce_platform' => false,
    ]);
});

function movesQtySwitch(bool $on): void
{
    app(OmnichannelSettingStore::class)->set(OmnichannelSettingStore::KEY_ON_ORDER_MOVES_QTY, $on ? '1' : '0');
}

/**
 * @return array{warehouse: Addrbook, customer: Addrbook, item: Item}
 */
function movesQtyStock(float $quantity = 10, string $code = 'MOVE-SKU-1'): array
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => $code,
        'price' => 50000,
        'qty' => $quantity,
        'tiktok_shop_product_id' => 'PROD-'.$code,
        'tiktok_shop_sku_id' => 'SKU-'.$code,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => $quantity,
        'on_order' => 0,
    ]);

    return compact('warehouse', 'customer', 'item');
}

function movesQtyReserve(Addrbook $warehouse, Item $item, string $orderRef, float $qty): MarketplaceOnOrderReservation
{
    return MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => $qty,
    ]);
}

function movesQtyShelf(Addrbook $warehouse, Item $item): float
{
    return (float) WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->value('quantity');
}

function movesQtyOnOrder(Addrbook $warehouse, Item $item): float
{
    return (float) WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->value('on_order');
}

function movesQtySellableOrder(Addrbook $warehouse, Addrbook $customer, string $orderRef, array $overrides = []): MarketplaceChannelOrder
{
    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'TikTok Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);
    seedNativeShopCustomerMapping(
        MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        '9001',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    return createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras(array_merge([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ], $overrides)));
}

it('leaves quantity alone while the switch is off (old rule)', function () {
    ['warehouse' => $warehouse, 'item' => $item] = movesQtyStock(10);

    $row = movesQtyReserve($warehouse, $item, 'OFF-1', 2);

    expect(movesQtyShelf($warehouse, $item))->toBe(10.0)
        ->and((float) $row->fresh()->qty_moved)->toBe(0.0)
        ->and((float) $item->fresh()->qty)->toBe(10.0);
});

it('takes the reserved units out of quantity when the switch is on', function () {
    movesQtySwitch(true);
    ['warehouse' => $warehouse, 'item' => $item] = movesQtyStock(10);

    $row = movesQtyReserve($warehouse, $item, 'ON-1', 2);

    expect(movesQtyShelf($warehouse, $item))->toBe(8.0)
        ->and((float) $row->fresh()->qty_moved)->toBe(2.0)
        ->and((float) $item->fresh()->qty)->toBe(8.0);
});

it('reserves only what the shelf has and never goes below zero', function () {
    movesQtySwitch(true);
    ['warehouse' => $warehouse, 'item' => $item] = movesQtyStock(1);

    $row = movesQtyReserve($warehouse, $item, 'SHORT-1', 2);

    expect(movesQtyShelf($warehouse, $item))->toBe(0.0)
        ->and((float) $row->fresh()->qty)->toBe(2.0)
        ->and((float) $row->fresh()->qty_moved)->toBe(1.0);
});

it('does not move quantity for a virtual warehouse', function () {
    movesQtySwitch(true);
    $warehouse = Addrbook::factory()->create(['type' => Addrbook::TYPE_V_WAREHOUSE]);
    $item = Item::factory()->create(['qty' => 0]);
    WarehouseItem::create(['warehouse_id' => $warehouse->id, 'item_id' => $item->id, 'quantity' => 10, 'on_order' => 0]);

    $row = movesQtyReserve($warehouse, $item, 'VIRT-1', 2);

    expect(movesQtyShelf($warehouse, $item))->toBe(10.0)
        ->and((float) $row->fresh()->qty_moved)->toBe(0.0);
});

it('gives the units back when the order is cancelled before leaving the warehouse', function () {
    movesQtySwitch(true);
    ['warehouse' => $warehouse, 'item' => $item] = movesQtyStock(10);
    movesQtyReserve($warehouse, $item, 'CANCEL-BEFORE-1', 2);
    expect(movesQtyShelf($warehouse, $item))->toBe(8.0);

    app(MarketplaceOnOrderCancelRelease::class)->releaseForOrder(
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'CANCEL-BEFORE-1',
    );

    expect(MarketplaceOnOrderReservation::count())->toBe(0)
        ->and(movesQtyShelf($warehouse, $item))->toBe(10.0)
        ->and(movesQtyOnOrder($warehouse, $item))->toBe(0.0)
        ->and((float) $item->fresh()->qty)->toBe(10.0);
});

it('still gives units back after the switch is turned off again', function () {
    movesQtySwitch(true);
    ['warehouse' => $warehouse, 'item' => $item] = movesQtyStock(10);
    $row = movesQtyReserve($warehouse, $item, 'OFF-AGAIN-1', 3);
    movesQtySwitch(false);

    $row->delete();

    expect(movesQtyShelf($warehouse, $item))->toBe(10.0);
});

it('returns one unit when 1 of 2 is cancelled before leaving the warehouse', function () {
    movesQtySwitch(true);
    ['warehouse' => $warehouse, 'item' => $item] = movesQtyStock(10);
    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'PARTIAL-1',
        'shop_ref' => '9001',
        'order_status' => 'AWAITING_SHIPMENT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $applicator = app(TikTokShopWebhookOnOrderApplicator::class);
    $applicator->applyLines(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'PARTIAL-1', $warehouse->id, [
        ['item_id' => $item->id, 'sku' => $item->code, 'qty' => 2],
    ]);
    expect(movesQtyShelf($warehouse, $item))->toBe(8.0)
        ->and(movesQtyOnOrder($warehouse, $item))->toBe(2.0);

    $applicator->applyLines(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'PARTIAL-1', $warehouse->id, [
        ['item_id' => $item->id, 'sku' => $item->code, 'qty' => 1],
    ]);

    $row = MarketplaceOnOrderReservation::query()->where('order_ref', 'PARTIAL-1')->first();
    expect((float) $row->qty)->toBe(1.0)
        ->and((float) $row->qty_moved)->toBe(1.0)
        ->and(movesQtyShelf($warehouse, $item))->toBe(9.0)
        ->and(movesQtyOnOrder($warehouse, $item))->toBe(1.0);
});

it('does not lower a reservation from the item list while the switch is off', function () {
    ['warehouse' => $warehouse, 'item' => $item] = movesQtyStock(10);

    $applicator = app(TikTokShopWebhookOnOrderApplicator::class);
    $applicator->applyLines(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'PARTIAL-OFF', $warehouse->id, [
        ['item_id' => $item->id, 'sku' => $item->code, 'qty' => 2],
    ]);
    $applicator->applyLines(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'PARTIAL-OFF', $warehouse->id, [
        ['item_id' => $item->id, 'sku' => $item->code, 'qty' => 1],
    ]);

    expect((float) MarketplaceOnOrderReservation::query()->where('order_ref', 'PARTIAL-OFF')->value('qty'))->toBe(2.0)
        ->and(movesQtyShelf($warehouse, $item))->toBe(10.0);
});

it('posts the sale from the order reservation without deducting quantity twice', function () {
    movesQtySwitch(true);
    ['warehouse' => $warehouse, 'customer' => $customer, 'item' => $item] = movesQtyStock(10);
    $order = movesQtySellableOrder($warehouse, $customer, 'MQSELLON');
    movesQtyReserve($warehouse, $item, 'MQSELLON', 2);
    expect(movesQtyShelf($warehouse, $item))->toBe(8.0);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false);

    expect($result['posted'])->toBeTrue()
        ->and(movesQtyShelf($warehouse, $item))->toBe(8.0)
        ->and(movesQtyOnOrder($warehouse, $item))->toBe(0.0)
        ->and(MarketplaceOnOrderReservation::count())->toBe(0)
        ->and((float) $item->fresh()->qty)->toBe(8.0);
});

it('posts the sale when the whole shelf is reserved by that order', function () {
    movesQtySwitch(true);
    ['warehouse' => $warehouse, 'customer' => $customer, 'item' => $item] = movesQtyStock(2);
    $order = movesQtySellableOrder($warehouse, $customer, 'MQSELLFULL');
    movesQtyReserve($warehouse, $item, 'MQSELLFULL', 2);
    expect(movesQtyShelf($warehouse, $item))->toBe(0.0);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false);

    expect($result['error'])->toBeNull()
        ->and($result['posted'])->toBeTrue()
        ->and(movesQtyShelf($warehouse, $item))->toBe(0.0);
});

it('does not let another order sell units that are reserved', function () {
    movesQtySwitch(true);
    ['warehouse' => $warehouse, 'customer' => $customer, 'item' => $item] = movesQtyStock(2);
    movesQtyReserve($warehouse, $item, 'MQHOLDER', 2);
    $other = movesQtySellableOrder($warehouse, $customer, 'MQTAKER');
    // TAKER-1 arrived when nothing was left: its reservation is short (moved 0 of 1).
    $short = movesQtyReserve($warehouse, $item, 'MQTAKER', 1);
    expect((float) $short->fresh()->qty_moved)->toBe(0.0);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($other->fresh(), false);

    expect($result['posted'])->toBeFalse()
        ->and((string) $result['error'])->toContain('Stok tidak cukup')
        ->and(movesQtyShelf($warehouse, $item))->toBe(0.0)
        ->and((float) MarketplaceOnOrderReservation::query()->where('order_ref', 'MQHOLDER')->value('qty_moved'))->toBe(2.0);
});

it('posts an old-rule reservation the old way after the switch is turned on', function () {
    ['warehouse' => $warehouse, 'customer' => $customer, 'item' => $item] = movesQtyStock(10);
    $order = movesQtySellableOrder($warehouse, $customer, 'MQSELLOLD');
    movesQtyReserve($warehouse, $item, 'MQSELLOLD', 2);
    expect(movesQtyShelf($warehouse, $item))->toBe(10.0);
    movesQtySwitch(true);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false);

    expect($result['posted'])->toBeTrue()
        ->and(movesQtyShelf($warehouse, $item))->toBe(8.0)
        ->and(MarketplaceOnOrderReservation::count())->toBe(0);
});

it('does not subtract a moved reservation twice in the marketplace listing qty', function () {
    ['warehouse' => $warehouse, 'item' => $item] = movesQtyStock(10);
    $calculator = app(MarketplaceListingSellableCalculator::class);

    // Old rule: quantity 10, on_order 2 → 8.
    $old = movesQtyReserve($warehouse, $item, 'LIST-OLD', 2);
    WarehouseItem::applyOnOrderDelta($warehouse->id, $item->id, 2);
    expect($calculator->listingQtyForWarehouseItem($item->id, $warehouse->id))->toBe(8);

    // New rule on top: quantity 7, on_order 5, of which 3 already left quantity → 7 − 2 = 5.
    movesQtySwitch(true);
    movesQtyReserve($warehouse, $item, 'LIST-NEW', 3);
    WarehouseItem::applyOnOrderDelta($warehouse->id, $item->id, 3);
    expect(movesQtyShelf($warehouse, $item))->toBe(7.0)
        ->and($calculator->listingQtyForWarehouseItem($item->id, $warehouse->id))->toBe(5);

    // Convert the old row: quantity 5, on_order 5, all moved → 5.
    app(MarketplaceOnOrderQtyMover::class)->topUp($old);
    expect(movesQtyShelf($warehouse, $item))->toBe(5.0)
        ->and($calculator->listingQtyForWarehouseItem($item->id, $warehouse->id))->toBe(5);
});

it('lets the sale post for an order cancelled after it left, then requires it before Verify', function () {
    movesQtySwitch(true);
    ['warehouse' => $warehouse, 'customer' => $customer, 'item' => $item] = movesQtyStock(10);
    $order = movesQtySellableOrder($warehouse, $customer, 'MQCANCELAFTER', ['order_status' => 'CANCELLED']);
    movesQtyReserve($warehouse, $item, 'MQCANCELAFTER', 2);
    $eligibility = app(OmnichannelPostSellEligibility::class);

    // Cancel after handoff keeps the reservation: quantity 8, reservation 2.
    app(MarketplaceOnOrderCancelRelease::class)->releaseForOrder(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'MQCANCELAFTER');
    app(\App\Services\Marketplace\MarketplaceOnOrderLedgerSync::class)->syncPair($warehouse->id, $item->id);
    expect(movesQtyShelf($warehouse, $item))->toBe(8.0)
        ->and(movesQtyOnOrder($warehouse, $item))->toBe(2.0)
        ->and(MarketplaceOnOrderReservation::count())->toBe(1)
        ->and($eligibility->cancelledAfterLeavingStillNeedsSell($order->fresh()))->toBeTrue()
        ->and($eligibility->rejectReason($order->fresh()))->toBeNull()
        ->and($eligibility->canOfferManualPost($order->fresh()))->toBeTrue();

    // Verify may not create the sale itself.
    expect(app(OmnichannelReturnVerifySellBackfill::class)->ensureSellExists($order->fresh()))
        ->toBe(OmnichannelReturnVerifySellBackfill::SELL_FIRST_MESSAGE);
    expect(Transaction::query()->where('type', Transaction::TYPE_SELL)->count())->toBe(0);

    // Sale posted: reservation consumed, quantity stays 8.
    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false);
    expect($result['error'])->toBeNull()
        ->and($result['posted'])->toBeTrue()
        ->and(movesQtyShelf($warehouse, $item))->toBe(8.0)
        ->and(movesQtyOnOrder($warehouse, $item))->toBe(0.0)
        ->and(MarketplaceOnOrderReservation::count())->toBe(0)
        ->and($eligibility->cancelledAfterLeavingStillNeedsSell($order->fresh()))->toBeFalse();
});

it('keeps rejecting cancelled orders while the switch is off', function () {
    ['warehouse' => $warehouse, 'customer' => $customer, 'item' => $item] = movesQtyStock(10);
    $order = movesQtySellableOrder($warehouse, $customer, 'MQCANCELAFTEROFF', ['order_status' => 'CANCELLED']);
    movesQtyReserve($warehouse, $item, 'MQCANCELAFTEROFF', 2);

    expect(app(OmnichannelPostSellEligibility::class)->rejectReason($order->fresh()))->toBe('Order dibatalkan.');
});

it('still rejects an order cancelled before it left the warehouse', function () {
    movesQtySwitch(true);
    ['warehouse' => $warehouse, 'customer' => $customer, 'item' => $item] = movesQtyStock(10);
    $order = movesQtySellableOrder($warehouse, $customer, 'MQCANCELPRE', [
        'order_status' => 'CANCELLED',
        'ready_to_ship_cleared_at' => null,
    ]);
    movesQtyReserve($warehouse, $item, 'MQCANCELPRE', 2);

    expect(app(OmnichannelPostSellEligibility::class)->rejectReason($order->fresh()))->toBe('Order dibatalkan.');
});

it('saves the switch from omnichannel settings', function () {
    Permission::findOrCreate('omnichannel-settings-edit', 'web');
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-settings-edit');

    $this->actingAs($user)
        ->post(route('omnichannel.settings.on-order-moves-qty.update'), ['on_order_moves_qty' => '1'])
        ->assertRedirect()
        ->assertSessionHas('success');
    expect(app(MarketplaceOnOrderQtyMover::class)->enabled())->toBeTrue();

    $this->actingAs($user)
        ->post(route('omnichannel.settings.on-order-moves-qty.update'), ['on_order_moves_qty' => '0'])
        ->assertRedirect();
    expect(app(MarketplaceOnOrderQtyMover::class)->enabled())->toBeFalse();
});

it('offers and runs the manual sale post for an order cancelled after it left the warehouse', function () {
    movesQtySwitch(true);
    ['warehouse' => $warehouse, 'customer' => $customer, 'item' => $item] = movesQtyStock(10);
    movesQtyReserve($warehouse, $item, 'MQMANUALCANCEL', 2);
    movesQtySellableOrder($warehouse, $customer, 'MQMANUALCANCEL', ['order_status' => 'CANCELLED']);

    Permission::findOrCreate('omnichannel-orders', 'web');
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $this->actingAs($user)
        ->get(route('omnichannel.tiktok.show', 'MQMANUALCANCEL'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-manual-post-sell"', false);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.post-sell', ['channel' => 'tiktok', 'orderRef' => 'MQMANUALCANCEL']))
        ->assertSessionHas('success');

    expect(Transaction::query()->where('type', Transaction::TYPE_SELL)->count())->toBe(1)
        ->and(movesQtyShelf($warehouse, $item))->toBe(8.0)
        ->and(MarketplaceOnOrderReservation::count())->toBe(0);
});

it('cron batch posts the sale for an order cancelled after it left the warehouse', function () {
    movesQtySwitch(true);
    ['warehouse' => $warehouse, 'customer' => $customer, 'item' => $item] = movesQtyStock(10);
    movesQtyReserve($warehouse, $item, 'MQCRONCANCEL', 2);
    $order = movesQtySellableOrder($warehouse, $customer, 'MQCRONCANCEL', ['order_status' => 'CANCELLED']);

    expect((bool) $order->fresh()->post_sell_kpi_eligible)->toBeTrue()
        ->and((string) $order->fresh()->workflow_status)->toBe(\App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus::CANCELLED);

    $stats = app(OmnichannelShippedOrderPoster::class)->runBatch(null, 10, false);

    expect($stats['posted'])->toBe(1)
        ->and(movesQtyShelf($warehouse, $item))->toBe(8.0)
        ->and(movesQtyOnOrder($warehouse, $item))->toBe(0.0)
        ->and(MarketplaceOnOrderReservation::count())->toBe(0);

    // Posted once: the next run has nothing to do.
    expect(app(OmnichannelShippedOrderPoster::class)->runBatch(null, 10, false)['posted'])->toBe(0);
});

it('cron batch leaves cancelled orders alone while the switch is off', function () {
    ['warehouse' => $warehouse, 'customer' => $customer, 'item' => $item] = movesQtyStock(10);
    movesQtyReserve($warehouse, $item, 'MQCRONCANCELOFF', 2);
    movesQtySellableOrder($warehouse, $customer, 'MQCRONCANCELOFF', ['order_status' => 'CANCELLED']);

    expect(app(OmnichannelShippedOrderPoster::class)->runBatch(null, 10, false)['posted'])->toBe(0)
        ->and(Transaction::query()->where('type', Transaction::TYPE_SELL)->count())->toBe(0);
});

it('marks the order for the cron when the cancel arrives after handoff', function () {
    movesQtySwitch(true);
    ['warehouse' => $warehouse, 'customer' => $customer, 'item' => $item] = movesQtyStock(10);
    movesQtyReserve($warehouse, $item, 'MQLATECANCEL', 2);
    $order = movesQtySellableOrder($warehouse, $customer, 'MQLATECANCEL', ['order_status' => 'AWAITING_COLLECTION']);

    $order->fresh()->update(['order_status' => 'CANCELLED', 'last_event_at' => now()]);

    expect(MarketplaceOnOrderReservation::count())->toBe(1)
        ->and(movesQtyShelf($warehouse, $item))->toBe(8.0)
        ->and((bool) $order->fresh()->post_sell_kpi_eligible)->toBeTrue();

    expect(app(OmnichannelShippedOrderPoster::class)->runBatch(null, 10, false)['posted'])->toBe(1);
});

it('flags an order as Stok kurang on the order list when the shelf cannot cover it', function () {
    movesQtySwitch(true);
    ['warehouse' => $warehouse, 'item' => $item] = movesQtyStock(1);
    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'MQSHORTFLAG',
        'shop_ref' => '9001',
        'order_status' => 'AWAITING_SHIPMENT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    app(TikTokShopWebhookOnOrderApplicator::class)->applyLines(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'MQSHORTFLAG', $warehouse->id, [
        ['item_id' => $item->id, 'sku' => $item->code, 'qty' => 2],
    ]);

    $order->refresh();
    expect(movesQtyShelf($warehouse, $item))->toBe(0.0)
        ->and($order->error_status)->toBe(\App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus::ERROR_STOCK_SHORTAGE)
        ->and((string) $order->error_message)->toBe('Stok kurang: MOVE-SKU-1 (pesan 2, tersedia 1)');

    Permission::findOrCreate('omnichannel-orders', 'web');
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');
    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'q' => 'MQSHORTFLAG']))
        ->assertOk()
        ->assertSee('pesan 2, tersedia 1', false);

    // Stock arrives: the flag clears on the next refresh of the order.
    WarehouseItem::applyDelta($warehouse->id, $item->id, 5);
    app(\App\Services\Marketplace\MarketplaceChannelOrderWorkflowResolver::class)->refreshOrder($order->fresh());
    expect($order->fresh()->error_status)->toBeNull();
});

it('does not flag old-rule or fully covered orders as short', function () {
    ['warehouse' => $warehouse, 'item' => $item] = movesQtyStock(10);
    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'MQNOTSHORT',
        'shop_ref' => '9001',
        'order_status' => 'AWAITING_SHIPMENT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);
    movesQtyReserve($warehouse, $item, 'MQNOTSHORT', 2);
    movesQtySwitch(true);

    app(\App\Services\Marketplace\MarketplaceChannelOrderWorkflowResolver::class)->refreshOrder($order->fresh());

    expect($order->fresh()->error_status)->toBeNull();
});

it('moves the reservation instead of adding a second one when the order changed warehouse', function (bool $switchOn) {
    movesQtySwitch($switchOn);
    ['warehouse' => $warehouseA, 'item' => $item] = movesQtyStock(10, 'MOVE-WH-'.($switchOn ? 'ON' : 'OFF'));
    $warehouseB = Addrbook::factory()->warehouse()->create();
    WarehouseItem::create([
        'warehouse_id' => $warehouseB->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);
    $orderRef = 'WHMOVE'.($switchOn ? 'ON' : 'OFF');
    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'AWAITING_SHIPMENT',
        'aria_warehouse_id' => $warehouseA->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $applicator = app(TikTokShopWebhookOnOrderApplicator::class);
    $line = [['item_id' => $item->id, 'sku' => $item->code, 'qty' => 2]];
    $applicator->applyLines(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, $orderRef, $warehouseA->id, $line);
    // The order itself is re-mapped to gudang B, then arrives again.
    MarketplaceChannelOrder::query()->where('order_ref', $orderRef)->update(['aria_warehouse_id' => $warehouseB->id]);
    $applicator->applyLines(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, $orderRef, $warehouseB->id, $line);

    $rows = MarketplaceOnOrderReservation::query()->where('order_ref', $orderRef)->get();
    expect($rows)->toHaveCount(1)
        ->and((int) $rows->first()->warehouse_id)->toBe((int) $warehouseB->id)
        ->and((float) $rows->first()->qty)->toBe(2.0)
        ->and(movesQtyOnOrder($warehouseA, $item))->toBe(0.0)
        ->and(movesQtyOnOrder($warehouseB, $item))->toBe(2.0)
        ->and(movesQtyShelf($warehouseA, $item))->toBe(10.0)
        ->and(movesQtyShelf($warehouseB, $item))->toBe($switchOn ? 3.0 : 5.0)
        ->and((float) $rows->first()->qty_moved)->toBe($switchOn ? 2.0 : 0.0);
})->with([true, false]);
