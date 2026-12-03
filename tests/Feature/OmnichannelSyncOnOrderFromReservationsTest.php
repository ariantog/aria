<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\WarehouseItem;
use Illuminate\Support\Facades\Artisan;

function seedOnOrderRepairSync(Addrbook $warehouse): Jubeliosync
{
    return Jubeliosync::create([
        'jubelio_store_id' => 7,
        'jubelio_store_name' => 'Store',
        'jubelio_location_id' => 42,
        'jubelio_location_name' => 'Pusat',
        'warehouse_id' => $warehouse->id,
        'customer_id' => 0,
        'bin_id' => 0,
    ]);
}

it('dry-run reports on_order orphan without reservations', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    seedOnOrderRepairSync($warehouse);

    $item = Item::factory()->create([
        'jubelio_item_id' => 9001,
        'code' => 'ORPHAN-OO-1',
    ]);

    WarehouseItem::create([
        'item_id' => $item->id,
        'warehouse_id' => $warehouse->id,
        'warehouse_type' => Addrbook::class,
        'quantity' => 5,
        'on_order' => 2,
    ]);

    $exit = Artisan::call('omnichannel:sync-on-order-from-reservations');
    $output = Artisan::output();

    expect($exit)->toBe(0)
        ->and($output)->toContain('MODE: dry-run')
        ->and($output)->toContain('ORPHAN-OO-1')
        ->and($output)->toContain('on_order 2.0000');

    $wi = WarehouseItem::query()->where('warehouse_id', $warehouse->id)->where('item_id', $item->id)->first();
    expect((float) $wi->on_order)->toBe(2.0);
});

it('fix aligns on_order down to reservation sum zero', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    seedOnOrderRepairSync($warehouse);

    $item = Item::factory()->create([
        'jubelio_item_id' => 9002,
        'code' => 'ORPHAN-OO-2',
    ]);

    WarehouseItem::create([
        'item_id' => $item->id,
        'warehouse_id' => $warehouse->id,
        'warehouse_type' => Addrbook::class,
        'quantity' => 5,
        'on_order' => 2,
    ]);

    Artisan::call('omnichannel:sync-on-order-from-reservations', ['--fix' => true]);

    $wi = WarehouseItem::query()->where('warehouse_id', $warehouse->id)->where('item_id', $item->id)->first();
    expect((float) $wi->on_order)->toBe(0.0);
});