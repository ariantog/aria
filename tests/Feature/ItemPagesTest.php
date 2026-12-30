<?php

use App\Enums\ItemBrand;
use App\Enums\ItemType;
use App\Models\Item;
use App\Models\ItemParent;
use App\Support\ItemImageResolver;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->user = User::factory()->create();
    $role = Role::create(['name' => 'Super Admin']);
    $this->user->assignRole($role);
});

test('items index page can be rendered', function () {
    $response = $this->actingAs($this->user)
        ->get(route('items.index'));

    $response->assertStatus(200);
});

test('items index shows effective price from parent group when sku price is zero', function () {
    $parent = \App\Models\ItemParent::query()->create([
        'parent_key' => '1:AJD:CX-EFFECTIVE',
        'price' => 275_000,
    ]);
    $group = \App\Models\ItemGroup::factory()->create([
        'parent_id' => $parent->id,
        'master' => 'CX-EFFECTIVE-01',
        'variant' => '01',
    ]);
    $item = Item::factory()->create([
        'group_id' => $group->id,
        'pcode' => 'CX-EFFECTIVE-01',
        'price' => 0,
        'code' => 'AJD-CX-EFFECTIVE-01-S',
    ]);

    $this->actingAs($this->user)
        ->get(route('items.index'))
        ->assertOk()
        ->assertSee('Rp '.format_amount($item->fresh()->effectivePrice(), 0), false);
});

test('items index shows database columns and collapsible filters', function () {
    $group = \App\Models\ItemGroup::factory()->create();
    $item = Item::factory()->create([
        'group_id' => $group->id,
        'name' => 'DISPLAY NAME - NAVY - S',
        'code' => 'AJD-FILTER-COL-S',
        'description' => '',
        'description2' => '',
    ]);
    ensureItemParentForGroup($group, $item);
    \App\Support\ItemCatalog::applyToGroup($group, [
        'description' => 'Item description text',
        'description2' => 'Internal note',
    ], $item);

    $this->actingAs($this->user)
        ->get(route('items.index'))
        ->assertOk()
        ->assertSee('>Barcode / Code<', false)
        ->assertSee('>Group<', false)
        ->assertSee('>Colorway<', false)
        ->assertSee('>Name<', false)
        ->assertSee('>Desc<', false)
        ->assertSee((string) $item->id, false)
        ->assertSee('data-testid="item-list-group-'.$item->id.'"', false)
        ->assertSee($item->fresh(['group', 'tags'])->groupParentUrl(), false)
        ->assertSee('AJD-FILTER-COL-S', false)
        ->assertSee('DISPLAY NAME - NAVY - S', false)
        ->assertSee('ITEM DESCRIPTION TEXT', false)
        ->assertSee('INTERNAL NOTE', false)
        ->assertDontSee('Stale item description', false)
        ->assertSee('data-testid="items-index-filters-toggle"', false)
        ->assertSee('aria-items-index-filters-open', false);
});

test('items index group column shows parent title and colorway column shows pcode', function () {
    $typeTag = \App\Models\Tag::factory()->create([
        'type' => \App\Models\Tag::TYPE_TYPE,
        'item_type' => ItemType::ITEM->value,
        'code' => 'CLN',
        'name' => 'Shorts',
    ]);
    $sizeTag = \App\Models\Tag::factory()->create(['type' => \App\Models\Tag::TYPE_SIZE, 'code' => 'XL', 'name' => 'XL']);
    $warnaTag = \App\Models\Tag::factory()->create(['type' => \App\Models\Tag::TYPE_WARNA, 'code' => 'RED', 'name' => 'RED']);

    $group = \App\Models\ItemGroup::factory()->create([
        'master' => 'CI00098-06',
        'variant' => '06',
        'name' => 'CI00098-06',
    ]);
    $item = Item::factory()->create([
        'group_id' => $group->id,
        'type' => ItemType::ITEM,
        'pcode' => 'CI00098-06',
        'code' => 'CLN-CI00098-06-XL',
        'name' => 'CORE SHORTS - XL',
    ]);
    $item->tags()->attach([$typeTag->id, $sizeTag->id, $warnaTag->id]);

    $parentKey = app(\App\Services\Items\ItemIdentityBuilder::class)->itemParentKey($item->fresh(['group', 'tags']));
    \App\Models\ItemParentPrice::query()->create([
        'parent_key' => $parentKey,
        'product_name' => 'CORE SHORTS',
    ]);

    $this->actingAs($this->user)
        ->get(route('items.index', ['search' => 'CLN-CI00098-06-XL']))
        ->assertOk()
        ->assertSee('data-testid="item-list-group-'.$item->id.'"', false)
        ->assertSee('CORE SHORTS', false)
        ->assertSee('data-testid="item-list-colorway-'.$item->id.'"', false)
        ->assertSee('CI00098-06', false);
});

test('items index search_catalog lists manufactured items and asset lancar together', function () {
    $manufactured = Item::factory()->create([
        'type' => ItemType::ITEM,
        'code' => 'CROSS-CAT-MFG-ONLY',
        'name' => 'Cross cat manufactured',
    ]);
    $asset = Item::factory()->create([
        'type' => ItemType::ASSET_LANCAR,
        'code' => 'CROSS-CAT-AL-ONLY',
        'name' => 'Cross cat asset',
    ]);

    $this->actingAs($this->user)
        ->get(route('items.index', [
            'search' => 'CROSS-CAT',
            'search_catalog' => 'items_and_asset_lancar',
        ]))
        ->assertOk()
        ->assertSee('data-testid="item-list-group-'.$manufactured->id.'"', false)
        ->assertSee('data-testid="item-list-group-'.$asset->id.'"', false);
});

test('items index exposes column toggles with persisted storage keys', function () {
    $this->actingAs($this->user)
        ->get(route('items.index'))
        ->assertOk()
        ->assertSee('data-testid="items-index-column-toggles"', false)
        ->assertSee('aria-items-index-columns', false)
        ->assertSee('x-model="showGroup"', false)
        ->assertSee('x-model="showColorway"', false)
        ->assertSee('x-model="showName"', false)
        ->assertSee('x-model="showDesc"', false)
        ->assertSee('x-model="showImage"', false)
        ->assertDontSee('x-model="showNb"', false)
        ->assertDontSee('Show Images', false);
});

