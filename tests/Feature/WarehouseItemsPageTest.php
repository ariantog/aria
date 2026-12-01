<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\JubelioService;
use App\Services\PermissionGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;
use PhpOffice\PhpSpreadsheet\IOFactory;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Addrbook');
});

function seedWarehouseJubelioSync(Addrbook $warehouse, int $locationId = 10, string $locationName = 'Gudang Pusat'): Jubeliosync
{
    return Jubeliosync::create([
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Store 1',
        'jubelio_location_id' => $locationId,
        'jubelio_location_name' => $locationName,
        'warehouse_id' => $warehouse->id,
        'customer_id' => 0,
        'bin_id' => 0,
    ]);
}

it('shows item name in the name column instead of catalog description', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('addrbook-warehouse-items');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $group = \App\Models\ItemGroup::factory()->create([
        'name' => 'RUNNING SHIRT',
        'description' => 'MIKRO MOTIF CAMO HIJAU',
        'description2' => 'ONLINE LISTING TITLE',
    ]);
    $item = Item::factory()->create([
        'group_id' => $group->id,
        'name' => 'RUNNING SHIRT - GREEN - M',
        'code' => 'WH-NAME-COL-M',
        'description' => '',
        'description2' => '',
    ]);

    seedParentCatalogFromGroup($group, $item);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 3,
    ]);

    $html = $this->actingAs($user)
        ->get(route('addrbook.type.items', ['warehouse', $warehouse->id]))
        ->assertOk()
        ->getContent();

    $nameColPos = strpos($html, 'data-copy-col="name"');
    $codePos = strpos($html, 'WH-NAME-COL-M');

    expect($nameColPos)->not->toBeFalse()
        ->and($codePos)->not->toBeFalse();

    $nameCell = substr($html, $nameColPos, $codePos - $nameColPos);

    expect($nameCell)
        ->toContain('RUNNING SHIRT - GREEN - M')
        ->not->toContain('MIKRO MOTIF CAMO HIJAU');

    expect($html)->toContain('MIKRO MOTIF CAMO HIJAU');
});

it('requires warehouse-items permission for the stock list page', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('addrbook-warehouse-list');

    $warehouse = Addrbook::factory()->warehouse()->create();

    $this->actingAs($user)
        ->get(route('addrbook.type.items', ['warehouse', $warehouse->id]))
        ->assertForbidden();
});

it('links warehouse items to item or asset lancar show pages', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('addrbook-warehouse-items');

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Gudang A']);

    $regularItem = Item::factory()->create(['name' => 'Regular SKU', 'code' => 'REG-001', 'price' => 214500]);
    $assetItem = Item::factory()->create([
        'type' => \App\Enums\ItemType::ASSET_LANCAR,
        'name' => 'Asset SKU',
        'code' => 'AST-001',
    ]);

    foreach ([$regularItem, $assetItem] as $item) {
        WarehouseItem::create([
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
            'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
            'quantity' => 5,
        ]);
    }

    $response = $this->actingAs($user)
        ->get(route('addrbook.type.items', ['type' => 'warehouse', 'addrbook' => $warehouse->id]));

    $response->assertOk()
        ->assertSee('>'.$regularItem->id.'</a>', false)
        ->assertDontSee('#'.$regularItem->id.'</a>', false)
        ->assertSee(route('items.show', $regularItem), false)
        ->assertSee(route('items.edit', $regularItem), false)
        ->assertSee(route('assetlancar.show', $assetItem), false)
        ->assertSee(route('assetlancar.edit', $assetItem), false)
        ->assertSee('REG-001', false)
        ->assertSee('AST-001', false)
        ->assertSee('Export Excel', false)
        ->assertSee('data-testid="copy-warehouse-items-table"', false)
        ->assertSee('data-copy-col="code"', false)
        ->assertSee('data-copy-value="214500"', false)
        ->assertSee('copyRowsTable()', false);
});

