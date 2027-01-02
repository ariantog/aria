<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus;
use App\Services\Marketplace\MarketplaceOnOrderLedgerSync;
use App\Services\Marketplace\MarketplaceOnOrderQtyMover;
use App\Services\Marketplace\OmnichannelOnOrderQtyConversionService;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelReturnVerifySellBackfill;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;

use function Pest\Laravel\actingAs;

/**
 * An order that left the warehouse without a SELL keeps its units out of quantity; the SELL posted later
 * takes them exactly once. Shelf starts at 10, the order is for 2.
 */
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
    Storage::fake('local');

    $this->warehouse = Addrbook::factory()->warehouse()->create();
    $this->customer = Addrbook::factory()->customer()->create();
    $this->item = Item::factory()->create([
        'code' => 'SHIPPED-SKU',
        'price' => 50000,
        'qty' => 10,
        'tiktok_shop_product_id' => 'PROD-1',
        'tiktok_shop_sku_id' => 'SKU-1',
    ]);
    WarehouseItem::create([
        'warehouse_id' => $this->warehouse->id,
        'item_id' => $this->item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);
    seedNativeShopCustomerMapping(
        MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        '9001',
        (int) $this->warehouse->id,
        (int) $this->customer->id,
    );
});

function shippedEvent(string $orderRef, string $status, $at = null): void
{
    DB::table('marketplace_webhook_events')->insert([
        'channel' => 'tiktok',
        'idempotency_key' => $orderRef.'-'.$status,
        'order_ref' => $orderRef,
        'order_status' => $status,
        'payload' => '{}',
        'received_at' => $at ?? now(),
    ]);
}

/** Order for 2 units, pushed as AWAITING_SHIPMENT; $reserve false = its reservation is already gone. */
function shippedOrder(string $orderRef, bool $reserve = true, $arrivedAt = null, array $overrides = []): MarketplaceChannelOrder
{
    $test = test();
    shippedEvent($orderRef, 'AWAITING_SHIPMENT', $arrivedAt);
    MarketplaceOrderShadow::create([
        'channel' => 'tiktok',
        'shop_id' => 9001,
        'external_order_sn' => $orderRef,
        'channel_status' => 'AWAITING_SHIPMENT',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => ['lines' => [[
            'sku' => 'SHIPPED-SKU',
            'qty' => 2,
            'amount' => 50000,
            'tiktok_shop_product_id' => 'PROD-1',
            'tiktok_shop_sku_id' => 'SKU-1',
        ]]],
        'last_event_at' => now(),
    ]);
    $order = createMarketplaceChannelOrder(array_merge([
        'channel' => 'tiktok',
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'AWAITING_SHIPMENT',
        'aria_warehouse_id' => $test->warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => $arrivedAt ?? now(),
        'marketplace_ordered_at' => now()->subHour(),
    ], $overrides));
    if ($reserve) {
        MarketplaceOnOrderReservation::query()->create([
            'channel' => 'tiktok',
            'order_ref' => $orderRef,
            'warehouse_id' => $test->warehouse->id,
            'item_id' => $test->item->id,
            'qty' => 2,
        ]);
        app(MarketplaceOnOrderLedgerSync::class)->syncPair((int) $test->warehouse->id, (int) $test->item->id);
    }

    return $order;
}

function shippedPush(MarketplaceChannelOrder $order, string $status): MarketplaceChannelOrder
{
    shippedEvent((string) $order->order_ref, $status);
    $order = $order->fresh();
    $order->order_status = $status;
    $order->save();

    return $order->fresh();
}

/** @return array{0: float, 1: float, 2: float} quantity, on_order, cached item total */
function shippedStock(): array
{
    $row = WarehouseItem::query()
        ->where('warehouse_id', test()->warehouse->id)
        ->where('item_id', test()->item->id)
        ->first();

    return [(float) $row->quantity, (float) $row->on_order, (float) test()->item->fresh()->qty];
}

function shippedUser(): User
{
    foreach (['omnichannel-orders', 'omnichannel-view', 'transactions-type-sell', 'transactions-create'] as $name) {
        Permission::findOrCreate($name, 'web');
    }
    $user = User::factory()->create(['id' => 1]);
    $user->givePermissionTo(['omnichannel-orders', 'omnichannel-view', 'transactions-type-sell', 'transactions-create']);

    return $user;
}

