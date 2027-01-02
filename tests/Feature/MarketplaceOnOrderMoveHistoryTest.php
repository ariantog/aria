<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\ItemMarketplaceLink;
use App\Models\Jubeliosync;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderMove;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceOnOrderCancelRelease;
use App\Services\Marketplace\MarketplaceOnOrderLedgerSync;
use App\Services\Marketplace\MarketplaceOnOrderMoveHistory;
use App\Services\Marketplace\MarketplaceOnOrderQtyMover;
use App\Services\Marketplace\MarketplaceOnOrderReservationWarehouseMove;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelOnOrderQtyConversionService;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;
use App\Services\Marketplace\TikTokShopWebhookOnOrderApplicator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * On_order history (step 1, history only): every take and give-back of reserved units writes one line,
 * and quantity / on_order behave exactly as before.
 */
beforeEach(function () {
    config([
        'marketplace.on_order.enabled' => true,
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
        'tiktok_shop.driver' => 'mock',
        'tiktok_shop.enrich_commerce_platform' => false,
    ]);
    MarketplaceOnOrderMoveHistory::flushCache();
});

afterEach(function () {
    MarketplaceOnOrderMoveHistory::flushCache();
});

/**
 * @return array{warehouse: Addrbook, customer: Addrbook, item: Item}
 */
function historyStock(float $quantity = 10, string $code = 'HIST-SKU-1'): array
{
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Gudang Riwayat']);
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

function historyReserve(Addrbook $warehouse, Item $item, string $orderRef, float $qty): MarketplaceOnOrderReservation
{
    return MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => $qty,
    ]);
}

function historyShelf(Addrbook $warehouse, Item $item): float
{
    return (float) WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->value('quantity');
}

/**
 * @return list<array{units: float, reason: string, quantity: string, held: string, warehouse_id: int}>
 */
function historyLines(?string $orderRef = null): array
{
    return MarketplaceOnOrderMove::query()
        ->when($orderRef !== null, fn ($q) => $q->where('order_ref', $orderRef))
        ->orderBy('id')
        ->get()
        ->map(fn (MarketplaceOnOrderMove $line): array => [
            'units' => (float) $line->units,
            'reason' => (string) $line->reason,
            'quantity' => (float) $line->quantity_before.' > '.(float) $line->quantity_after,
            'held' => (float) $line->held_before.' > '.(float) $line->held_after,
            'warehouse_id' => (int) $line->warehouse_id,
        ])
        ->all();
}

function historySellableOrder(Addrbook $warehouse, Addrbook $customer, string $orderRef): MarketplaceChannelOrder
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

    return createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ]));
}

it('writes a line when an order arrives and takes its units', function () {
    ['warehouse' => $warehouse, 'item' => $item] = historyStock(10);

    $row = historyReserve($warehouse, $item, 'HIST-ARRIVE', 2);

    expect(historyShelf($warehouse, $item))->toBe(8.0)
        ->and(historyLines())->toBe([
            ['units' => 2.0, 'reason' => 'reserved', 'quantity' => '10 > 8', 'held' => '0 > 2', 'warehouse_id' => $warehouse->id],
        ]);

    $line = MarketplaceOnOrderMove::query()->first();
    expect((int) $line->reservation_id)->toBe((int) $row->id)
        ->and($line->channel)->toBe('tiktok')
        ->and($line->order_ref)->toBe('HIST-ARRIVE')
        ->and((int) $line->item_id)->toBe((int) $item->id)
        ->and($line->transaction_id)->toBeNull()
        ->and($line->created_at)->not->toBeNull();
});

it('writes only the units the shelf could give when stock is short', function () {
    ['warehouse' => $warehouse, 'item' => $item] = historyStock(1);

    $row = historyReserve($warehouse, $item, 'HIST-SHORT', 2);

    expect((float) $row->fresh()->qty_moved)->toBe(1.0)
        ->and(historyLines())->toBe([
            ['units' => 1.0, 'reason' => 'reserved', 'quantity' => '1 > 0', 'held' => '0 > 1', 'warehouse_id' => $warehouse->id],
        ]);
});