it('filters warehouse stock by group product title', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('addrbook-warehouse-items');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $group = \App\Models\ItemGroup::factory()->create(['name' => 'ENERGY']);
    $match = Item::factory()->create([
        'group_id' => $group->id,
        'name' => 'hj00022',
        'code' => 'WH-ENERGY-HJ-M',
    ]);
    $other = Item::factory()->create(['name' => 'other-item', 'code' => 'WH-OTHER-M']);

    foreach ([$match, $other] as $item) {
        WarehouseItem::create([
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
            'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
            'quantity' => 5,
        ]);
    }

    $this->actingAs($user)
        ->get(route('addrbook.type.items', ['warehouse', $warehouse->id, 'name' => 'energy']))
        ->assertOk()
        ->assertSee('WH-ENERGY-HJ-M', false)
        ->assertDontSee('WH-OTHER-M', false);
});

it('filters warehouse stock by shopee item id and hides zero qty by default', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('addrbook-warehouse-items');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $match = Item::factory()->create([
        'code' => 'WH-SHOPEE-FILTER-M',
        'shopee_item_id' => 424242,
        'shopee_model_id' => 0,
    ]);
    $otherLink = Item::factory()->create([
        'code' => 'WH-SHOPEE-OTHER-M',
        'shopee_item_id' => 999999,
    ]);
    $zeroStock = Item::factory()->create([
        'code' => 'WH-SHOPEE-ZERO-M',
        'shopee_item_id' => 424242,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $match->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 2,
    ]);
    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $otherLink->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 5,
    ]);
    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $zeroStock->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 0,
    ]);

    $this->actingAs($user)
        ->get(route('addrbook.type.items', ['warehouse', $warehouse->id, 'shopee_item_id' => 424242]))
        ->assertOk()
        ->assertSee('data-testid="items-filter-shopee-item-id"', false)
        ->assertSee('WH-SHOPEE-FILTER-M', false)
        ->assertDontSee('WH-SHOPEE-OTHER-M', false)
        ->assertDontSee('WH-SHOPEE-ZERO-M', false);

    $this->actingAs($user)
        ->get(route('addrbook.type.items', [
            'warehouse',
            $warehouse->id,
            'shopee_item_id' => 424242,
            'show0' => 'show',
        ]))
        ->assertOk()
        ->assertSee('WH-SHOPEE-FILTER-M', false)
        ->assertSee('WH-SHOPEE-ZERO-M', false)
        ->assertDontSee('WH-SHOPEE-OTHER-M', false);
});

it('shows shared item list filters on warehouse stock page', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('addrbook-warehouse-items');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $match = Item::factory()->create(['code' => 'WH-90151-M', 'legacy_code' => null]);
    $other = Item::factory()->create(['code' => 'WH-OTHER-M', 'legacy_code' => null]);

    foreach ([$match, $other] as $item) {
        WarehouseItem::create([
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
            'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
            'quantity' => 5,
        ]);
    }

    $this->actingAs($user)
        ->get(route('addrbook.type.items', ['warehouse', $warehouse->id, 'code' => '90151']))
        ->assertOk()
        ->assertSee('data-testid="warehouse-items-filters-toggle"', false)
        ->assertSee('WH-90151-M', false)
        ->assertDontSee('WH-OTHER-M', false);
});

it('hides stock below one unless show empty is checked', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('addrbook-warehouse-items');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $visible = Item::factory()->create(['code' => 'STOCK-VISIBLE']);
    $hidden = Item::factory()->create(['code' => 'STOCK-HIDDEN']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $visible->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 1,
    ]);
    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $hidden->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 0.5,
    ]);

    $this->actingAs($user)
        ->get(route('addrbook.type.items', ['warehouse', $warehouse->id]))
        ->assertOk()
        ->assertSee('STOCK-VISIBLE', false)
        ->assertDontSee('STOCK-HIDDEN', false);
});

it('exports warehouse stock to excel', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('addrbook-warehouse-items');

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Export WH']);
    $item = Item::factory()->create(['code' => 'EXPORT-SKU']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 4,
        'on_order' => 7,
    ]);

    $response = $this->actingAs($user)->get(route('addrbook.type.items.export', [
        'warehouse',
        $warehouse->id,
    ]));

    $response->assertOk();
    expect($response->headers->get('content-type'))
        ->toContain('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

    if (Schema::hasColumn('warehouse_item', 'on_order')) {
        $tmp = tempnam(sys_get_temp_dir(), 'wh-export-');
        file_put_contents($tmp, $response->streamedContent());
        $sheet = IOFactory::load($tmp)->getActiveSheet();
        unlink($tmp);

        expect($sheet->getCell('G1')->getValue())->toBe('Aria On order')
            ->and((float) $sheet->getCell('G2')->getValue())->toBe(7.0);
    }
});