test('asset lancar index exposes nb column toggle with persisted storage keys', function () {
    $this->actingAs($this->user)
        ->get(route('assetlancar.index'))
        ->assertOk()
        ->assertSee('data-testid="items-index-column-toggles"', false)
        ->assertSee('aria-assetlancar-index-columns', false)
        ->assertSee('x-model="showNb"', false)
        ->assertSee('x-show="showNb"', false);
});

test('asset lancar index shows reseller price column', function () {
    $item = Item::factory()->create([
        'type' => ItemType::ASSET_LANCAR,
        'code' => 'ASSET-RESELLER-COL',
        'reseller_price' => 72_000,
        'price' => 149_000,
    ]);

    $this->actingAs($this->user)
        ->get(route('assetlancar.index', ['code' => $item->code]))
        ->assertOk()
        ->assertSee('data-testid="items-index-toggle-reseller"', false)
        ->assertSee('x-show="showReseller"', false)
        ->assertSee('data-testid="item-list-reseller-'.$item->id.'"', false)
        ->assertSee('72', false);
});

test('manufactured items index does not expose reseller column toggle', function () {
    $this->actingAs($this->user)
        ->get(route('items.index'))
        ->assertOk()
        ->assertDontSee('data-testid="items-index-toggle-reseller"', false)
        ->assertDontSee('x-show="showReseller"', false);
});

test('items and asset lancar index show jubelio and shopee link columns', function () {
    $linked = Item::factory()->create([
        'code' => 'SHOPEE-LIST-LINKED',
        'jubelio_item_id' => 88001,
        'shopee_item_id' => 50001,
        'shopee_model_id' => 90001,
    ]);
    $unlinked = Item::factory()->create([
        'code' => 'SHOPEE-LIST-UNLINKED',
        'jubelio_item_id' => null,
        'shopee_item_id' => null,
    ]);

    $assetLinked = Item::factory()->create([
        'type' => ItemType::ASSET_LANCAR,
        'code' => 'ASSET-SHOPEE-LINKED',
        'shopee_item_id' => 60002,
        'shopee_model_id' => null,
    ]);

    foreach (['items.index' => [$linked, $unlinked], 'assetlancar.index' => [$assetLinked]] as $route => $items) {
        $response = $this->actingAs($this->user)->get(route($route))->assertOk();
        $response->assertSee('>Shopee<', false);
        foreach ($items as $item) {
            $response->assertSee('data-testid="item-list-shopee-'.$item->id.'"', false);
        }
    }

    $this->actingAs($this->user)
        ->get(route('items.index', ['code' => 'SHOPEE-LIST-LINKED']))
        ->assertOk()
        ->assertSee('50001/90001', false)
        ->assertSee('88001', false);

    $this->actingAs($this->user)
        ->get(route('items.index', ['code' => 'SHOPEE-LIST-UNLINKED']))
        ->assertOk()
        ->assertSee('data-testid="item-list-shopee-'.$unlinked->id.'"', false)
        ->assertSee('no sync', false);

    $this->actingAs($this->user)
        ->get(route('assetlancar.index', ['code' => 'ASSET-SHOPEE-LINKED']))
        ->assertOk()
        ->assertSee('60002', false);
});

test('items index filters by shopee item id', function () {
    $match = Item::factory()->create([
        'code' => 'SHOPEE-ID-FILTER-M',
        'shopee_item_id' => 707070,
    ]);
    Item::factory()->create([
        'code' => 'SHOPEE-ID-OTHER-M',
        'shopee_item_id' => 808080,
    ]);

    $this->actingAs($this->user)
        ->get(route('items.index', ['shopee_item_id' => 707070]))
        ->assertOk()
        ->assertSee('data-testid="items-filter-shopee-item-id"', false)
        ->assertSee('SHOPEE-ID-FILTER-M', false)
        ->assertDontSee('SHOPEE-ID-OTHER-M', false);
});

test('assetlancar index filters by shopee item id', function () {
    $match = Item::factory()->create([
        'type' => ItemType::ASSET_LANCAR,
        'code' => 'ASSET-SHOPEE-ID-FILTER',
        'shopee_item_id' => 606060,
    ]);
    Item::factory()->create([
        'type' => ItemType::ASSET_LANCAR,
        'code' => 'ASSET-SHOPEE-ID-OTHER',
        'shopee_item_id' => 505050,
    ]);

    $this->actingAs($this->user)
        ->get(route('assetlancar.index', ['shopee_item_id' => 606060]))
        ->assertOk()
        ->assertSee('ASSET-SHOPEE-ID-FILTER', false)
        ->assertDontSee('ASSET-SHOPEE-ID-OTHER', false);
});

test('items index lookup filter matches id code and legacy_code substrings', function () {
    $byCode = Item::factory()->create(['code' => 'AJD-CX90151-01-M', 'legacy_code' => null]);
    $byLegacy = Item::factory()->create(['code' => 'AJD-NEW-SKU-S', 'legacy_code' => 'OLD-90151-LEGACY']);
    $byId = Item::factory()->create(['code' => 'AJD-ID-LOOKUP-S', 'legacy_code' => null]);
    $other = Item::factory()->create(['code' => 'AJD-OTHER-CODE-S', 'legacy_code' => null]);

    $this->actingAs($this->user)
        ->get(route('items.index', ['code' => '90151']))
        ->assertOk()
        ->assertSee('AJD-CX90151-01-M', false)
        ->assertSee('AJD-NEW-SKU-S', false)
        ->assertDontSee('AJD-OTHER-CODE-S', false);

    $this->actingAs($this->user)
        ->get(route('items.index', ['code' => (string) $byId->id]))
        ->assertOk()
        ->assertSee('AJD-ID-LOOKUP-S', false)
        ->assertDontSee('AJD-CX90151-01-M', false);
});