it('writes nothing when nothing moves: empty shelf, or a virtual warehouse', function () {
    ['warehouse' => $warehouse, 'item' => $item] = historyStock(0);
    historyReserve($warehouse, $item, 'HIST-EMPTY', 2);

    $virtual = Addrbook::factory()->create(['type' => Addrbook::TYPE_V_WAREHOUSE]);
    WarehouseItem::create(['warehouse_id' => $virtual->id, 'item_id' => $item->id, 'quantity' => 10, 'on_order' => 0]);
    historyReserve($virtual, $item, 'HIST-VIRTUAL', 2);

    expect(MarketplaceOnOrderMove::count())->toBe(0);
});

it('writes a line when the order is cancelled and the units go back', function () {
    ['warehouse' => $warehouse, 'item' => $item] = historyStock(10);
    historyReserve($warehouse, $item, 'HIST-CANCEL', 2);

    app(MarketplaceOnOrderCancelRelease::class)->releaseForOrder(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'HIST-CANCEL');

    expect(historyShelf($warehouse, $item))->toBe(10.0)
        ->and(MarketplaceOnOrderReservation::count())->toBe(0)
        ->and(historyLines())->toBe([
            ['units' => 2.0, 'reason' => 'reserved', 'quantity' => '10 > 8', 'held' => '0 > 2', 'warehouse_id' => $warehouse->id],
            ['units' => -2.0, 'reason' => 'cancelled', 'quantity' => '8 > 10', 'held' => '2 > 0', 'warehouse_id' => $warehouse->id],
        ]);
});

it('writes a line for the one unit that comes back when 1 of 2 is cancelled', function () {
    ['warehouse' => $warehouse, 'item' => $item] = historyStock(10);
    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'HIST-PARTIAL',
        'shop_ref' => '9001',
        'order_status' => 'AWAITING_SHIPMENT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $applicator = app(TikTokShopWebhookOnOrderApplicator::class);
    $applicator->applyLines(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'HIST-PARTIAL', $warehouse->id, [
        ['item_id' => $item->id, 'sku' => $item->code, 'qty' => 2],
    ]);
    $applicator->applyLines(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'HIST-PARTIAL', $warehouse->id, [
        ['item_id' => $item->id, 'sku' => $item->code, 'qty' => 1],
    ]);

    expect(historyShelf($warehouse, $item))->toBe(9.0)
        ->and(historyLines())->toBe([
            ['units' => 2.0, 'reason' => 'reserved', 'quantity' => '10 > 8', 'held' => '0 > 2', 'warehouse_id' => $warehouse->id],
            ['units' => -1.0, 'reason' => 'partial_cancel', 'quantity' => '8 > 9', 'held' => '2 > 1', 'warehouse_id' => $warehouse->id],
        ]);
});

it('writes a line with the sale when the sale posts', function () {
    ['warehouse' => $warehouse, 'customer' => $customer, 'item' => $item] = historyStock(10);
    $order = historySellableOrder($warehouse, $customer, 'HISTSELL');
    historyReserve($warehouse, $item, 'HISTSELL', 2);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false);

    expect($result['error'])->toBeNull()
        ->and($result['posted'])->toBeTrue()
        // The units go back to quantity and the sale deducts them: quantity ends where it was.
        ->and(historyShelf($warehouse, $item))->toBe(8.0)
        ->and(historyLines())->toBe([
            ['units' => 2.0, 'reason' => 'reserved', 'quantity' => '10 > 8', 'held' => '0 > 2', 'warehouse_id' => $warehouse->id],
            ['units' => -2.0, 'reason' => 'sold', 'quantity' => '8 > 10', 'held' => '2 > 0', 'warehouse_id' => $warehouse->id],
        ]);

    $sell = Transaction::query()->where('type', Transaction::TYPE_SELL)->firstOrFail();
    expect((int) MarketplaceOnOrderMove::query()->where('reason', 'sold')->value('transaction_id'))->toBe((int) $sell->id);
});