it('exposes warehouse items for virtual warehouses', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('addrbook-v-warehouse-items');

    $vWarehouse = Addrbook::factory()->create([
        'type' => Addrbook::TYPE_V_WAREHOUSE,
        'name' => 'Virtual WH',
    ]);

    $this->actingAs($user)
        ->get(route('addrbook.type.items', ['vwarehouse', $vWarehouse->id]))
        ->assertOk()
        ->assertSee('Warehouse Stock', false);
});

it('shows jubelio on-hand stock for synced warehouses', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('addrbook-warehouse-items');

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Jub WH']);
    seedWarehouseJubelioSync($warehouse);

    $linkedItem = Item::factory()->create([
        'code' => 'JUB-LINKED',
        'jubelio_item_id' => 123,
    ]);
    $unlinkedItem = Item::factory()->create([
        'code' => 'JUB-UNLINKED',
        'jubelio_item_id' => null,
    ]);

    foreach ([$linkedItem, $unlinkedItem] as $item) {
        WarehouseItem::create([
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
            'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
            'quantity' => 50,
        ]);
    }

    $jubelioResponse = [
        'data' => [[
            'item_id' => 123,
            'location_stocks' => [[
                'location_id' => 10,
                'on_hand' => 40,
                'on_order' => 5,
                'reserved' => 2,
                'available' => 38,
            ]],
        ]],
    ];

    $this->mock(JubelioService::class, function (MockInterface $mock) use ($jubelioResponse) {
        $mock->shouldReceive('fetchItemsAllStocks')
            ->once()
            ->with([123])
            ->andReturn($jubelioResponse);
    });

    $response = $this->actingAs($user)
        ->get(route('addrbook.type.items', ['warehouse', $warehouse->id]));

    $response->assertOk()
        ->assertSee('On hand', false)
        ->assertSee('Jubelio on order', false)
        ->assertSee('Avail', false)
        ->assertSee('Gudang Pusat', false)
        ->assertSee('data-testid="warehouse-items-marketplace-loading"', false)
        ->assertSee('animate-spin', false)
        ->assertSee('loadMarketplaceStock', false)
        ->assertSee('data-testid="warehouse-items-column-toggles"', false)
        ->assertSee('data-testid="warehouse-items-highlight-mismatch"', false)
        ->assertSee('x-model="highlightMismatch"', false)
        ->assertSee('x-model="showName"', false)
        ->assertSee('x-model="showImage"', false)
        ->assertSee('x-model="showDescription"', false)
        ->assertSee('aria-warehouse-items-columns-', false)
        ->assertDontSee('Show Image', false)
        ->assertSee('data-testid="warehouse-items-scroll-top"', false)
        ->assertSee('Not linked', false)
        ->assertSee('item(s) on this page are not linked to Jubelio', false);

    $this->actingAs($user)
        ->postJson(route('addrbook.type.items.marketplace-stock', ['warehouse', $warehouse->id]), [
            'item_ids' => [$linkedItem->id, $unlinkedItem->id],
        ])
        ->assertOk()
        ->assertJsonPath('jubelio.stocks.'.$linkedItem->id.'.on_hand', 40)
        ->assertJsonPath('jubelio.stocks.'.$linkedItem->id.'.available', 38)
        ->assertJsonPath('jubelio.stocks.'.$linkedItem->id.'.reserved', 2)
        ->assertJsonPath('jubelio.stocks.'.$linkedItem->id.'.mismatch', true)
        ->assertJsonPath('jubelio.unlinked_count', 1);
});

it('does not call jubelio api during warehouse items page render', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('addrbook-warehouse-items');

    $warehouse = Addrbook::factory()->warehouse()->create();
    seedWarehouseJubelioSync($warehouse);

    $item = Item::factory()->create(['jubelio_item_id' => 123]);
    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 1,
    ]);

    $this->mock(JubelioService::class, function (MockInterface $mock) {
        $mock->shouldNotReceive('fetchItemsAllStocks');
    });

    $this->actingAs($user)
        ->get(route('addrbook.type.items', ['warehouse', $warehouse->id]))
        ->assertOk();
});