// ari, 2027-01-02: "sell should not be blocked, unless if it's cancelled before leaving the warehouse".
it('keeps the units out when the order completes, and the cron takes them once without scan or handoff', function () {
    $order = shippedOrder('LEFTA');
    expect(shippedStock())->toBe([8.0, 2.0, 8.0]);

    // Not shipped yet: nothing to post.
    app(OmnichannelShippedOrderPoster::class)->runBatch(null, 10, false);
    expect(Transaction::query()->where('type', Transaction::TYPE_SELL)->count())->toBe(0);

    $order = shippedPush($order, 'IN_TRANSIT');
    $order = shippedPush($order, 'COMPLETED');
    expect(shippedStock())->toBe([8.0, 2.0, 8.0])
        ->and($order->awb_scanned_at)->toBeNull()
        ->and($order->ready_to_ship_cleared_at)->toBeNull();

    app(OmnichannelShippedOrderPoster::class)->runBatch(null, 10, false);
    app(OmnichannelShippedOrderPoster::class)->runBatch(null, 10, false);

    expect(Transaction::query()->where('type', Transaction::TYPE_SELL)->count())->toBe(1)
        ->and(MarketplaceOnOrderReservation::count())->toBe(0)
        ->and(shippedStock())->toBe([8.0, 0.0, 8.0]);
});

it('takes the units once when the sale is typed in by hand, also with an empty shelf', function () {
    WarehouseItem::query()->where('item_id', $this->item->id)->update(['quantity' => 2]);
    $this->item->update(['qty' => 2]);
    $order = shippedPush(shippedOrder('LEFTB'), 'COMPLETED');
    expect(shippedStock())->toBe([0.0, 2.0, 0.0]);

    actingAs(shippedUser())->post(route('transactions.store'), [
        'type' => 'sell',
        'date' => now()->toDateString(),
        'sender_id' => $this->warehouse->id,
        'receiver_id' => $this->customer->id,
        'invoice' => app(OmnichannelPostSellEligibility::class)->resolveInvoice($order),
        'items' => [['item_id' => $this->item->id, 'quantity' => 2, 'price' => 50000, 'discount' => 0]],
    ])->assertSessionHasNoErrors();

    expect(Transaction::query()->where('type', Transaction::TYPE_SELL)->count())->toBe(1)
        ->and(MarketplaceOnOrderReservation::count())->toBe(0)
        ->and(shippedStock())->toBe([0.0, 0.0, 0.0]);
});

it('gives the reserved gudang its units back when the sale of a completed order is typed in from another gudang', function () {
    $other = Addrbook::factory()->warehouse()->create();
    WarehouseItem::create(['warehouse_id' => $other->id, 'item_id' => $this->item->id, 'quantity' => 5, 'on_order' => 0]);
    $order = shippedPush(shippedOrder('LEFTC'), 'COMPLETED');

    actingAs(shippedUser())->post(route('transactions.store'), [
        'type' => 'sell',
        'date' => now()->toDateString(),
        'sender_id' => $other->id,
        'receiver_id' => $this->customer->id,
        'invoice' => app(OmnichannelPostSellEligibility::class)->resolveInvoice($order),
        'items' => [['item_id' => $this->item->id, 'quantity' => 2, 'price' => 50000, 'discount' => 0]],
    ])->assertSessionHasNoErrors();

    expect(MarketplaceOnOrderReservation::count())->toBe(0)
        ->and(shippedStock()[0])->toBe(10.0)
        ->and((float) WarehouseItem::query()->where('warehouse_id', $other->id)->value('quantity'))->toBe(3.0);
});

it('still gives the units back when the order is cancelled before shipping', function () {
    shippedPush(shippedOrder('LEFTD'), 'CANCELLED');

    expect(MarketplaceOnOrderReservation::count())->toBe(0)
        ->and(shippedStock())->toBe([10.0, 0.0, 10.0]);
});

it('a cancel after shipping without a scan keeps the units, and the cron posts the sale before verify', function () {
    $order = shippedPush(shippedPush(shippedOrder('LEFTE'), 'IN_TRANSIT'), 'CANCELLED');
    $order->touch();
    expect(shippedStock())->toBe([8.0, 2.0, 8.0])
        // Verify never creates this sale on the fly: it waits for the cron or the button.
        ->and(app(OmnichannelReturnVerifySellBackfill::class)->ensureSellExists($order))
        ->toBe(OmnichannelReturnVerifySellBackfill::SELL_FIRST_MESSAGE)
        ->and(app(OmnichannelPostSellEligibility::class)->rejectReason($order->fresh()))->toBeNull()
        ->and($order->fresh()->error_status)->toBeNull()
        ->and((bool) $order->fresh()->post_sell_kpi_eligible)->toBeTrue();

    // It left the warehouse, so the cron posts it without a scan or a click.
    app(OmnichannelShippedOrderPoster::class)->runBatch(null, 10, false);

    expect(Transaction::query()->where('type', Transaction::TYPE_SELL)->count())->toBe(1)
        ->and(shippedStock())->toBe([8.0, 0.0, 8.0])
        ->and($order->fresh()->error_status)->toBeNull()
        ->and($order->fresh()->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::CANCELLED)
        ->and(app(OmnichannelReturnVerifySellBackfill::class)->ensureSellExists($order))->toBeNull();

    app(OmnichannelShippedOrderPoster::class)->runBatch(null, 10, false);
    expect(Transaction::query()->where('type', Transaction::TYPE_SELL)->count())->toBe(1);
});