it('writes a give-back in the old warehouse and a take in the new one when the order changes warehouse', function () {
    ['warehouse' => $a, 'item' => $item] = historyStock(10);
    $b = Addrbook::factory()->warehouse()->create();
    WarehouseItem::create(['warehouse_id' => $b->id, 'item_id' => $item->id, 'quantity' => 5, 'on_order' => 0]);
    $row = historyReserve($a, $item, 'HIST-MOVE', 2);

    app(MarketplaceOnOrderReservationWarehouseMove::class)
        ->moveFromOtherWarehouse(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'HIST-MOVE', $b->id, $item->id);

    expect(historyShelf($a, $item))->toBe(10.0)
        ->and(historyShelf($b, $item))->toBe(3.0)
        ->and(historyLines())->toBe([
            ['units' => 2.0, 'reason' => 'reserved', 'quantity' => '10 > 8', 'held' => '0 > 2', 'warehouse_id' => $a->id],
            ['units' => -2.0, 'reason' => 'warehouse_changed', 'quantity' => '8 > 10', 'held' => '2 > 0', 'warehouse_id' => $a->id],
            ['units' => 2.0, 'reason' => 'warehouse_changed', 'quantity' => '5 > 3', 'held' => '0 > 2', 'warehouse_id' => $b->id],
        ])
        ->and(MarketplaceOnOrderMove::query()->where('reservation_id', $row->id)->count())->toBe(3)
        ->and(app(MarketplaceOnOrderMoveHistory::class)->check()['problems'])->toBe([]);
});

it('marks more units taken for an existing reservation as topped up', function () {
    ['warehouse' => $warehouse, 'item' => $item] = historyStock(1);
    $row = historyReserve($warehouse, $item, 'HIST-TOPUP', 2);
    WarehouseItem::applyDelta($warehouse->id, $item->id, 5);

    app(MarketplaceOnOrderQtyMover::class)->topUp(MarketplaceOnOrderReservation::query()->findOrFail($row->id));

    expect(historyLines())->toBe([
        ['units' => 1.0, 'reason' => 'reserved', 'quantity' => '1 > 0', 'held' => '0 > 1', 'warehouse_id' => $warehouse->id],
        ['units' => 1.0, 'reason' => 'topped_up', 'quantity' => '5 > 4', 'held' => '1 > 2', 'warehouse_id' => $warehouse->id],
    ]);
});

it('keeps the reason of the innermost step and forgets it afterwards', function () {
    ['warehouse' => $warehouse, 'item' => $item] = historyStock(10);

    MarketplaceOnOrderMoveHistory::within(MarketplaceOnOrderMove::REASON_CORRECTION, function () use ($warehouse, $item): void {
        historyReserve($warehouse, $item, 'HIST-CTX-1', 1);
        app(MarketplaceOnOrderCancelRelease::class)->releaseForOrder(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'HIST-CTX-1');
    });
    historyReserve($warehouse, $item, 'HIST-CTX-2', 1);

    expect(array_column(historyLines(), 'reason'))->toBe(['correction', 'cancelled', 'reserved']);
});

it('still moves the stock when a history line cannot be written', function () {
    ['warehouse' => $warehouse, 'item' => $item] = historyStock(10);
    historyReserve($warehouse, $item, 'HIST-OK', 1);

    // The table disappears while a worker still believes it is there.
    Schema::drop(MarketplaceOnOrderMoveHistory::TABLE);

    $row = historyReserve($warehouse, $item, 'HIST-NOTABLE', 2);
    expect(historyShelf($warehouse, $item))->toBe(7.0)
        ->and((float) $row->fresh()->qty_moved)->toBe(2.0);

    app(MarketplaceOnOrderCancelRelease::class)->releaseForOrder(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'HIST-NOTABLE');
    expect(historyShelf($warehouse, $item))->toBe(9.0);
});

it('does nothing, and breaks nothing, before the history table is installed', function () {
    Schema::drop(MarketplaceOnOrderMoveHistory::TABLE);
    MarketplaceOnOrderMoveHistory::flushCache();
    ['warehouse' => $warehouse, 'item' => $item] = historyStock(10);

    historyReserve($warehouse, $item, 'HIST-BEFORE-MIGRATE', 2);
    app(MarketplaceOnOrderLedgerSync::class)->syncPair($warehouse->id, $item->id);

    $history = app(MarketplaceOnOrderMoveHistory::class);
    expect(historyShelf($warehouse, $item))->toBe(8.0)
        ->and($history->ready())->toBeFalse()
        ->and($history->pageForItem($item->id, true))->toBeNull()
        ->and($history->check())->toBe(['ready' => false, 'lines_checked' => 0, 'problems' => []])
        ->and($history->writeOpeningLines(true)['ready'])->toBeFalse();

    $this->artisan('omnichannel:on-order-history-start')->assertFailed();
    $this->artisan('omnichannel:on-order-qty-check')
        ->expectsOutputToContain('tabel belum dipasang')
        ->assertSuccessful();
});