test('items index name filter searches item name and group name', function () {
    $group = \App\Models\ItemGroup::factory()->create(['name' => 'GROUP TITLE MATCH']);
    Item::factory()->create([
        'group_id' => $group->id,
        'name' => 'DISPLAY FILTER MATCH - M',
        'code' => 'AJD-DISPLAY-FILTER-M',
    ]);
    Item::factory()->create([
        'group_id' => \App\Models\ItemGroup::factory()->create(['name' => 'GROUP TITLE MATCH ONLY']),
        'name' => 'OTHER ITEM NAME - RED - L',
        'code' => 'AJD-GROUP-FILTER-L',
    ]);
    Item::factory()->create([
        'name' => 'OTHER ITEM - RED - L',
        'code' => 'AJD-OTHER-FILTER-L',
    ]);

    $this->actingAs($this->user)
        ->get(route('items.index', ['name' => 'DISPLAY FILTER MATCH']))
        ->assertOk()
        ->assertSee('AJD-DISPLAY-FILTER-M', false)
        ->assertDontSee('AJD-OTHER-FILTER-L', false);

    $this->actingAs($this->user)
        ->get(route('items.index', ['name' => 'GROUP TITLE MATCH ONLY']))
        ->assertOk()
        ->assertSee('AJD-GROUP-FILTER-L', false)
        ->assertDontSee('AJD-DISPLAY-FILTER-M', false);
});

test('items index name filter finds item by group product title energy', function () {
    $group = \App\Models\ItemGroup::factory()->create(['name' => 'ENERGY']);
    Item::factory()->create([
        'group_id' => $group->id,
        'name' => 'hj00022',
        'code' => 'AJD-ENERGY-HJ-M',
    ]);
    Item::factory()->create([
        'name' => 'other-item',
        'code' => 'AJD-OTHER-ITEM-M',
    ]);

    $this->actingAs($this->user)
        ->get(route('items.index', ['name' => 'energy']))
        ->assertOk()
        ->assertSee('AJD-ENERGY-HJ-M', false)
        ->assertDontSee('AJD-OTHER-ITEM-M', false);
});

test('item and asset lancar code filter treats percent as a like wildcard', function (string $routeName, ItemType $type) {
    Item::factory()->create([
        'type' => $type,
        'code' => 'CX00122-RED-03',
        'legacy_code' => null,
    ]);
    Item::factory()->create([
        'type' => $type,
        'code' => 'CX00122-RED-01',
        'legacy_code' => null,
    ]);
    Item::factory()->create([
        'type' => $type,
        'code' => 'ZZ99999-03',
        'legacy_code' => 'OLDCX00122-LEGACY-01',
    ]);
    Item::factory()->create([
        'type' => $type,
        'code' => 'NEW-SKU-AFTER-CONVERT',
        'legacy_code' => 'OLDCX00122-NAVY-03',
    ]);

    $this->actingAs($this->user)
        ->get(route($routeName, ['code' => 'cx00122%03']))
        ->assertOk()
        ->assertSee('CX00122-RED-03', false)
        ->assertSee('NEW-SKU-AFTER-CONVERT', false)
        ->assertDontSee('CX00122-RED-01', false)
        ->assertDontSee('ZZ99999-03', false);
})->with([
    'items' => ['items.index', ItemType::ITEM],
    'assetlancar' => ['assetlancar.index', ItemType::ASSET_LANCAR],
]);

test('item and asset lancar name filter treats percent as a like wildcard', function (string $routeName, ItemType $type) {
    Item::factory()->create([
        'type' => $type,
        'name' => 'ELBOW STRAP BLACK 03',
        'code' => 'AL-NAME-MATCH-03',
    ]);
    Item::factory()->create([
        'type' => $type,
        'name' => 'ELBOW STRAP BLACK',
        'code' => 'AL-NAME-PARTIAL',
    ]);
    Item::factory()->create([
        'type' => $type,
        'name' => 'OTHER PRODUCT 03',
        'code' => 'AL-NAME-OTHER-03',
    ]);

    $this->actingAs($this->user)
        ->get(route($routeName, ['name' => 'elbow%03']))
        ->assertOk()
        ->assertSee('AL-NAME-MATCH-03', false)
        ->assertDontSee('AL-NAME-PARTIAL', false)
        ->assertDontSee('AL-NAME-OTHER-03', false);
})->with([
    'items' => ['items.index', ItemType::ITEM],
    'assetlancar' => ['assetlancar.index', ItemType::ASSET_LANCAR],
]);

test('items index name filter searches group alias when product title is stored there', function () {
    if (! \Illuminate\Support\Facades\Schema::hasColumn('item_group', 'alias')) {
        \Illuminate\Support\Facades\Schema::table('item_group', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->string('alias')->nullable();
        });
    }

    $group = \App\Models\ItemGroup::factory()->create(['name' => 'HJ00022']);
    \Illuminate\Support\Facades\DB::table('item_group')
        ->where('id', $group->id)
        ->update(['alias' => 'energy']);

    Item::factory()->create([
        'group_id' => $group->id,
        'name' => 'hj00022',
        'code' => 'AJD-ENERGY-ALIAS-M',
    ]);

    $this->actingAs($this->user)
        ->get(route('items.index', ['name' => 'energy']))
        ->assertOk()
        ->assertSee('AJD-ENERGY-ALIAS-M', false);
});

test('catalogDescription prefers items.description over item_group when set', function () {
    $group = \App\Models\ItemGroup::factory()->make([
        'description' => 'MIKRO MOTIF CAMO HIJAU',
        'description2' => 'GROUP NB',
    ]);
    $item = Item::factory()->make([
        'group_id' => 24961,
        'description' => 'MIKRO MOTIF HIJAU',
        'description2' => 'ITEM NB',
        'type' => ItemType::ITEM,
    ]);
    $item->setRelation('group', $group);

    expect($item->catalogDescription())->toBe('MIKRO MOTIF HIJAU')
        ->and($item->catalogDescription2())->toBe('ITEM NB');
});

test('catalogDescription prefers parent when leftover item text mirrors the parent', function () {
    $parent = new \App\Models\ItemParent([
        'description' => 'MIKRO MOTIF CAMO HIJAU',
        'description2' => 'GROUP NB',
    ]);
    $group = \App\Models\ItemGroup::factory()->make();
    $group->setRelation('parent', $parent);
    $item = Item::factory()->make([
        'group_id' => 24961,
        'description' => 'MIKRO MOTIF CAMO HIJAU',
        'description2' => 'GROUP NB',
        'type' => ItemType::ITEM,
    ]);
    $item->setRelation('group', $group);

    expect($item->catalogDescription())->toBe('MIKRO MOTIF CAMO HIJAU')
        ->and($item->catalogDescription2())->toBe('GROUP NB');
});

