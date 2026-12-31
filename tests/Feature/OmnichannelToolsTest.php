<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\PermissionGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    Permission::firstOrCreate(['name' => 'omnichannel-tools', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'omnichannel-view', 'guard_name' => 'web']);

    if (! Schema::hasTable('marketplace_on_order_reservations')) {
        $this->markTestSkipped('marketplace_on_order_reservations missing');
    }

    config(['marketplace.on_order.enabled' => true]);
});

it('forbids omnichannel tools without permission', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-view');

    actingAs($user)
        ->get(route('omnichannel.tools.index'))
        ->assertForbidden();

    actingAs($user)
        ->post(route('omnichannel.tools.apply-reconcile'))
        ->assertForbidden();

    actingAs($user)
        ->post(route('omnichannel.tools.sync-on-order-from-ledger'))
        ->assertForbidden();

    actingAs($user)
        ->post(route('omnichannel.tools.fix-on-order-drift'))
        ->assertForbidden();
});

it('loads tools page with permission', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-tools');

    actingAs($user)
        ->get(route('omnichannel.tools.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-tools-page"', false)
        ->assertSee('Selisih on order')
        ->assertDontSee('data-testid="omnichannel-tools-advanced-options"', false)
        ->assertDontSee('data-testid="omnichannel-tools-backfill-form"', false)
        ->assertSee('data-testid="omnichannel-tools-drift-deferred"', false)
        ->assertDontSee('data-testid="omnichannel-tools-drift-table-wrap"', false)
        ->assertDontSee('data-testid="omnichannel-tools-diagnostics"', false);
});

it('shows advanced maintainer block only for superadmin', function () {
    User::factory()->create();
    $superadmin = User::query()->find(1);
    expect($superadmin)->not->toBeNull()
        ->and($superadmin->is_superadmin)->toBeTrue();

    $ops = User::factory()->create();
    $ops->givePermissionTo('omnichannel-tools');

    actingAs($ops)
        ->get(route('omnichannel.tools.index'))
        ->assertOk()
        ->assertDontSee('Opsi lanjutan (maintainer)', false)
        ->assertDontSee('data-testid="omnichannel-tools-apply-form"', false);

    actingAs($superadmin)
        ->get(route('omnichannel.tools.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-tools-advanced-options"', false)
        ->assertSee('data-testid="omnichannel-tools-backfill-form"', false)
        ->assertSee('data-testid="omnichannel-tools-diagnostics"', false);
});

it('bare tools index skips full drift scan and still shows ledger diagnostics', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-tools');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'TOOLS-BARE-IDX']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'TOOLS-BARE-ORD',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 2,
    ]);

    actingAs($user)
        ->get(route('omnichannel.tools.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-tools-drift-deferred"', false)
        ->assertDontSee('data-testid="omnichannel-tools-drift-item-'.$item->id.'"', false)
        ->assertDontSee('Baris ledger reservasi:', false);
});

it('shows clickable item and warehouse links in drift preview table', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-tools');

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Tools Gudang Online']);
    $item = Item::factory()->create(['code' => 'TOOLS-LINK-SKU']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'TOOLS-LINK-ORD',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 2,
    ]);

    actingAs($user)
        ->get(route('omnichannel.tools.index', ['drift' => '1', 'warehouse_id' => $warehouse->id]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-tools-drift-item-'.$item->id.'"', false)
        ->assertSee('data-testid="omnichannel-tools-drift-warehouse-'.$warehouse->id.'"', false)
        ->assertSee($item->showUrl(), false)
        ->assertSee($warehouse->transactionsUrl(), false)
        ->assertSee('Tools Gudang Online', false)
        ->assertSee('TOOLS-LINK-SKU', false);
});

it('apply reconcile dry-run via web does not mutate warehouse_item', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-tools');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'TOOLS-WEB-DRY']);

    $row = WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 20,
        'on_order' => 1,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'TOOLS-WEB-ORD-1',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 4,
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();

    actingAs($user)
        ->post(route('omnichannel.tools.apply-reconcile'), [
            'warehouse_id' => $warehouse->id,
        ])
        ->assertRedirect(route('omnichannel.tools.index', ['drift' => '1', 'warehouse_id' => $warehouse->id]));

    $mutating = collect(DB::getQueryLog())->filter(function (array $q) {
        $sql = strtoupper($q['query']);

        return str_contains($sql, 'UPDATE ')
            || str_contains($sql, 'INSERT INTO ')
            || str_contains($sql, 'DELETE FROM ');
    });

    expect($mutating)->toBeEmpty();

    $row->refresh();
    expect((float) $row->on_order)->toBe(1.0);
});

it('apply reconcile execute via web increases on_order', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-tools');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'TOOLS-WEB-EXEC']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 30,
        'on_order' => 0,
    ]);

    MarketplaceOnOrderReservation::withoutEvents(fn () => MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'TOOLS-WEB-TT-1',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 3,
    ]));

    actingAs($user)
        ->post(route('omnichannel.tools.apply-reconcile'), [
            'warehouse_id' => $warehouse->id,
            'execute' => '1',
            'execute_confirm' => 'APPLY',
        ])
        ->assertRedirect();

    $row = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->first();

    expect((float) $row->on_order)->toBe(3.0)
        ->and((float) $row->quantity)->toBe(30.0);
});