it('opens the history for orders that already hold units, once', function () {
    ['warehouse' => $warehouse, 'item' => $item] = historyStock(10);
    $first = historyReserve($warehouse, $item, 'HIST-OLD-1', 2);
    $second = historyReserve($warehouse, $item, 'HIST-OLD-2', 3);
    historyReserve($warehouse, $item, 'HIST-OLD-SHORT', 9);
    // As on the day of the deploy: the reservations hold units, the history is empty.
    DB::table(MarketplaceOnOrderMoveHistory::TABLE)->delete();
    MarketplaceOnOrderReservation::query()->where('order_ref', 'HIST-OLD-SHORT')->toBase()->update(['qty_moved' => 0]);
    WarehouseItem::query()->where('warehouse_id', $warehouse->id)->where('item_id', $item->id)->toBase()->update(['quantity' => 5]);

    $check = app(OmnichannelOnOrderQtyConversionService::class)->check();
    expect(collect($check['problems'])->where('type', 'history_no_line')->pluck('order_ref')->all())
        ->toBe(['HIST-OLD-1', 'HIST-OLD-2']);

    // Dry run: lists, writes nothing.
    $this->artisan('omnichannel:on-order-history-start')
        ->expectsOutputToContain('2 reservasi · 5 unit')
        ->expectsOutputToContain('Belum ada yang ditulis')
        ->assertSuccessful();
    expect(MarketplaceOnOrderMove::count())->toBe(0);

    $this->artisan('omnichannel:on-order-history-start', ['--execute' => true])
        ->expectsOutputToContain('2 baris pembuka ditulis')
        ->assertSuccessful();

    expect(historyLines())->toBe([
        ['units' => 2.0, 'reason' => 'opening', 'quantity' => '5 > 5', 'held' => '0 > 2', 'warehouse_id' => $warehouse->id],
        ['units' => 3.0, 'reason' => 'opening', 'quantity' => '5 > 5', 'held' => '0 > 3', 'warehouse_id' => $warehouse->id],
    ])
        // Nothing but the history was written.
        ->and(historyShelf($warehouse, $item))->toBe(5.0)
        ->and((float) $first->fresh()->qty_moved)->toBe(2.0)
        ->and((float) $second->fresh()->qty_moved)->toBe(3.0);

    $this->artisan('omnichannel:on-order-history-start', ['--execute' => true])
        ->expectsOutputToContain('Tidak ada yang perlu ditulis')
        ->assertSuccessful();
    expect(MarketplaceOnOrderMove::count())->toBe(2)
        ->and(app(MarketplaceOnOrderMoveHistory::class)->check()['problems'])->toBe([]);

    // The history goes on from the opening line.
    app(MarketplaceOnOrderCancelRelease::class)->releaseForOrder(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'HIST-OLD-1');
    expect(historyLines('HIST-OLD-1'))->toBe([
        ['units' => 2.0, 'reason' => 'opening', 'quantity' => '5 > 5', 'held' => '0 > 2', 'warehouse_id' => $warehouse->id],
        ['units' => -2.0, 'reason' => 'cancelled', 'quantity' => '5 > 7', 'held' => '2 > 0', 'warehouse_id' => $warehouse->id],
    ])
        ->and(app(MarketplaceOnOrderMoveHistory::class)->check()['problems'])->toBe([]);
});

it('accepts an order that was released between the deploy and the opening lines', function () {
    ['warehouse' => $warehouse, 'item' => $item] = historyStock(10);
    historyReserve($warehouse, $item, 'HIST-RACE', 2);
    DB::table(MarketplaceOnOrderMoveHistory::TABLE)->delete();

    app(MarketplaceOnOrderCancelRelease::class)->releaseForOrder(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'HIST-RACE');

    expect(historyLines())->toBe([
        ['units' => -2.0, 'reason' => 'cancelled', 'quantity' => '8 > 10', 'held' => '2 > 0', 'warehouse_id' => $warehouse->id],
    ])
        ->and(app(MarketplaceOnOrderMoveHistory::class)->check()['problems'])->toBe([])
        ->and(app(MarketplaceOnOrderMoveHistory::class)->writeOpeningLines(true)['written'])->toBe(0);
});