test('catalogDescription falls back to parent when items.description is empty', function () {
    $parent = new \App\Models\ItemParent([
        'description' => 'GROUP DESC',
        'description2' => 'GROUP NB',
    ]);
    $group = \App\Models\ItemGroup::factory()->make();
    $group->setRelation('parent', $parent);
    $item = Item::factory()->make([
        'group_id' => 24961,
        'description' => '',
        'description2' => '',
        'type' => ItemType::ITEM,
    ]);
    $item->setRelation('group', $group);

    expect($item->catalogDescription())->toBe('GROUP DESC')
        ->and($item->catalogDescription2())->toBe('GROUP NB');
});

test('catalogDescription falls back to the item column when there is no group', function () {
    $item = Item::factory()->make([
        'group_id' => 0,
        'description' => 'UNGROUPED DESC',
        'description2' => 'UNGROUPED NB',
    ]);
    $item->setRelation('group', null);

    expect($item->catalogDescription())->toBe('UNGROUPED DESC')
        ->and($item->catalogDescription2())->toBe('UNGROUPED NB');
});

test('catalogBrand and catalogGenre prefer parent values when they are set', function () {
    $parent = \App\Models\ItemParent::query()->create([
        'parent_key' => '1:test-brand-genre',
        'brand' => \App\Enums\ItemBrand::CX9,
        'genre' => 6480,
    ]);
    $group = \App\Models\ItemGroup::factory()->make([
        'parent_id' => $parent->id,
        'brand' => \App\Enums\ItemBrand::NO_BRAND,
        'genre' => 0,
    ]);
    $group->setRelation('parent', $parent);
    $item = Item::factory()->make([
        'group_id' => 24961,
        'brand' => \App\Enums\ItemBrand::NO_BRAND,
        'genre' => 12,
    ]);
    $item->setRelation('group', $group);

    expect($item->catalogBrand())->toBe(\App\Enums\ItemBrand::CX9)
        ->and($item->catalogGenre())->toBe(6480);
});

test('catalogBrand falls back to the item column when the group brand is empty', function () {
    $group = \App\Models\ItemGroup::factory()->make([
        'brand' => \App\Enums\ItemBrand::NO_BRAND,
        'genre' => 0,
    ]);
    $item = Item::factory()->make([
        'group_id' => 24961,
        'brand' => \App\Enums\ItemBrand::CX0,
        'genre' => 99,
    ]);
    $item->setRelation('group', $group);

    expect($item->catalogBrand())->toBe(\App\Enums\ItemBrand::CX0)
        ->and($item->catalogGenre())->toBe(99);
});

test('getItemName uses scoped bare title with color and size segments', function () {
    $group = \App\Models\ItemGroup::factory()->make(['name' => 'GROUP PRODUCT NAME']);
    $group->setRawAttributes(array_merge($group->getAttributes(), ['alias' => 'GROUP ALIAS NAME']));

    $warna = \App\Models\Tag::factory()->create(['type' => \App\Models\Tag::TYPE_WARNA, 'code' => 'NAVY', 'name' => 'Navy']);
    $size = \App\Models\Tag::factory()->create(['type' => \App\Models\Tag::TYPE_SIZE, 'code' => 'S', 'name' => 'S']);

    $item = Item::factory()->make([
        'name' => 'ITEM DISPLAY NAME - NAVY - S',
        'type' => \App\Enums\ItemType::ITEM,
        'pcode' => 'CX90233-23',
        'alias' => 'SKU OVERRIDE TITLE',
    ]);
    $item->setRelation('group', $group);
    $item->setRelation('tags', collect([$warna, $size]));

    expect($item->getItemName())->toBe('SKU OVERRIDE TITLE - NAVY - S');
});

test('items index name column shows the item display name not the group alias', function () {
    if (! \Illuminate\Support\Facades\Schema::hasColumn('item_group', 'alias')) {
        \Illuminate\Support\Facades\Schema::table('item_group', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->string('alias')->nullable();
        });
    }

    $group = \App\Models\ItemGroup::factory()->create(['name' => 'GROUP PRODUCT NAME']);
    \Illuminate\Support\Facades\DB::table('item_group')
        ->where('id', $group->id)
        ->update(['alias' => 'UNBEATABLE DUAL LAYER SHORTS - BLACK']);

    $item = Item::factory()->create([
        'group_id' => $group->id,
        'name' => 'UNBEATABLE DUAL LAYER SHORTS - GREEN - XL',
        'code' => 'CLN-CX90113-05-XL',
    ]);

    $this->actingAs($this->user)
        ->get(route('items.index'))
        ->assertOk()
        ->assertSee('UNBEATABLE DUAL LAYER SHORTS - GREEN - XL', false)
        ->assertDontSee('UNBEATABLE DUAL LAYER SHORTS - BLACK', false)
        ->assertSee('CLN-CX90113-05-XL', false)
        ->assertDontSee('CLN-CX90113-05...', false)
        ->assertSee('data-testid="item-list-name-'.$item->id.'"', false)
        ->assertSee('data-testid="item-list-code-'.$item->id.'"', false);
});

test('asset lancar index shows the full sku without truncating the code column', function () {
    $item = Item::factory()->create([
        'type' => \App\Enums\ItemType::ASSET_LANCAR,
        'name' => 'ELBOW STRAP - BLACKWHITE',
        'code' => 'ELBOWSUPPORT-02-BLACKWHITE',
        'pcode' => 'ELBOWSUPPORT-02',
    ]);

    $this->actingAs($this->user)
        ->get(route('assetlancar.index'))
        ->assertOk()
        ->assertSee('ELBOWSUPPORT-02-BLACKWHITE', false)
        ->assertSee('ELBOW STRAP - BLACKWHITE', false)
        ->assertSee('data-testid="item-list-code-'.$item->id.'"', false)
        ->assertDontSee('ELBOWSUPPORT-02-BLACKW...', false);
});