it('shows jubelio stock when mapped location id is -1 pusat', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('addrbook-warehouse-items');

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Gudang Online Pusat']);
    seedWarehouseJubelioSync($warehouse, -1, 'Pusat');

    $linkedItem = Item::factory()->create([
        'code' => 'JUB-PUSAT',
        'jubelio_item_id' => 456,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $linkedItem->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 12,
    ]);

    $this->mock(JubelioService::class, function (MockInterface $mock) {
        $mock->shouldReceive('fetchItemsAllStocks')
            ->once()
            ->with([456])
            ->andReturn([
                'data' => [[
                    'item_id' => 456,
                    'location_stocks' => [[
                        'location_id' => -1,
                        'on_hand' => 9,
                        'on_order' => 0,
                        'reserved' => 1,
                        'available' => 8,
                    ]],
                ]],
            ]);
    });

    $this->actingAs($user)
        ->get(route('addrbook.type.items', ['warehouse', $warehouse->id]))
        ->assertOk()
        ->assertSee('Pusat', false);

    $this->actingAs($user)
        ->postJson(route('addrbook.type.items.marketplace-stock', ['warehouse', $warehouse->id]), [
            'item_ids' => [$linkedItem->id],
        ])
        ->assertOk()
        ->assertJsonPath('jubelio.stocks.'.$linkedItem->id.'.on_hand', 9)
        ->assertJsonPath('jubelio.stocks.'.$linkedItem->id.'.available', 8);
});

it('does not show jubelio column when warehouse is not mapped', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('addrbook-warehouse-items');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'NO-JUB-SYNC', 'jubelio_item_id' => 999]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 3,
    ]);

    $this->mock(JubelioService::class, function (MockInterface $mock) {
        $mock->shouldNotReceive('fetchItemsAllStocks');
    });

    $this->actingAs($user)
        ->get(route('addrbook.type.items', ['warehouse', $warehouse->id]))
        ->assertOk()
        ->assertDontSee('Not linked', false)
        ->assertDontSee('Jubelio location:', false);
});

it('sorts warehouse stock by code ascending by default', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('addrbook-warehouse-items');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $zebra = Item::factory()->create(['code' => 'WH-ZEBRA-M']);
    $alpha = Item::factory()->create(['code' => 'WH-ALPHA-M']);

    foreach ([$zebra, $alpha] as $item) {
        WarehouseItem::create([
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
            'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
            'quantity' => 5,
        ]);
    }

    $html = $this->actingAs($user)
        ->get(route('addrbook.type.items', ['warehouse', $warehouse->id]))
        ->assertOk()
        ->getContent();

    expect(strpos($html, 'WH-ALPHA-M'))->toBeLessThan(strpos($html, 'WH-ZEBRA-M'));
});

it('sorts warehouse stock when sort query param is provided', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('addrbook-warehouse-items');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $lowQty = Item::factory()->create(['code' => 'WH-LOW-QTY']);
    $highQty = Item::factory()->create(['code' => 'WH-HIGH-QTY']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $lowQty->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 2,
    ]);
    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $highQty->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 20,
    ]);

    $html = $this->actingAs($user)
        ->get(route('addrbook.type.items', ['warehouse', $warehouse->id, 'sort' => 'qtydesc']))
        ->assertOk()
        ->getContent();

    expect(strpos($html, 'WH-HIGH-QTY'))->toBeLessThan(strpos($html, 'WH-LOW-QTY'));
});

it('renders sortable column headers on warehouse stock page', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('addrbook-warehouse-items');

    $warehouse = Addrbook::factory()->warehouse()->create();

    $this->actingAs($user)
        ->get(route('addrbook.type.items', ['warehouse', $warehouse->id]))
        ->assertOk()
        ->assertSee('sort=codedesc', false)
        ->assertSee('sort=qtyasc', false);
});