it('reports a reservation whose units changed without a history line', function () {
    ['warehouse' => $warehouse, 'item' => $item] = historyStock(10);
    $row = historyReserve($warehouse, $item, 'HIST-DRIFT', 2);
    $gone = historyReserve($warehouse, $item, 'HIST-GONE', 1);
    expect(app(MarketplaceOnOrderMoveHistory::class)->check()['problems'])->toBe([]);

    // Something other than the mover changes what the orders hold.
    MarketplaceOnOrderReservation::query()->whereKey($row->id)->toBase()->update(['qty_moved' => 1]);
    MarketplaceOnOrderReservation::query()->whereKey($gone->id)->toBase()->delete();

    $result = app(OmnichannelOnOrderQtyConversionService::class)->check();
    $history = collect($result['problems'])->whereIn('type', ['history_differs_from_reservation', 'history_gap', 'history_line_units', 'history_no_line']);

    expect($result['ok'])->toBeFalse()
        ->and($result['history_ready'])->toBeTrue()
        ->and($result['history_lines_checked'])->toBe(2)
        ->and($history->pluck('type', 'order_ref')->all())->toBe([
            'HIST-DRIFT' => 'history_differs_from_reservation',
            'HIST-GONE' => 'history_differs_from_reservation',
        ])
        ->and($history->firstWhere('order_ref', 'HIST-DRIFT')['sku'])->toBe('HIST-SKU-1')
        ->and($history->firstWhere('order_ref', 'HIST-DRIFT')['detail'])->toContain('berakhir di 2, reservasi sekarang menahan 1')
        ->and($history->firstWhere('order_ref', 'HIST-GONE')['detail'])->toContain('sudah dihapus');

    $this->artisan('omnichannel:on-order-qty-check')
        ->expectsOutputToContain('Riwayat on_order: 2 baris')
        ->assertFailed();
});

it('reports a line that does not start where the line before it ended', function () {
    ['warehouse' => $warehouse, 'item' => $item] = historyStock(10);
    $row = historyReserve($warehouse, $item, 'HIST-GAP', 3);
    MarketplaceOnOrderMove::query()->where('reservation_id', $row->id)->toBase()->update(['held_after' => 2]);
    app(MarketplaceOnOrderCancelRelease::class)->releaseForOrder(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'HIST-GAP');

    $types = array_column(app(MarketplaceOnOrderMoveHistory::class)->check()['problems'], 'type');

    expect($types)->toContain('history_gap')
        ->and($types)->toContain('history_line_units');
});

it('shows on the item page what all orders held in the warehouse, before and after each line', function () {
    ['warehouse' => $warehouse, 'item' => $item] = historyStock(10);
    historyReserve($warehouse, $item, 'HIST-PAGE-A', 2);
    historyReserve($warehouse, $item, 'HIST-PAGE-B', 3);
    app(MarketplaceOnOrderCancelRelease::class)->releaseForOrder(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'HIST-PAGE-A');

    $history = app(MarketplaceOnOrderMoveHistory::class);
    $summary = fn ($lines): array => $lines->getCollection()->map(fn (MarketplaceOnOrderMove $line): string => sprintf(
        '%s %s: all orders %s > %s, this order %s > %s',
        $line->order_ref,
        $line->reason,
        (float) $line->stock_held_before,
        (float) $line->stock_held_after,
        (float) $line->held_before,
        (float) $line->held_after,
    ))->all();

    $all = $history->pageForItem($item->id, false);
    expect($summary($all))->toBe([
        'HIST-PAGE-A cancelled: all orders 5 > 3, this order 2 > 0',
        'HIST-PAGE-B reserved: all orders 2 > 5, this order 0 > 3',
        'HIST-PAGE-A reserved: all orders 0 > 2, this order 0 > 2',
    ])
        ->and($all->first()->warehouse_name)->toBe('Gudang Riwayat')
        ->and($all->first()->channel_label)->toBe('TikTok')
        ->and($all->first()->order_url)->toBeNull();

    // An older page is walked back from the same point.
    request()->merge(['history_page' => 2]);
    $second = $history->pageForItem($item->id, false, 2);
    expect($summary($second))->toBe([
        'HIST-PAGE-A reserved: all orders 0 > 2, this order 0 > 2',
    ]);
});