test('items index desc filter searches group description for grouped skus', function () {
    $group = \App\Models\ItemGroup::factory()->create(['description' => 'MIKRO MOTIF CAMO HIJAU']);
    Item::factory()->create([
        'group_id' => $group->id,
        'code' => 'AJD-DESC-FILTER-M',
        'description' => 'PUTIH LEGACY ITEM TEXT',
    ]);
    Item::factory()->create([
        'group_id' => \App\Models\ItemGroup::factory()->create(['description' => 'OTHER GROUP DESC']),
        'code' => 'AJD-DESC-OTHER-M',
        'description' => 'OTHER DESCRIPTION',
    ]);

    $this->actingAs($this->user)
        ->get(route('items.index', ['desc' => 'MIKRO MOTIF CAMO HIJAU']))
        ->assertOk()
        ->assertSee('AJD-DESC-FILTER-M', false)
        ->assertDontSee('AJD-DESC-OTHER-M', false);

    $this->actingAs($this->user)
        ->get(route('items.index', ['desc' => 'PUTIH LEGACY ITEM TEXT']))
        ->assertOk()
        ->assertDontSee('AJD-DESC-FILTER-M', false);
});

test('items index brand filter matches item_group.brand when the item mirror is stale', function () {
    $group = \App\Models\ItemGroup::factory()->create(['brand' => ItemBrand::CX9]);
    Item::factory()->create([
        'group_id' => $group->id,
        'code' => 'AJD-BRAND-FILTER-S',
        'brand' => ItemBrand::NO_BRAND,
    ]);
    Item::factory()->create([
        'code' => 'AJD-BRAND-OTHER-S',
        'brand' => ItemBrand::HJ,
    ]);

    $this->actingAs($this->user)
        ->get(route('items.index', ['brand' => ItemBrand::CX9->value]))
        ->assertOk()
        ->assertSee('AJD-BRAND-FILTER-S', false)
        ->assertDontSee('AJD-BRAND-OTHER-S', false);
});

test('items index desc filter searches item description when the sku has no group', function () {
    Item::factory()->create([
        'group_id' => null,
        'code' => 'AJD-UNGROUPED-DESC-M',
        'description' => 'UNGROUPED ITEM DESC',
    ]);
    Item::factory()->create([
        'group_id' => \App\Models\ItemGroup::factory()->create(['description' => 'GROUPED DESC']),
        'code' => 'AJD-GROUPED-DESC-M',
        'description' => 'UNGROUPED ITEM DESC',
    ]);

    $this->actingAs($this->user)
        ->get(route('items.index', ['desc' => 'UNGROUPED ITEM DESC']))
        ->assertOk()
        ->assertSee('AJD-UNGROUPED-DESC-M', false)
        ->assertDontSee('AJD-GROUPED-DESC-M', false);
});

test('items create page can be rendered', function () {
    $response = $this->actingAs($this->user)
        ->get(route('items.create'));

    $response->assertStatus(200);
});

test('item show and edit prefer the item description when it differs from the group column', function () {
    $group = \App\Models\ItemGroup::factory()->create([
        'master' => 'CX00122',
        'variant' => '04',
        'name' => 'CX00122/04',
        'description' => 'MIKRO MOTIF CAMO HIJAU',
    ]);
    $item = Item::factory()->create([
        'group_id' => $group->id,
        'code' => 'CLNCX0012204S',
        'pcode' => 'CX00122/04',
        'name' => 'CLN CX00122/04 S',
        'description' => 'MIKRO MOTIF HIJAU',
    ]);

    $this->actingAs($this->user)
        ->get(route('items.show', $item))
        ->assertOk()
        ->assertSee('data-testid="item-catalog-description"', false)
        ->assertSee('MIKRO MOTIF HIJAU', false)
        ->assertDontSee('>MIKRO MOTIF CAMO HIJAU<', false);

    $this->actingAs($this->user)
        ->get(route('items.edit', $item))
        ->assertOk()
        ->assertSee('data-testid="item-form-catalog-links"', false)
        ->assertSee('Colorway editor', false);
});

test('asset lancar show shares colorway image across sizes in the same group', function () {
    $imageRoot = storage_path('framework/testing/item-show-image');
    File::deleteDirectory($imageRoot);
    Config::set('core-nation.item_image_path', $imageRoot.DIRECTORY_SEPARATOR);
    Config::set('core-nation.item_image_url', 'http://localhost/test-item-image/');
    Config::set('core-nation.cdn_path', $imageRoot.DIRECTORY_SEPARATOR);
    File::ensureDirectoryExists($imageRoot);

    $group = \App\Models\ItemGroup::factory()->create([
        'master' => 'ELBOW-88',
        'variant' => 'BLUE',
    ]);

    $sizeS = Item::factory()->create([
        'type' => ItemType::ASSET_LANCAR,
        'group_id' => $group->id,
        'pcode' => 'ELBOW-88',
        'code' => 'ELBOW-88-BLUE-S',
    ]);
    $sizeM = Item::factory()->create([
        'type' => ItemType::ASSET_LANCAR,
        'group_id' => $group->id,
        'pcode' => 'ELBOW-88',
        'code' => 'ELBOW-88-BLUE-M',
    ]);

    $resolver = app(ItemImageResolver::class);
    $diskPath = $resolver->diskPathForId((int) $group->id);
    File::ensureDirectoryExists(dirname($diskPath));
    File::put($diskPath, 'shared colorway product photo');

    $imageUrl = $resolver->publicUrlForId((int) $group->id);

    $this->actingAs($this->user)
        ->get(route('assetlancar.show', $sizeM))
        ->assertOk()
        ->assertSee($imageUrl, false);

    expect($sizeS->fresh()->image_url)->toBe($imageUrl)
        ->and($sizeM->fresh()->image_url)->toBe($imageUrl);

    File::deleteDirectory($imageRoot);
});