it('still offers the button on the order page for a cancel after shipping, before the cron comes', function () {
    $order = shippedPush(shippedPush(shippedOrder('LEFTBTN'), 'IN_TRANSIT'), 'CANCELLED');
    $order->touch();

    $user = shippedUser();
    actingAs($user)->get(route('omnichannel.tiktok.show', 'LEFTBTN'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-manual-post-sell"', false);
    actingAs($user)->post(route('omnichannel.orders.post-sell', ['channel' => 'tiktok', 'orderRef' => 'LEFTBTN']))
        ->assertSessionHas('success');

    expect(shippedStock())->toBe([8.0, 0.0, 8.0])
        ->and($order->fresh()->error_status)->toBeNull();

    // The cron finds nothing left to post.
    app(OmnichannelShippedOrderPoster::class)->runBatch(null, 10, false);
    expect(Transaction::query()->where('type', Transaction::TYPE_SELL)->count())->toBe(1);
});

it('never posts a sale for an order cancelled before it left, scanned or not', function () {
    shippedPush(shippedOrder('NEVERLEFT'), 'CANCELLED');
    shippedPush(shippedOrder('SCANNED', overrides: ['awb_scanned_at' => now()]), 'CANCELLED');

    app(OmnichannelShippedOrderPoster::class)->runBatch(null, 10, false);

    expect(Transaction::query()->where('type', Transaction::TYPE_SELL)->count())->toBe(0)
        ->and(MarketplaceOnOrderReservation::count())->toBe(0)
        ->and(shippedStock())->toBe([10.0, 0.0, 10.0])
        ->and(MarketplaceChannelOrder::query()->whereNotNull('error_status')->count())->toBe(0);
});

it('lists wrongly returned units, corrects them once, and the later sale still takes them once', function () {
    $start = now()->subHours(5);
    $order = shippedOrder('LEFTF', reserve: false, arrivedAt: now()->subHours(2), overrides: ['order_status' => 'COMPLETED']);
    // Not hit by the bug: old order without proof, cancelled before shipping, and one that still has its reservation.
    shippedOrder('OLDONE', reserve: false, arrivedAt: now()->subDays(3), overrides: ['order_status' => 'COMPLETED']);
    shippedOrder('PRESHIP', reserve: false, overrides: ['order_status' => 'CANCELLED']);

    $this->artisan('omnichannel:on-order-qty-reclaim', ['--since' => $start->toDateTimeString()])
        ->expectsOutputToContain('Akan diambil lagi dari qty: 1 order, 2 unit')
        ->assertSuccessful();
    expect(shippedStock())->toBe([10.0, 0.0, 10.0]);

    $this->artisan('omnichannel:on-order-qty-reclaim', ['--since' => $start->toDateTimeString(), '--execute' => true])
        ->expectsOutputToContain('Diambil lagi dari qty: 1 order, 2 unit')
        ->assertSuccessful();
    expect(shippedStock())->toBe([8.0, 2.0, 8.0])
        ->and(MarketplaceOnOrderReservation::query()->pluck('order_ref')->all())->toBe(['LEFTF']);

    $this->artisan('omnichannel:on-order-qty-reclaim', ['--since' => $start->toDateTimeString(), '--execute' => true])
        ->expectsOutputToContain('Diambil lagi dari qty: 0 order')
        ->assertSuccessful();
    expect(shippedStock())->toBe([8.0, 2.0, 8.0]);

    // Completed is enough for the cron. Only this order: OLDONE would get its own sale in the same run.
    app(OmnichannelShippedOrderPoster::class)->runBatch(null, 10, false, 'LEFTF');
    expect(shippedStock())->toBe([8.0, 0.0, 8.0])
        ->and(Transaction::query()->where('type', Transaction::TYPE_SELL)->count())->toBe(1);
});

it('finds orders from the conversion log and corrects them in the gudang of the order', function () {
    // Real conversion run: LEFTG is converted, DONE is a leftover of an order that already has its SELL.
    $order = shippedOrder('LEFTG', reserve: false, arrivedAt: now()->subDays(2));
    shippedOrder('DONE', reserve: false, arrivedAt: now()->subDays(2), overrides: ['order_status' => 'IN_TRANSIT']);
    Transaction::factory()->create(['type' => Transaction::TYPE_SELL, 'invoice' => 'TT-DONE', 'sender_id' => $this->warehouse->id]);
    foreach (['LEFTG', 'DONE'] as $ref) {
        MarketplaceOnOrderReservation::withoutEvents(fn () => MarketplaceOnOrderReservation::query()->create([
            'channel' => 'tiktok',
            'order_ref' => $ref,
            'warehouse_id' => $this->warehouse->id,
            'item_id' => $this->item->id,
            'qty' => 2,
        ]));
    }
    app(OmnichannelOnOrderQtyConversionService::class)->convert(cleanStale: true);
    // Cleaning the leftover gave nothing back: only LEFTG's 2 units moved.
    expect(shippedStock()[0])->toBe(8.0);

    // The old completed-release: row deleted, units back in quantity. The order has since been locked elsewhere.
    MarketplaceOnOrderReservation::query()->where('order_ref', 'LEFTG')->first()->delete();
    $locked = Addrbook::factory()->warehouse()->create();
    WarehouseItem::create(['warehouse_id' => $locked->id, 'item_id' => $this->item->id, 'quantity' => 1, 'on_order' => 0]);
    MarketplaceChannelOrder::withoutEvents(fn () => $order->fresh()->forceFill([
        'order_status' => 'COMPLETED',
        'aria_warehouse_id' => $locked->id,
    ])->save());

    $this->artisan('omnichannel:on-order-qty-reclaim', ['--execute' => true])
        ->expectsOutputToContain('Diambil lagi dari qty: 1 order, 1 unit · kurang stok: 1 unit')
        ->expectsOutputToContain('Reservasi sisa yang dihapus saat konversi: 1 baris, unit yang kembali ke qty karenanya: 0')
        ->assertSuccessful();

    $row = MarketplaceOnOrderReservation::query()->sole();
    expect([$row->order_ref, (int) $row->warehouse_id, (float) $row->qty, (float) $row->qty_moved])
        ->toBe(['LEFTG', (int) $locked->id, 2.0, 1.0])
        ->and(shippedStock()[0])->toBe(10.0)
        ->and((float) WarehouseItem::query()->where('warehouse_id', $locked->id)->value('quantity'))->toBe(0.0)
        ->and(app(MarketplaceOnOrderQtyMover::class)->movedSum((int) $locked->id, (int) $this->item->id))->toBe(1.0);
});

it('corrects a cancelled order only when it is named, with the SKU from the conversion log', function () {
    // As on the server: a TikTok order without stored item lines, converted, shipped, then cancelled.
    $order = shippedOrder('LEFTH', reserve: false, arrivedAt: now()->subDays(2));
    MarketplaceOrderShadow::query()->where('external_order_sn', 'LEFTH')->delete();
    MarketplaceOnOrderReservation::withoutEvents(fn () => MarketplaceOnOrderReservation::query()->create([
        'channel' => 'tiktok', 'order_ref' => 'LEFTH', 'warehouse_id' => $this->warehouse->id, 'item_id' => $this->item->id, 'qty' => 2,
    ]));
    app(OmnichannelOnOrderQtyConversionService::class)->convert(cleanStale: true);
    MarketplaceOnOrderReservation::query()->sole()->delete();
    shippedEvent('LEFTH', 'IN_TRANSIT');
    MarketplaceChannelOrder::withoutEvents(fn () => $order->fresh()->forceFill(['order_status' => 'CANCEL'])->save());
    expect(shippedStock()[0])->toBe(10.0);

    $this->artisan('omnichannel:on-order-qty-reclaim', ['--execute' => true])
        ->expectsOutputToContain('Diambil lagi dari qty: 0 order, 0 unit · kurang stok: 0 unit · perlu dicek sendiri: 1')
        ->expectsOutputToContain('SHIPPED-SKU x2')
        ->assertSuccessful();
    expect(shippedStock()[0])->toBe(10.0);

    $this->artisan('omnichannel:on-order-qty-reclaim', ['--execute' => true, '--order' => ['LEFTH']])
        ->expectsOutputToContain('Diambil lagi dari qty: 1 order, 2 unit')
        ->assertSuccessful();
    expect(shippedStock()[0])->toBe(8.0);
});

it('asks for --since when the server has no trace of when the rule started', function () {
    $this->artisan('omnichannel:on-order-qty-reclaim')->expectsOutputToContain('--since')->assertFailed();
});