it('keeps the held numbers in step when purchases, moves and other sales change the warehouse qty between two lines', function () {
    ['warehouse' => $warehouse, 'item' => $item] = historyStock(10);
    $other = Addrbook::factory()->warehouse()->create(['name' => 'Gudang Lain']);
    $shelf = fn (Addrbook $wh) => WarehouseItem::query()->where('warehouse_id', $wh->id)->where('item_id', $item->id);

    historyReserve($warehouse, $item, 'HIST-MIX-A', 1);

    // Not marketplace orders, so no history line: a purchase of 16, a sale of 3 to a walk-in customer and a
    // move of 4 to another warehouse. Transaction posting changes qty only (the rows are changed directly here).
    $shelf($warehouse)->increment('quantity', 16);
    $shelf($warehouse)->decrement('quantity', 3);
    $shelf($warehouse)->decrement('quantity', 4);
    WarehouseItem::create(['warehouse_id' => $other->id, 'item_id' => $item->id, 'quantity' => 4, 'on_order' => 0]);

    historyReserve($warehouse, $item, 'HIST-MIX-B', 2);
    app(MarketplaceOnOrderCancelRelease::class)->releaseForOrder(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'HIST-MIX-A');

    // Each line is true for its own moment, but the qty of one line does not follow on from the line before.
    expect(array_column(historyLines(), 'quantity'))->toBe(['10 > 9', '18 > 16', '16 > 17']);

    // What the page reads in, units held by orders, follows on line by line whatever else moved.
    $page = app(MarketplaceOnOrderMoveHistory::class)->pageForItem($item->id, false);
    expect($page->getCollection()->map(fn (MarketplaceOnOrderMove $line): string => sprintf(
        '%s %s: %s > %s',
        $line->order_ref,
        $line->reason,
        (float) $line->stock_held_before,
        (float) $line->stock_held_after,
    ))->all())->toBe([
        'HIST-MIX-A cancelled: 3 > 2',
        'HIST-MIX-B reserved: 1 > 3',
        'HIST-MIX-A reserved: 0 > 1',
    ]);

    // And the check has nothing to say about it.
    app(MarketplaceOnOrderLedgerSync::class)->syncPair((int) $warehouse->id, (int) $item->id);
    expect(app(MarketplaceOnOrderMoveHistory::class)->check()['problems'])->toBe([]);
    $this->artisan('omnichannel:on-order-qty-check')->assertSuccessful();
});

it('renders the history card on the item detail page with links to the order and the sale', function () {
    $user = User::factory()->create();
    expect($user->is_superadmin)->toBeTrue();

    ['warehouse' => $warehouse, 'customer' => $customer, 'item' => $item] = historyStock(10);
    $order = historySellableOrder($warehouse, $customer, 'HISTPAGESELL');
    historyReserve($warehouse, $item, 'HISTPAGESELL', 2);
    expect(app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false)['posted'])->toBeTrue();
    $sell = Transaction::query()->where('type', Transaction::TYPE_SELL)->firstOrFail();

    $this->actingAs($user)
        ->get(route('items.show', $item))
        ->assertOk()
        ->assertSee('On-order history')
        ->assertSee('Order arrived')
        ->assertSee('Sale posted')
        ->assertSee('sale #'.$sell->id)
        ->assertSee(route('transactions.show', $sell->id))
        ->assertSee(route('omnichannel.tiktok.show', ['orderRef' => 'HISTPAGESELL']))
        ->assertSee('Gudang Riwayat')
        ->assertSee('Automatic')
        // The card reads in units held by orders. Warehouse qty is there, but hidden until asked for.
        ->assertSee('Only marketplace orders are listed.')
        ->assertSee('/items/'.$item->id.'/transactions', false)
        ->assertSee('data-testid="item-on-order-history-qty-toggle"', false)
        ->assertSee('x-show="showQty" x-cloak data-testid="item-on-order-history-qty"', false)
        ->assertSeeInOrder(['−2', 'sold', '2 → 0', '+2', 'taken', '0 → 2'], false);
});

it('leaves the history card out for an item that is not sold on a marketplace', function () {
    $user = User::factory()->create();
    $item = Item::factory()->create(['code' => 'HIST-PLAIN']);

    $this->actingAs($user)
        ->get(route('items.show', $item))
        ->assertOk()
        ->assertDontSee('On-order history');

    ItemMarketplaceLink::query()->create([
        'item_id' => $item->id,
        'channel' => 'shopee',
        'shopee_item_id' => 111,
        'shopee_model_id' => 222,
    ]);

    $this->actingAs($user)
        ->get(route('items.show', $item))
        ->assertOk()
        ->assertSee('On-order history')
        ->assertSee('No marketplace order has reserved this item since the history started.');
});