test('items show page links group and tags to filtered lists', function () {
    $typeTag = \App\Models\Tag::factory()->create([
        'type' => \App\Models\Tag::TYPE_TYPE,
        'item_type' => \App\Enums\ItemType::ITEM->value,
        'code' => 'AJD',
        'name' => 'Jacket',
    ]);
    $warnaTag = \App\Models\Tag::factory()->create([
        'type' => \App\Models\Tag::TYPE_WARNA,
        'code' => 'NAVY',
        'name' => 'NAVY',
    ]);
    $group = \App\Models\ItemGroup::factory()->create([
        'master' => 'CX93024',
        'variant' => '05',
        'name' => 'RUNNING SHIRT',
    ]);
    $item = Item::factory()->create([
        'group_id' => $group->id,
        'code' => 'AJD-CX93024-05-S',
        'pcode' => 'CX93024-05',
    ]);
    $item->tags()->attach([$typeTag->id, $warnaTag->id]);

    $parent = ensureItemParentForGroup($group, $item);
    $groupUrl = route('items.group-parent-detail', $parent->id);

    $colorwayEditUrl = route('items.colorway-edit', $group->id);

    $this->actingAs($this->user)
        ->get(route('items.show', $item))
        ->assertOk()
        ->assertSee('data-testid="item-detail-edit-actions"', false)
        ->assertSee('data-testid="item-detail-parent-group-link"', false)
        ->assertSee('data-testid="item-detail-colorway-edit-link"', false)
        ->assertSee('data-testid="item-detail-edit-details-link"', false)
        ->assertSee('Edit SKU details', false)
        ->assertSee($groupUrl, false)
        ->assertSee($colorwayEditUrl, false)
        ->assertSee($warnaTag->itemsIndexFilterUrl($item->type), false)
        ->assertSee($typeTag->itemsIndexFilterUrl($item->type), false);
});

test('items edit page can be rendered', function () {
    $item = Item::factory()->create();

    $response = $this->actingAs($this->user)
        ->get(route('items.edit', $item));

    $response->assertStatus(200);
});

test('item create and edit forms mark shared colorway attributes', function () {
    $typeTag = \App\Models\Tag::factory()->create([
        'type' => \App\Models\Tag::TYPE_TYPE,
        'item_type' => \App\Enums\ItemType::ITEM->value,
        'code' => 'AJD',
        'name' => 'Jacket',
    ]);
    $sizeTag = \App\Models\Tag::factory()->create(['type' => \App\Models\Tag::TYPE_SIZE, 'code' => 'S', 'name' => 'Small']);
    $warnaTag = \App\Models\Tag::factory()->create(['type' => \App\Models\Tag::TYPE_WARNA, 'code' => 'BLUE', 'name' => 'BLUE']);
    $jahitTag = \App\Models\Tag::factory()->create(['type' => \App\Models\Tag::TYPE_JAHIT, 'code' => 'J1', 'name' => 'Jahit1']);
    $group = \App\Models\ItemGroup::factory()->create(['master' => 'CX90001-01', 'variant' => '01', 'name' => 'CX90001-01']);
    $item = Item::factory()->create([
        'type' => \App\Enums\ItemType::ITEM,
        'group_id' => $group->id,
        'pcode' => 'CX90001-01',
        'code' => 'AJD-CX90001-01-S',
    ]);
    $item->tags()->attach([$typeTag->id, $sizeTag->id, $warnaTag->id, $jahitTag->id]);

    $this->actingAs($this->user)
        ->get(route('items.create'))
        ->assertOk()
        ->assertSee('data-testid="item-catalog-panel"', false)
        ->assertSee('data-testid="item-form-create-catalog-hint"', false)
        ->assertSee('data-testid="item-form-parent-defaults"', false)
        ->assertSee('data-testid="item-pricing-create"', false)
        ->assertSee('data-testid="item-form-pricing-price-value"', false)
        ->assertDontSee('data-testid="item-form-pricing-ongkir-value"', false)
        ->assertSee('data-testid="item-form-description"', false)
        ->assertDontSee('Stored product name (this colorway)', false)
        ->assertDontSee('data-testid="item-catalog-tabs"', false)
        ->assertDontSee('data-testid="item-catalog-scope-toolbar"', false)
        ->assertDontSee('each row keeps its own price', false);

    $this->actingAs($this->user)
        ->get(route('assetlancar.create'))
        ->assertOk()
        ->assertSee('data-testid="item-form-create-catalog-hint"', false)
        ->assertSee('data-testid="item-form-parent-defaults"', false)
        ->assertSee('data-testid="item-form-description"', false)
        ->assertSee('data-testid="item-form-pricing-ongkir-value"', false)
        ->assertDontSee('Ongkir is per SKU only (preview dropdown)', false);

    $this->actingAs($this->user)
        ->get(route('items.edit', $item))
        ->assertOk()
        ->assertSee('data-testid="item-catalog-panel"', false)
        ->assertSee('data-testid="item-form-catalog-links"', false)
        ->assertSee('data-testid="item-form-ongkir"', false)
        ->assertSee('data-testid="item-form-pricing-colorway-hint"', false)
        ->assertSee('Colorway editor', false)
        ->assertDontSee('data-testid="item-catalog-tab-colorway"', false)
        ->assertDontSee('data-testid="item-pricing-create"', false)
        ->assertDontSee('data-testid="item-form-pricing-price-value"', false);
});

test('item edit leaves stored colorway product name empty when inheriting parent title', function () {
    $typeTag = \App\Models\Tag::factory()->create([
        'type' => \App\Models\Tag::TYPE_TYPE,
        'item_type' => \App\Enums\ItemType::ITEM->value,
        'code' => 'AJD',
        'name' => 'Jacket',
    ]);
    $sizeTag = \App\Models\Tag::factory()->create(['type' => \App\Models\Tag::TYPE_SIZE, 'code' => 'S', 'name' => 'Small']);
    $warnaTag = \App\Models\Tag::factory()->create(['type' => \App\Models\Tag::TYPE_WARNA, 'code' => 'BLUE', 'name' => 'BLUE']);
    $jahitTag = \App\Models\Tag::factory()->create(['type' => \App\Models\Tag::TYPE_JAHIT, 'code' => 'J1', 'name' => 'Jahit1']);

    $group = \App\Models\ItemGroup::factory()->create([
        'master' => 'CX93249-03',
        'variant' => '03',
        'name' => 'CX93249-03',
    ]);
    $item = Item::factory()->create([
        'type' => \App\Enums\ItemType::ITEM,
        'group_id' => $group->id,
        'pcode' => 'CX93249-03',
        'code' => 'AJD-CX93249-03-S',
        'name' => 'PARENT RUNNING SHIRT - S',
    ]);
    $item->tags()->attach([$typeTag->id, $sizeTag->id, $warnaTag->id, $jahitTag->id]);

    $parentKey = app(\App\Services\Items\ItemIdentityBuilder::class)->itemParentKey($item);
    \App\Support\ItemProductTitle::syncParentProductName($parentKey, 'PARENT RUNNING SHIRT');

    $this->actingAs($this->user)
        ->getJson(route('items.pcode-name', [
            'pcode' => 'CX93249-03',
            'type' => \App\Enums\ItemType::ITEM->value,
            'stored_colorway_title_only' => 1,
        ]))
        ->assertOk()
        ->assertJson(['product_name' => null, 'found' => true]);

    $this->actingAs($this->user)
        ->get(route('items.edit', $item))
        ->assertOk()
        ->assertSee('data-testid="item-form-catalog-links"', false)
        ->assertSee('PARENT RUNNING SHIRT', false)
        ->assertDontSee('data-testid="item-form-product-name"', false);
});

