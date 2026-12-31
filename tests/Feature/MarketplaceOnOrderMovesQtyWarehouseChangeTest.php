<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Transaction;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderWarehousePersist;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelOnOrderQtyConversionService;
use App\Services\Marketplace\OmnichannelSettingStore;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;
use App\Services\Marketplace\ShopeePushWebhookOnOrderApplicator;

/*
 * Old problem (pickup realign fix): the order arrives for gudang A, the AWB / Shopee pickup turns out
 * to be gudang B. Order, reservation and sale must all end up in B — also with "reserve moves quantity" on.
 */

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.refresh_shopee_warehouse_before_post' => true,
        'marketplace.post_sell.refresh_shopee_warehouse_api_on_post' => false,
        'marketplace.on_order.enabled' => true,
    ]);
});

function whChangeSwitch(bool $on): void
{
    app(OmnichannelSettingStore::class)->set(OmnichannelSettingStore::KEY_ON_ORDER_MOVES_QTY, $on ? '1' : '0');
}

/**
 * Shopee order of 2 mapped to gudang A (WTC) whose real pickup is gudang B (CITOS). No reservation yet.
 *
 * @return array{a: Addrbook, b: Addrbook, item: Item, order: MarketplaceChannelOrder, ref: string, lines: list<array<string, mixed>>}
 */
function whChangeFixture(string $orderRef, float $stockA = 10, float $stockB = 5): array
{
    $shopRef = '76610113';
    $a = Addrbook::factory()->warehouse()->create(['name' => 'Online - WTC']);
    $b = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS']);
    $customer = Addrbook::factory()->customer()->create();

    foreach ([[$a, 'ID00UUL4Z'], [$b, 'ID00XPBYZ']] as [$wh, $loc]) {
        MarketplaceWarehouseSync::query()->create([
            'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
            'shop_ref' => $shopRef,
            'platform_warehouse_id' => '0',
            'platform_location_id' => $loc,
            'platform_warehouse_name' => $wh->name,
            'warehouse_id' => $wh->id,
            'customer_id' => $customer->id,
        ]);
    }

    $code = 'WHCHG-'.$orderRef;
    $item = Item::factory()->create([
        'code' => $code,
        'price' => 100000,
        'qty' => $stockA + $stockB,
        'shopee_item_id' => 880300 + random_int(1, 90000),
        'shopee_model_id' => 990300 + random_int(1, 90000),
    ]);

    WarehouseItem::create(['warehouse_id' => $a->id, 'item_id' => $item->id, 'quantity' => $stockA, 'on_order' => 0]);
    WarehouseItem::create(['warehouse_id' => $b->id, 'item_id' => $item->id, 'quantity' => $stockB, 'on_order' => 0]);

    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'SHIPPED',
        'platform_location_id' => 'ID00UUL4Z',
        'aria_warehouse_id' => $a->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ]));

    $lines = [[
        'sku' => $code,
        'qty' => 2,
        'amount' => 200000,
        'shopee_item_id' => (int) $item->shopee_item_id,
        'shopee_model_id' => (int) $item->shopee_model_id,
    ]];

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => (int) $shopRef,
        'external_order_sn' => $orderRef,
        'channel_status' => 'SHIPPED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_MATCHED,
        'line_summary' => ['lines' => $lines],
        'channel_payload' => [
            'response' => [
                'order_list' => [[
                    'order_status' => 'SHIPPED',
                    'item_list' => [[
                        'item_id' => (int) $item->shopee_item_id,
                        'model_id' => (int) $item->shopee_model_id,
                        'model_sku' => $code,
                        'model_quantity_purchased' => 2,
                        'model_discounted_price' => 100000,
                        'product_location_id' => ['ID00XPBYZ'],
                    ]],
                ]],
            ],
        ],
        'last_event_at' => now(),
        'updated_at' => now(),
    ]);

    return ['a' => $a, 'b' => $b, 'item' => $item, 'order' => $order, 'ref' => $orderRef, 'lines' => $lines];
}