it('shows colorway group price when type tag code differs from sku code prefix', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('addrbook-warehouse-items');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $typeTag = \App\Models\Tag::factory()->create([
        'type' => \App\Models\Tag::TYPE_TYPE,
        'code' => 'TSH',
        'name' => 'T-Shirt',
    ]);
    $group = \App\Models\ItemGroup::factory()->create([
        'master' => 'CX90032-01',
        'variant' => '01',
        'price' => 312_000,
    ]);
    $item = Item::factory()->create([
        'group_id' => $group->id,
        'type' => \App\Enums\ItemType::ITEM,
        'pcode' => 'CX90032-01',
        'code' => 'AJD-CX90032-01-S',
        'price' => 0,
    ]);
    $item->tags()->attach($typeTag->id);
    seedParentCatalogFromGroup($group, $item);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 2,
    ]);

    $this->actingAs($user)
        ->get(route('addrbook.type.items', ['warehouse', $warehouse->id]))
        ->assertOk()
        ->assertSee(format_table_currency(312_000, 'IDR ', 2), false)
        ->assertSee('data-copy-value="312000"', false);
});

it('shows effective selling price when sku price is zero', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('addrbook-warehouse-items');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $group = \App\Models\ItemGroup::factory()->create(['price' => 199_000]);
    $item = Item::factory()->create([
        'group_id' => $group->id,
        'price' => 0,
        'code' => 'WH-EFFECTIVE-PRICE-S',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 4,
    ]);

    $this->actingAs($user)
        ->get(route('addrbook.type.items', ['warehouse', $warehouse->id]))
        ->assertOk()
        ->assertSee(format_table_currency($item->effectivePrice(), 'IDR ', 2), false);
});

it('shows optional item and group alias column toggles on warehouse stock page', function () {
    if (! Schema::hasColumn('item_group', 'alias')) {
        Schema::table('item_group', function ($table) {
            $table->string('alias')->nullable();
        });
    }

    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('addrbook-warehouse-items');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $group = \App\Models\ItemGroup::factory()->create(['name' => 'RUNNING SHIRT']);
    DB::table('item_group')->where('id', $group->id)->update(['alias' => 'GROUP ALIAS SKU']);

    $item = Item::factory()->create([
        'group_id' => $group->id,
        'name' => 'RUNNING SHIRT - GREEN - M',
        'code' => 'WH-ALIAS-COL-M',
    ]);
    DB::table('items')->where('id', $item->id)->update(['alias' => 'ITEM ALIAS SKU']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 3,
    ]);

    $this->actingAs($user)
        ->get(route('addrbook.type.items', ['warehouse', $warehouse->id]))
        ->assertOk()
        ->assertSee('x-model="showItemAlias"', false)
        ->assertSee('x-model="showGroupAlias"', false)
        ->assertSee('data-copy-col="item_alias"', false)
        ->assertSee('data-copy-col="group_alias"', false)
        ->assertSee('ITEM ALIAS SKU', false)
        ->assertSee('GROUP ALIAS SKU', false);
});

it('shows aria on order on warehouse items page when column exists', function () {
    if (! Schema::hasColumn('warehouse_item', 'on_order')) {
        $this->markTestSkipped('warehouse_item.on_order not migrated');
    }

    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('addrbook-warehouse-items');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'ARIA-ON-ORDER-SKU']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 10,
        'on_order' => 6,
    ]);

    $this->actingAs($user)
        ->get(route('addrbook.type.items', ['warehouse', $warehouse->id]))
        ->assertOk()
        ->assertSee('Aria on order', false)
        ->assertSee('data-copy-col="aria_on_order"', false)
        ->assertSee('data-copy-value="6"', false);
});

it('sorts warehouse stock by aria on order descending', function () {
    if (! Schema::hasColumn('warehouse_item', 'on_order')) {
        $this->markTestSkipped('warehouse_item.on_order not migrated');
    }

    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('addrbook-warehouse-items');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $low = Item::factory()->create(['code' => 'WH-OO-LOW']);
    $high = Item::factory()->create(['code' => 'WH-OO-HIGH']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $low->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 5,
        'on_order' => 1,
    ]);
    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $high->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 5,
        'on_order' => 9,
    ]);

    $html = $this->actingAs($user)
        ->get(route('addrbook.type.items', ['warehouse', $warehouse->id, 'sort' => 'onorderdesc']))
        ->assertOk()
        ->getContent();

    expect(strpos($html, 'WH-OO-HIGH'))->toBeLessThan(strpos($html, 'WH-OO-LOW'));
});
