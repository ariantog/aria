<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceOnOrderQtyMover;
use App\Services\Marketplace\MarketplaceWebhookRecorder;

/*
 * Two processes can release the same reservation at the same moment: two pushes for one cancel
 * (TikTok sends the status change and the cancellation change together), or a push and the cron.
 * The second one loaded the row before the first one finished, so what it holds in memory is stale.
 * On MariaDB this gave the units back twice (quantity 8 -> 12 for an order of 2, reproduced with two
 * real processes). These tests play the second process with a stale model instance.
 */

/**
 * @return array{warehouse: Addrbook, item: Item}
 */
function concurrentReleaseStock(float $quantity = 10): array
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create([
        'code' => 'RACE-SKU-'.uniqid(),
        'qty' => $quantity,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => $quantity,
        'on_order' => 0,
    ]);

    return compact('warehouse', 'item');
}

function concurrentReleaseReserve(Addrbook $warehouse, Item $item, string $orderRef, float $qty): MarketplaceOnOrderReservation
{
    return MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => $qty,
    ]);
}

function concurrentReleaseShelf(Addrbook $warehouse, Item $item): float
{
    return (float) WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->value('quantity');
}

it('gives nothing back for a reservation that another process already released', function () {
    ['warehouse' => $warehouse, 'item' => $item] = concurrentReleaseStock(10);
    $reservation = concurrentReleaseReserve($warehouse, $item, 'RACE-CANCEL-1', 2);

    expect(concurrentReleaseShelf($warehouse, $item))->toBe(8.0);

    // The second process loaded the row while it still held 2 units.
    $staleCopy = MarketplaceOnOrderReservation::query()->findOrFail($reservation->id);
    expect((float) $staleCopy->qty_moved)->toBe(2.0);

    // The first process finishes its cancel: the units are back.
    $reservation->delete();
    expect(concurrentReleaseShelf($warehouse, $item))->toBe(10.0);

    // The second process now gets the stock lock and must not return the same units again.
    $given = app(MarketplaceOnOrderQtyMover::class)->giveBack($staleCopy, 2.0);

    expect($given)->toBe(0.0)
        ->and(concurrentReleaseShelf($warehouse, $item))->toBe(10.0)
        ->and((float) $item->fresh()->qty)->toBe(10.0);
});

it('deleting a stale copy of an already released reservation leaves the stock alone', function () {
    ['warehouse' => $warehouse, 'item' => $item] = concurrentReleaseStock(10);
    $reservation = concurrentReleaseReserve($warehouse, $item, 'RACE-CANCEL-2', 3);
    $staleCopy = MarketplaceOnOrderReservation::query()->findOrFail($reservation->id);

    $reservation->delete();
    $staleCopy->delete();

    expect(concurrentReleaseShelf($warehouse, $item))->toBe(10.0)
        ->and((float) $item->fresh()->qty)->toBe(10.0)
        ->and(MarketplaceOnOrderReservation::query()->where('order_ref', 'RACE-CANCEL-2')->count())->toBe(0);
});

it('returns a partial cancel only once when two processes lower the same reservation', function () {
    ['warehouse' => $warehouse, 'item' => $item] = concurrentReleaseStock(10);
    $reservation = concurrentReleaseReserve($warehouse, $item, 'RACE-PARTIAL-1', 3);

    expect(concurrentReleaseShelf($warehouse, $item))->toBe(7.0);

    // Both processes read "3 reserved, 3 moved" and both want to give 2 back.
    $staleCopy = MarketplaceOnOrderReservation::query()->findOrFail($reservation->id);

    // First process: bought 3, the item list now says 1.
    $reservation->qty = 1;
    $reservation->save();
    expect(concurrentReleaseShelf($warehouse, $item))->toBe(9.0);

    // Second process asks for the same 2 units.
    $given = app(MarketplaceOnOrderQtyMover::class)->giveBack($staleCopy, 2.0, keepReserved: true);

    $stored = MarketplaceOnOrderReservation::query()->findOrFail($reservation->id);

    expect($given)->toBe(0.0)
        ->and(concurrentReleaseShelf($warehouse, $item))->toBe(9.0)
        ->and((float) $stored->qty)->toBe(1.0)
        ->and((float) $stored->qty_moved)->toBe(1.0);
});

it('still gives every unit back when a reservation is deleted once', function () {
    ['warehouse' => $warehouse, 'item' => $item] = concurrentReleaseStock(10);
    $reservation = concurrentReleaseReserve($warehouse, $item, 'RACE-NORMAL-1', 4);

    expect(concurrentReleaseShelf($warehouse, $item))->toBe(6.0);

    $reservation->delete();

    expect(concurrentReleaseShelf($warehouse, $item))->toBe(10.0)
        ->and((float) $item->fresh()->qty)->toBe(10.0);
});