/** @return array{0: float, 1: float} quantity, on_order */
function whChangeStock(Addrbook $warehouse, Item $item): array
{
    $row = WarehouseItem::query()->where('warehouse_id', $warehouse->id)->where('item_id', $item->id)->first();

    return [(float) $row->quantity, (float) $row->on_order];
}

function whChangeReserveInA(array $f): void
{
    app(ShopeePushWebhookOnOrderApplicator::class)
        ->applyLines(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, $f['ref'], $f['a']->id, $f['lines']);
}

function whChangePickupShowsB(array $f): void
{
    app(MarketplaceChannelOrderWarehousePersist::class)->persistFromDetail($f['order']->fresh(), [
        'item_list' => [['product_location_id' => ['ID00XPBYZ']]],
    ]);
}

it('moves order, reservation and sale to gudang B, returning A once and deducting B once', function () {
    whChangeSwitch(true);
    $f = whChangeFixture('261231WHCHGFULL');

    whChangeReserveInA($f);
    expect(whChangeStock($f['a'], $f['item']))->toBe([8.0, 2.0])
        ->and(whChangeStock($f['b'], $f['item']))->toBe([5.0, 0.0]);

    whChangePickupShowsB($f);
    expect((int) $f['order']->fresh()->aria_warehouse_id)->toBe((int) $f['b']->id)
        ->and(whChangeStock($f['a'], $f['item']))->toBe([10.0, 0.0])
        ->and(whChangeStock($f['b'], $f['item']))->toBe([3.0, 2.0]);

    // A later webhook still names gudang A: the reservation must not bounce back or be duplicated.
    whChangeReserveInA($f);
    $rows = MarketplaceOnOrderReservation::query()->where('order_ref', $f['ref'])->get();
    expect($rows)->toHaveCount(1)
        ->and((int) $rows->first()->warehouse_id)->toBe((int) $f['b']->id)
        ->and((float) $rows->first()->qty_moved)->toBe(2.0)
        ->and(whChangeStock($f['a'], $f['item']))->toBe([10.0, 0.0])
        ->and(whChangeStock($f['b'], $f['item']))->toBe([3.0, 2.0]);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($f['order']->fresh(), false);
    expect($result['error'])->toBeNull()->and($result['posted'])->toBeTrue();

    $order = $f['order']->fresh();
    expect((int) $order->aria_warehouse_id)->toBe((int) $f['b']->id)
        ->and((int) Transaction::find($order->posted_transaction_id)->sender_id)->toBe((int) $f['b']->id)
        ->and(whChangeStock($f['a'], $f['item']))->toBe([10.0, 0.0])
        ->and(whChangeStock($f['b'], $f['item']))->toBe([3.0, 0.0])
        ->and(MarketplaceOnOrderReservation::query()->where('order_ref', $f['ref'])->count())->toBe(0)
        ->and((float) $f['item']->fresh()->qty)->toBe(13.0);
});

it('moves the reservation at sale time when the order is still mapped to gudang A', function () {
    whChangeSwitch(true);
    $f = whChangeFixture('261231WHCHGPOST');
    whChangeReserveInA($f);
    expect(whChangeStock($f['a'], $f['item']))->toBe([8.0, 2.0]);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($f['order']->fresh(), false);
    expect($result['error'])->toBeNull()->and($result['posted'])->toBeTrue();

    $order = $f['order']->fresh();
    expect((int) $order->aria_warehouse_id)->toBe((int) $f['b']->id)
        ->and((int) Transaction::find($order->posted_transaction_id)->sender_id)->toBe((int) $f['b']->id)
        ->and(whChangeStock($f['a'], $f['item']))->toBe([10.0, 0.0])
        ->and(whChangeStock($f['b'], $f['item']))->toBe([3.0, 0.0])
        ->and(MarketplaceOnOrderReservation::query()->where('order_ref', $f['ref'])->count())->toBe(0);
});