it('ledger sync dry-run via web does not mutate warehouse_item', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-tools');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'TOOLS-LEDGER-DRY']);

    $row = WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 40,
        'on_order' => 144,
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();

    actingAs($user)
        ->post(route('omnichannel.tools.sync-on-order-from-ledger'), [
            'warehouse_id' => $warehouse->id,
        ])
        ->assertRedirect(route('omnichannel.tools.index', [
            'drift' => '1',
            'warehouse_id' => $warehouse->id,
            'limit' => 100,
        ]));

    $mutating = collect(DB::getQueryLog())->filter(function (array $q) {
        $sql = strtoupper($q['query']);

        return str_contains($sql, 'UPDATE ')
            || str_contains($sql, 'INSERT INTO ')
            || str_contains($sql, 'DELETE FROM ');
    });

    expect($mutating)->toBeEmpty();
    $row->refresh();
    expect((float) $row->on_order)->toBe(144.0)
        ->and((float) $row->quantity)->toBe(40.0);
});

it('ledger sync execute clears orphan on_order without touching quantity', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-tools');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $otherWarehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'TOOLS-LEDGER-EXEC']);
    $otherItem = Item::factory()->create(['code' => 'TOOLS-LEDGER-OTHER']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 22,
        'on_order' => 99,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $otherWarehouse->id,
        'item_id' => $otherItem->id,
        'quantity' => 11,
        'on_order' => 50,
    ]);

    actingAs($user)
        ->post(route('omnichannel.tools.sync-on-order-from-ledger'), [
            'warehouse_id' => $warehouse->id,
            'execute' => '1',
            'execute_confirm' => 'SYNC',
        ])
        ->assertRedirect(route('omnichannel.tools.index', [
            'drift' => '1',
            'warehouse_id' => $warehouse->id,
            'limit' => 100,
        ]))
        ->assertSessionHas('success');

    $row = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->first();

    $otherRow = WarehouseItem::query()
        ->where('warehouse_id', $otherWarehouse->id)
        ->where('item_id', $otherItem->id)
        ->first();

    expect((float) $row->on_order)->toBe(0.0)
        ->and((float) $row->quantity)->toBe(22.0)
        ->and((float) $otherRow->on_order)->toBe(50.0);
});

it('ledger sync execute without warehouse_id syncs drift across physical warehouses', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-tools');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create();

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 8,
        'on_order' => 7,
    ]);

    actingAs($user)
        ->post(route('omnichannel.tools.sync-on-order-from-ledger'), [
            'execute' => '1',
            'execute_confirm' => 'SYNC',
        ])
        ->assertRedirect();

    $row = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->first();

    expect((float) $row->on_order)->toBe(0.0)
        ->and((float) $row->quantity)->toBe(8.0);
});

it('fix on order drift bulk fixes two drift rows via web', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-tools');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $itemA = Item::factory()->create(['code' => 'TOOLS-FIX-A']);
    $itemB = Item::factory()->create(['code' => 'TOOLS-FIX-B']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $itemA->id,
        'quantity' => 50,
        'on_order' => 0,
    ]);
    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $itemB->id,
        'quantity' => 40,
        'on_order' => 10,
    ]);

    MarketplaceOnOrderReservation::withoutEvents(fn () => MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'TOOLS-FIX-ORD-A',
        'warehouse_id' => $warehouse->id,
        'item_id' => $itemA->id,
        'qty' => 2,
    ]));
    MarketplaceOnOrderReservation::withoutEvents(fn () => MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'TOOLS-FIX-ORD-B',
        'warehouse_id' => $warehouse->id,
        'item_id' => $itemB->id,
        'qty' => 1,
    ]));

    actingAs($user)
        ->post(route('omnichannel.tools.fix-on-order-drift'), [
            'warehouse_id' => $warehouse->id,
            'limit' => 100,
            'pairs' => [
                ['pick' => '1', 'warehouse_id' => $warehouse->id, 'item_id' => $itemA->id],
                ['pick' => '1', 'warehouse_id' => $warehouse->id, 'item_id' => $itemB->id],
            ],
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    $rowA = WarehouseItem::query()->where('warehouse_id', $warehouse->id)->where('item_id', $itemA->id)->first();
    $rowB = WarehouseItem::query()->where('warehouse_id', $warehouse->id)->where('item_id', $itemB->id)->first();

    expect((float) $rowA->on_order)->toBe(2.0)
        ->and((float) $rowB->on_order)->toBe(1.0)
        ->and((float) $rowA->quantity)->toBe(50.0)
        ->and((float) $rowB->quantity)->toBe(40.0);
});

it('filters drift preview by sku code prefix', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-tools');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $itemMatch = Item::factory()->create(['code' => 'TOOLS-SKU-PREFIX-1']);
    $itemOther = Item::factory()->create(['code' => 'TOOLS-SKU-OTHER-9']);

    foreach ([$itemMatch, $itemOther] as $item) {
        WarehouseItem::create([
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
            'quantity' => 5,
            'on_order' => 0,
        ]);
        MarketplaceOnOrderReservation::query()->create([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'order_ref' => 'TOOLS-SKU-'.$item->id,
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
            'qty' => 1,
        ]);
    }

    actingAs($user)
        ->get(route('omnichannel.tools.index', [
            'drift' => '1',
            'warehouse_id' => $warehouse->id,
            'sku' => 'TOOLS-SKU-PREFIX',
            'limit' => 100,
        ]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-tools-drift-item-'.$itemMatch->id.'"', false)
        ->assertDontSee('data-testid="omnichannel-tools-drift-item-'.$itemOther->id.'"', false);
});