test('asset edit form shows the bare product title not the unique group name', function () {
    $group = \App\Models\ItemGroup::factory()->create([
        'master' => 'ELBOWSUPPORT-02',
        'variant' => 'BLACKWHITE',
        'name' => 'ELBOW STRAP - BLACKWHITE (ELBOWSUPPORT-02)',
    ]);
    $typeTag = \App\Models\Tag::factory()->create([
        'type' => \App\Models\Tag::TYPE_TYPE,
        'item_type' => \App\Enums\ItemType::ASSET_LANCAR->value,
        'code' => 'ELBOW',
        'name' => 'Elbow',
    ]);
    $warnaTag = \App\Models\Tag::factory()->create([
        'type' => \App\Models\Tag::TYPE_WARNA,
        'code' => 'BLACKWHITE',
        'name' => 'BLACKWHITE',
    ]);
    $sizeTag = \App\Models\Tag::factory()->create([
        'type' => \App\Models\Tag::TYPE_SIZE,
        'code' => 'AS',
        'name' => 'All Size',
    ]);
    $item = Item::factory()->create([
        'type' => \App\Enums\ItemType::ASSET_LANCAR,
        'group_id' => $group->id,
        'pcode' => 'ELBOWSUPPORT-02',
        'code' => 'ELBOWSUPPORT-02-BLACKWHITE',
        'name' => 'ELBOW STRAP - BLACKWHITE',
    ]);
    $item->tags()->attach([$typeTag->id, $warnaTag->id, $sizeTag->id]);

    $colorwayEditUrl = route('items.colorway-edit', $group->id);

    $this->actingAs($this->user)
        ->get(route('assetlancar.edit', $item))
        ->assertOk()
        ->assertSee('data-testid="tag-filter-size"', false)
        ->assertSee('data-testid="tag-picker-size"', false)
        ->assertSee('data-tag-selected="1"', false)
        ->assertSee('checked', false)
        ->assertDontSee('data-testid="tag-filter-warna"', false)
        ->assertDontSee('data-testid="tag-filter-type"', false)
        ->assertDontSee('data-testid="item-form-shared-tags"', false)
        ->assertSee('data-testid="item-form-catalog-links"', false)
        ->assertSee('Colorway editor', false)
        ->assertSee($colorwayEditUrl, false)
        ->assertDontSee('data-testid="item-form-product-name"', false);
});

test('manufactured item edit form pins size tag and links shared tags to colorway editor', function () {
    $typeTag = \App\Models\Tag::factory()->create([
        'type' => \App\Models\Tag::TYPE_TYPE,
        'item_type' => \App\Enums\ItemType::ITEM->value,
        'code' => 'AJD',
        'name' => 'Jacket',
    ]);
    $warnaTag = \App\Models\Tag::factory()->create([
        'type' => \App\Models\Tag::TYPE_WARNA,
        'code' => '23',
        'name' => '23',
    ]);
    $jahitTag = \App\Models\Tag::factory()->create([
        'type' => \App\Models\Tag::TYPE_JAHIT,
        'code' => 'J1',
        'name' => 'Jahit 1',
    ]);
    $sizeTag = \App\Models\Tag::factory()->create([
        'type' => \App\Models\Tag::TYPE_SIZE,
        'code' => 'S',
        'name' => 'Small',
    ]);
    $group = \App\Models\ItemGroup::factory()->create([
        'master' => 'CX93024-23',
        'variant' => '23',
        'name' => 'CX93024-23',
    ]);
    $item = Item::factory()->create([
        'type' => \App\Enums\ItemType::ITEM,
        'group_id' => $group->id,
        'pcode' => 'CX93024-23',
        'code' => 'AJD-CX93024-23-S',
    ]);
    $item->tags()->attach([$typeTag->id, $warnaTag->id, $jahitTag->id, $sizeTag->id]);

    $this->actingAs($this->user)
        ->get(route('items.edit', $item))
        ->assertOk()
        ->assertDontSee('data-testid="item-form-sku-size"', false)
        ->assertSee('name="tags[sizes][]"', false)
        ->assertDontSee('data-testid="tag-filter-jahit"', false)
        ->assertDontSee('data-testid="item-form-shared-tags"', false)
        ->assertSee('Colorway editor', false)
        ->assertSee(route('items.colorway-edit', $group->id), false);
});

test('items json lookup resolves barcode by numeric item id', function () {
    $item = Item::factory()->create([
        'name' => 'Scanned SKU',
        'code' => 'AJD-TEST-01-S',
        'price' => 125_000,
    ]);

    $response = $this->actingAs($this->user)
        ->getJson('/items?id='.$item->id.'&json=1');

    $response->assertSuccessful();
    $payload = $response->json();
    expect($payload)->toHaveCount(1)
        ->and($payload[0]['id'])->toBe($item->id)
        ->and($payload[0]['name'])->toBe('Scanned SKU')
        ->and($payload[0]['code'])->toBe('AJD-TEST-01-S');
});

test('items json lookup returns empty array for unknown id', function () {
    $response = $this->actingAs($this->user)
        ->getJson('/items?id=999999&json=1');

    $response->assertSuccessful();
    expect($response->json())->toBe([]);
});