it('gives gudang A everything back and holds only what gudang B has when B is short', function () {
    whChangeSwitch(true);
    $f = whChangeFixture('261231WHCHGSHORT', 10, 1);
    whChangeReserveInA($f);
    whChangePickupShowsB($f);

    $row = MarketplaceOnOrderReservation::query()->where('order_ref', $f['ref'])->first();
    expect((int) $row->warehouse_id)->toBe((int) $f['b']->id)
        ->and((float) $row->qty)->toBe(2.0)
        ->and((float) $row->qty_moved)->toBe(1.0)
        ->and(whChangeStock($f['a'], $f['item']))->toBe([10.0, 0.0])
        ->and(whChangeStock($f['b'], $f['item']))->toBe([0.0, 2.0]);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($f['order']->fresh(), false);
    expect($result['posted'])->toBeFalse()
        ->and(whChangeStock($f['a'], $f['item']))->toBe([10.0, 0.0])
        ->and(whChangeStock($f['b'], $f['item'])[0])->toBe(0.0)
        ->and(Transaction::query()->where('type', Transaction::TYPE_SELL)->count())->toBe(0);
});

it('handles an order reserved before the switch and converted since', function () {
    whChangeSwitch(false);
    $f = whChangeFixture('261231WHCHGCONV');
    whChangeReserveInA($f);
    expect(whChangeStock($f['a'], $f['item']))->toBe([10.0, 2.0]);

    whChangeSwitch(true);
    app(OmnichannelOnOrderQtyConversionService::class)->convert();
    expect(whChangeStock($f['a'], $f['item']))->toBe([8.0, 2.0]);

    whChangePickupShowsB($f);
    expect(whChangeStock($f['a'], $f['item']))->toBe([10.0, 0.0])
        ->and(whChangeStock($f['b'], $f['item']))->toBe([3.0, 2.0]);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($f['order']->fresh(), false);
    expect($result['error'])->toBeNull()->and($result['posted'])->toBeTrue()
        ->and(whChangeStock($f['a'], $f['item']))->toBe([10.0, 0.0])
        ->and(whChangeStock($f['b'], $f['item']))->toBe([3.0, 0.0])
        ->and(MarketplaceOnOrderReservation::query()->where('order_ref', $f['ref'])->count())->toBe(0);
});

it('handles an old-rule reservation that was never converted', function () {
    whChangeSwitch(false);
    $f = whChangeFixture('261231WHCHGOLD');
    whChangeReserveInA($f);
    whChangeSwitch(true);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($f['order']->fresh(), false);
    expect($result['error'])->toBeNull()->and($result['posted'])->toBeTrue()
        ->and(whChangeStock($f['a'], $f['item']))->toBe([10.0, 0.0])
        ->and(whChangeStock($f['b'], $f['item']))->toBe([3.0, 0.0]);
});

/*
 * Frozen fulfilment gudang (PRs #1534, #1538, #1546, #1561): once the first authoritative Shopee pickup
 * mapped the order, AWB enrich and later webhooks must not move it — and the reservation follows the order.
 */

/** Order frozen at gudang A while Shopee's stored / incoming pickup says gudang B. */
function whChangeFrozenFixture(string $orderRef): array
{
    $f = whChangeFixture($orderRef);
    $f['order']->forceFill(['fulfilment_warehouse_frozen_at' => now()->subHour()])->save();
    whChangeReserveInA($f);

    return $f;
}

function whChangeExpectStillInA(array $f): void
{
    $rows = MarketplaceOnOrderReservation::query()->where('order_ref', $f['ref'])->get();
    expect((int) $f['order']->fresh()->aria_warehouse_id)->toBe((int) $f['a']->id)
        ->and($rows)->toHaveCount(1)
        ->and((int) $rows->first()->warehouse_id)->toBe((int) $f['a']->id)
        ->and((float) $rows->first()->qty_moved)->toBe(2.0)
        ->and(whChangeStock($f['a'], $f['item']))->toBe([8.0, 2.0])
        ->and(whChangeStock($f['b'], $f['item']))->toBe([5.0, 0.0]);
}

it('changes nothing for a frozen order when AWB enrich and webhooks name another gudang', function () {
    whChangeSwitch(true);
    $f = whChangeFrozenFixture('261231WHFROZEN1');
    whChangeExpectStillInA($f);

    // AWB enrich / get_order_detail says pickup is B.
    whChangePickupShowsB($f);
    whChangeExpectStillInA($f);

    // Reserve path called directly with B.
    app(ShopeePushWebhookOnOrderApplicator::class)
        ->applyLines(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, $f['ref'], $f['b']->id, $f['lines']);
    whChangeExpectStillInA($f);

    // Enrich reserve path with an order detail row whose pickup is B and no preferred gudang.
    app(ShopeePushWebhookOnOrderApplicator::class)->applyFromEnrichedChannelOrder(
        76610113,
        $f['ref'],
        'READY_TO_SHIP',
        [
            'order_sn' => $f['ref'],
            'order_status' => 'READY_TO_SHIP',
            'item_list' => [[
                'item_id' => (int) $f['item']->shopee_item_id,
                'model_id' => (int) $f['item']->shopee_model_id,
                'model_sku' => $f['item']->code,
                'model_quantity_purchased' => 2,
                'model_discounted_price' => 100000,
                'product_location_id' => ['ID00XPBYZ'],
            ]],
        ],
    );
    whChangeExpectStillInA($f);

    // Sale posts from the frozen gudang A, once.
    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($f['order']->fresh(), false);
    expect($result['error'])->toBeNull()->and($result['posted'])->toBeTrue();

    $order = $f['order']->fresh();
    expect((int) $order->aria_warehouse_id)->toBe((int) $f['a']->id)
        ->and((int) Transaction::find($order->posted_transaction_id)->sender_id)->toBe((int) $f['a']->id)
        ->and(whChangeStock($f['a'], $f['item']))->toBe([8.0, 0.0])
        ->and(whChangeStock($f['b'], $f['item']))->toBe([5.0, 0.0])
        ->and(MarketplaceOnOrderReservation::query()->where('order_ref', $f['ref'])->count())->toBe(0);
});

it('changes nothing for a frozen order while the switch is off', function () {
    whChangeSwitch(false);
    $f = whChangeFrozenFixture('261231WHFROZEN2');

    whChangePickupShowsB($f);
    app(ShopeePushWebhookOnOrderApplicator::class)
        ->applyLines(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, $f['ref'], $f['b']->id, $f['lines']);

    $rows = MarketplaceOnOrderReservation::query()->where('order_ref', $f['ref'])->get();
    expect((int) $f['order']->fresh()->aria_warehouse_id)->toBe((int) $f['a']->id)
        ->and($rows)->toHaveCount(1)
        ->and((int) $rows->first()->warehouse_id)->toBe((int) $f['a']->id)
        ->and(whChangeStock($f['a'], $f['item']))->toBe([10.0, 2.0])
        ->and(whChangeStock($f['b'], $f['item']))->toBe([5.0, 0.0]);
});

it('makes the first reservation in the frozen gudang even when the payload names another', function () {
    whChangeSwitch(true);
    $f = whChangeFixture('261231WHFROZEN3');
    $f['order']->forceFill(['fulfilment_warehouse_frozen_at' => now()->subHour()])->save();

    // No reservation yet; the reserve call names gudang B while the order is locked to A.
    app(ShopeePushWebhookOnOrderApplicator::class)
        ->applyLines(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, $f['ref'], $f['b']->id, $f['lines']);

    whChangeExpectStillInA($f);
});

it('reports and repairs an old reservation that sits outside the order gudang', function () {
    whChangeSwitch(true);
    $f = whChangeFixture('261231WHMISPLACED');
    // Leftover from before the fix: reserved in B while the order is (and stays) in A.
    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $f['ref'],
        'warehouse_id' => $f['b']->id,
        'item_id' => $f['item']->id,
        'qty' => 2,
    ]);
    expect(whChangeStock($f['b'], $f['item'])[0])->toBe(3.0);

    $types = collect(app(OmnichannelOnOrderQtyConversionService::class)->check()['problems'])->pluck('type');
    expect($types)->toContain('reservation_not_in_order_warehouse');

    whChangeReserveInA($f);

    whChangeExpectStillInA($f);
    $types = collect(app(OmnichannelOnOrderQtyConversionService::class)->check()['problems'])->pluck('type');
    expect($types)->not->toContain('reservation_not_in_order_warehouse');
});