test('distinctLegacyCode hides empty or duplicate sku', function () {
    expect(Item::factory()->make(['code' => 'NEW-SKU', 'legacy_code' => 'OLD-SKU'])->distinctLegacyCode())->toBe('OLD-SKU')
        ->and(Item::factory()->make(['code' => 'NEW-SKU', 'legacy_code' => null])->distinctLegacyCode())->toBeNull()
        ->and(Item::factory()->make(['code' => 'NEW-SKU', 'legacy_code' => ''])->distinctLegacyCode())->toBeNull()
        ->and(Item::factory()->make(['code' => 'NEW-SKU', 'legacy_code' => '  '])->distinctLegacyCode())->toBeNull()
        ->and(Item::factory()->make(['code' => 'NEW-SKU', 'legacy_code' => 'NEW-SKU'])->distinctLegacyCode())->toBeNull()
        ->and(Item::factory()->make(['code' => 'new-sku', 'legacy_code' => 'NEW-SKU'])->distinctLegacyCode())->toBeNull();
});

test('item and assetlancar show pages display a distinct legacy code', function (string $routeName, ItemType $type) {
    $item = Item::factory()->create([
        'type' => $type,
        'code' => 'NEW-SKU-01',
        'legacy_code' => 'OLD-SKU-01',
    ]);

    $this->actingAs($this->user)
        ->get(route($routeName, $item))
        ->assertOk()
        ->assertSee('SKU Reference', false)
        ->assertSee('NEW-SKU-01', false)
        ->assertSee('Legacy Code', false)
        ->assertSee('data-testid="item-legacy-code"', false)
        ->assertSee('OLD-SKU-01', false);
})->with([
    'items' => ['items.show', ItemType::ITEM],
    'assetlancar' => ['assetlancar.show', ItemType::ASSET_LANCAR],
]);

test('item and assetlancar show pages hide legacy code when it is empty', function (string $routeName, ItemType $type) {
    $item = Item::factory()->create([
        'type' => $type,
        'code' => 'ONLY-CURRENT-SKU',
        'legacy_code' => null,
    ]);

    $this->actingAs($this->user)
        ->get(route($routeName, $item))
        ->assertOk()
        ->assertSee('ONLY-CURRENT-SKU', false)
        ->assertSee('SKU Reference', false)
        ->assertDontSee('data-testid="item-legacy-code"', false)
        ->assertSee('Legacy Code', false)
        ->assertSee('data-testid="edit-item-legacy-code"', false);
})->with([
    'items' => ['items.show', ItemType::ITEM],
    'assetlancar' => ['assetlancar.show', ItemType::ASSET_LANCAR],
]);

test('item and assetlancar show pages hide legacy code when it matches the current sku', function (string $routeName, ItemType $type) {
    $item = Item::factory()->create([
        'type' => $type,
        'code' => 'SAME-SKU-01',
        'legacy_code' => 'SAME-SKU-01',
    ]);

    $this->actingAs($this->user)
        ->get(route($routeName, $item))
        ->assertOk()
        ->assertSee('SAME-SKU-01', false)
        ->assertDontSee('data-testid="item-legacy-code"', false)
        ->assertSee('Legacy Code', false)
        ->assertSee('data-testid="edit-item-legacy-code"', false);
})->with([
    'items' => ['items.show', ItemType::ITEM],
    'assetlancar' => ['assetlancar.show', ItemType::ASSET_LANCAR],
]);

test('item and assetlancar show pages offer legacy code edit for editors', function (string $routeName, ItemType $type) {
    $item = Item::factory()->create([
        'type' => $type,
        'code' => 'NEW-SKU-EDIT',
        'legacy_code' => null,
    ]);

    $this->actingAs($this->user)
        ->get(route($routeName, $item))
        ->assertOk()
        ->assertSee('data-testid="edit-item-legacy-code"', false)
        ->assertSee('Legacy Code', false);
})->with([
    'items' => ['items.show', ItemType::ITEM],
    'assetlancar' => ['assetlancar.show', ItemType::ASSET_LANCAR],
]);

test('editors can update legacy code from item detail', function (string $routeName, string $updateRouteName, ItemType $type) {
    $item = Item::factory()->create([
        'type' => $type,
        'code' => 'NEW-SKU-RESTORE',
        'legacy_code' => null,
    ]);

    $this->actingAs($this->user)
        ->patch(route($updateRouteName, $item), ['legacy_code' => 'OLD-JUBELIO-SKU'])
        ->assertRedirect(route($routeName, $item))
        ->assertSessionHas('success');

    expect($item->fresh()->legacy_code)->toBe('OLD-JUBELIO-SKU');
})->with([
    'items' => ['items.show', 'items.update-legacy-code', ItemType::ITEM],
    'assetlancar' => ['assetlancar.show', 'assetlancar.update-legacy-code', ItemType::ASSET_LANCAR],
]);

test('editors can clear legacy code from item detail', function (string $updateRouteName, ItemType $type) {
    $item = Item::factory()->create([
        'type' => $type,
        'code' => 'CURRENT-SKU',
        'legacy_code' => 'OLD-SKU-TO-CLEAR',
    ]);

    $this->actingAs($this->user)
        ->patch(route($updateRouteName, $item), ['legacy_code' => ''])
        ->assertSessionHas('success');

    expect($item->fresh()->legacy_code)->toBeNull();
})->with([
    'items' => ['items.update-legacy-code', ItemType::ITEM],
    'assetlancar' => ['assetlancar.update-legacy-code', ItemType::ASSET_LANCAR],
]);

test('legacy code update requires edit permission', function (string $updateRouteName, ItemType $type) {
    $viewer = User::factory()->create();
    $item = Item::factory()->create([
        'type' => $type,
        'code' => 'LOCKED-SKU',
        'legacy_code' => 'OLD-SKU',
    ]);

    $this->actingAs($viewer)
        ->patch(route($updateRouteName, $item), ['legacy_code' => 'HACKED'])
        ->assertForbidden();

    expect($item->fresh()->legacy_code)->toBe('OLD-SKU');
})->with([
    'items' => ['items.update-legacy-code', ItemType::ITEM],
    'assetlancar' => ['assetlancar.update-legacy-code', ItemType::ASSET_LANCAR],
]);
