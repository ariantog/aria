<?php

use App\Enums\ItemType;
use App\Models\Item;
use App\Models\ItemGroup;
use App\Models\Tag;
use App\Services\ImageService;
use App\Services\InventoryService;
use App\Services\Items\ItemIdentityBuilder;
use App\Services\ItemService;
use App\Support\ItemProductTitle;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(Tests\TestCase::class, Illuminate\Foundation\Testing\RefreshDatabase::class);

beforeEach(function () {
    $this->itemService = new ItemService(
        app(ImageService::class),
        app(InventoryService::class),
        new ItemIdentityBuilder,
    );

    $this->typeTag = Tag::factory()->create(['type' => Tag::TYPE_TYPE, 'code' => 'AJD', 'name' => 'Jacket']);
    $this->sizeTag = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'S', 'name' => 'Small']);
    $this->warnaTag = Tag::factory()->create(['type' => Tag::TYPE_WARNA, 'code' => 'BLUE', 'name' => 'BLUE']);
    $this->jahitTag = Tag::factory()->create(['type' => Tag::TYPE_JAHIT, 'code' => 'J1', 'name' => 'Jahit1']);
});

test('it throws exception for invalid pcode', function () {
    $input = (object) [
        'pcode' => 'INVALID',
        'type' => ItemType::ITEM->value,
        'product_name' => 'Test Product',
    ];

    $this->itemService->create($input, [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);
})->throws(Exception::class);

test('it creates manufactured item without product name using pcode placeholder', function () {
    $input = (object) [
        'pcode' => 'CX93249-03',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
    ];

    $tags = [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ];

    expect($this->itemService->create($input, $tags))->toBeTrue();

    $this->assertDatabaseHas('item_group', [
        'name' => 'CX93249-03',
        'master' => 'CX93249-03',
        'variant' => '03',
    ]);

    $this->assertDatabaseHas('items', [
        'pcode' => 'CX93249-03',
        'code' => 'AJD-CX93249-03-S',
        'name' => 'AJD-CX93249 - BLUE - S',
    ]);
});

test('it renames group product name and syncs all item display names', function () {
    $mediumTag = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'M', 'name' => 'Medium']);

    $input = (object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
    ];

    $tags = [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id, $mediumTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ];

    $this->itemService->create($input, $tags);

    $group = ItemGroup::where('master', 'CX90233-23')->where('variant', '23')->firstOrFail();

    $this->itemService->renameGroupProductName($group, 'Slash Running Shirt');

    $this->assertDatabaseHas('item_group', ['id' => $group->id, 'name' => 'SLASH RUNNING SHIRT']);
    $this->assertDatabaseHas('items', ['code' => 'AJD-CX90233-23-S', 'name' => 'SLASH RUNNING SHIRT - BLUE - S']);
    $this->assertDatabaseHas('items', ['code' => 'AJD-CX90233-23-M', 'name' => 'SLASH RUNNING SHIRT - BLUE - M']);
});

test('relocateItemToCanonicalColorway moves C78 skus out of mixed CPJ colorway', function () {
    $cpjTag = Tag::factory()->create([
        'type' => Tag::TYPE_TYPE,
        'item_type' => ItemType::ITEM->value,
        'code' => 'CPJ',
        'name' => 'CPJ',
    ]);
    $c78Tag = Tag::factory()->create([
        'type' => Tag::TYPE_TYPE,
        'item_type' => ItemType::ITEM->value,
        'code' => 'C78',
        'name' => 'C78',
    ]);
    $sizeS = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'S', 'name' => 'S']);

    $mixedGroup = ItemGroup::factory()->create(['master' => 'CI00021', 'variant' => '01']);

    $c78 = Item::factory()->create([
        'group_id' => $mixedGroup->id,
        'pcode' => 'CI00021-01',
        'code' => 'C78CI0002101S',
    ]);
    $c78->tags()->sync([$c78Tag->id, $sizeS->id]);

    Item::factory()->create([
        'group_id' => $mixedGroup->id,
        'pcode' => 'CI00021-01',
        'code' => 'CPJCI0002101S',
    ])->tags()->sync([$cpjTag->id, $sizeS->id]);

    $target = $this->itemService->relocateItemToCanonicalColorway($c78->fresh(['tags', 'group']));

    expect($target->id)->not->toBe($mixedGroup->id)
        ->and($c78->fresh()->group_id)->toBe($target->id)
        ->and(app(ItemIdentityBuilder::class)->manufacturedTypeCodesInGroup($mixedGroup->fresh()))->toBe(['CPJ']);
});

test('apply parent group descriptions with reset clears colorway text', function () {
    $group = ItemGroup::factory()->create([
        'master' => 'CX90111',
        'variant' => '01',
        'description' => 'COLORWAY ONLY',
        'description2' => 'CW NB',
    ]);
    $item = Item::factory()->create([
        'group_id' => $group->id,
        'type' => ItemType::ITEM,
        'pcode' => 'CX90111-01',
        'description' => 'COLORWAY ONLY',
        'description2' => 'CW NB',
    ]);
    $parentKey = app(ItemIdentityBuilder::class)->itemParentKey($item->fresh(['group', 'tags']));

    $this->itemService->applyParentGroupDescriptions(
        $parentKey,
        'Shared parent copy',
        'Parent notes',
        [$group->id],
        resetColorwayDescriptionsToInherit: true,
    );

    $group->refresh();
    $item->refresh();

    expect($group->description)->toBe('COLORWAY ONLY')
        ->and($group->description2)->toBe('CW NB')
        ->and((string) $item->description)->toBe('')
        ->and(\App\Support\ItemCatalog::description($item))->toBe('SHARED PARENT COPY')
        ->and(\App\Support\ItemCatalog::description2($item))->toBe('PARENT NOTES');

    $this->assertDatabaseHas('item_parents', [
        'parent_key' => $parentKey,
        'description' => 'SHARED PARENT COPY',
        'description2' => 'PARENT NOTES',
    ]);
});

test('apply parent group product name with reset clears colorway titles and cascaded pricing', function () {
    $mediumTag = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'M', 'name' => 'Medium']);

    $input = (object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
        'product_name' => 'Colorway Title',
    ];

    $tags = [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id, $mediumTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ];

    $this->itemService->create($input, $tags);

    $group = ItemGroup::where('master', 'CX90233-23')->where('variant', '23')->firstOrFail();
    $parentKey = app(ItemIdentityBuilder::class)->itemParentKey(Item::where('group_id', $group->id)->first());

    Item::query()->where('group_id', $group->id)->update(['price' => 88000]);
    $group->update(['price' => 99000, 'name' => 'COLORWAY TITLE']);

    $this->itemService->applyParentGroupProductName(
        $parentKey,
        'Parent Running Shirt',
        [$group->id],
        resetColorwayTitlesToInherit: true,
    );

    $this->itemService->applyParentGroupPricing(
        $parentKey,
        [
            'price' => ['scope' => 'group', 'value' => 75000],
        ],
        cascadeOverrides: true,
    );

    $group->refresh();
    $small = Item::where('code', 'AJD-CX90233-23-S')->firstOrFail();

    expect($group->name)->toBe('CX90233-23')
        ->and((float) $group->price)->toBe(99000.0)
        ->and((float) $small->price)->toBe(0.0)
        ->and(\App\Support\ItemPricing::resolve($small, 'price'))->toBe(75000.0)
        ->and(\App\Support\ItemProductTitle::resolveBareTitle($small))->toBe('PARENT RUNNING SHIRT');

    $this->assertDatabaseHas('item_parents', [
        'parent_key' => $parentKey,
        'product_name' => 'PARENT RUNNING SHIRT',
        'price' => 75000,
    ]);
});

test('apply parent group product name with reset rebuilds items when parent cache was warmed', function () {
    $mediumTag = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'M', 'name' => 'Medium']);

    $input = (object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
        'product_name' => 'Colorway Title',
    ];

    $tags = [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id, $mediumTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ];

    $this->itemService->create($input, $tags);

    $group = ItemGroup::where('master', 'CX90233-23')->where('variant', '23')->firstOrFail();
    $parentKey = app(ItemIdentityBuilder::class)->itemParentKey(Item::where('group_id', $group->id)->first());

    ItemProductTitle::syncParentProductName($parentKey, 'OLD PARENT TITLE');
    ItemProductTitle::parentProductNameForKey($parentKey);

    $this->itemService->applyParentGroupProductName(
        $parentKey,
        'Fresh Parent Title',
        [$group->id],
        resetColorwayTitlesToInherit: true,
    );

    $small = Item::where('code', 'AJD-CX90233-23-S')->firstOrFail();

    expect($small->name)->toBe('FRESH PARENT TITLE - BLUE - S');
});

test('apply parent group product name without reset keeps colorway title', function () {
    $mediumTag = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'M', 'name' => 'Medium']);

    $input = (object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
        'product_name' => 'Colorway Title',
    ];

    $tags = [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id, $mediumTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ];

    $this->itemService->create($input, $tags);

    $group = ItemGroup::where('master', 'CX90233-23')->where('variant', '23')->firstOrFail();
    $parentKey = app(ItemIdentityBuilder::class)->itemParentKey(Item::where('group_id', $group->id)->first());

    $group->update(['name' => 'UNIQUE COLORWAY NAME']);

    $this->itemService->applyParentGroupProductName(
        $parentKey,
        'Parent Running Shirt',
        [$group->id],
        resetColorwayTitlesToInherit: false,
    );

    $group->refresh();
    $small = Item::where('code', 'AJD-CX90233-23-S')->firstOrFail();

    expect($group->name)->toBe('UNIQUE COLORWAY NAME')
        ->and(\App\Support\ItemProductTitle::resolveBareTitle($small))->toBe('UNIQUE COLORWAY NAME');
});

test('apply parent group pricing with zero does not clear colorway overrides', function () {
    $mediumTag = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'M', 'name' => 'Medium']);

    $input = (object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
    ];

    $tags = [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id, $mediumTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ];

    $this->itemService->create($input, $tags);

    $group = ItemGroup::where('master', 'CX90233-23')->where('variant', '23')->firstOrFail();
    $parentKey = app(ItemIdentityBuilder::class)->itemParentKey(Item::where('group_id', $group->id)->first());

    $group->update(['price' => 99000]);
    Item::query()->where('group_id', $group->id)->update(['price' => 88000]);

    $this->itemService->applyParentGroupPricing(
        $parentKey,
        ['price' => ['scope' => 'group', 'value' => 0]],
        cascadeOverrides: true,
    );

    $group->refresh();
    $small = Item::where('code', 'AJD-CX90233-23-S')->firstOrFail();

    expect((float) $group->price)->toBe(99000.0)
        ->and((float) $small->price)->toBe(88000.0);
});

test('apply parent group pricing without cascade keeps colorway column and resolve uses colorway', function () {
    $mediumTag = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'M', 'name' => 'Medium']);

    $input = (object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
    ];

    $tags = [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id, $mediumTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ];

    $this->itemService->create($input, $tags);

    $group = ItemGroup::where('master', 'CX90233-23')->where('variant', '23')->firstOrFail();
    $parentKey = app(ItemIdentityBuilder::class)->itemParentKey(Item::where('group_id', $group->id)->first());

    $group->update(['price' => 99000]);

    $this->itemService->applyParentGroupPricing(
        $parentKey,
        ['price' => ['scope' => 'group', 'value' => 75000]],
        cascadeOverrides: false,
    );

    $group->refresh();
    $small = Item::where('code', 'AJD-CX90233-23-S')->firstOrFail();

    expect((float) $group->price)->toBe(99000.0)
        ->and(\App\Support\ItemPricing::resolve($small, 'price'))->toBe(75000.0);

    $this->assertDatabaseHas('item_parents', [
        'parent_key' => $parentKey,
        'price' => 75000,
    ]);
});

test('it propagates product name change from item update to all sizes in group', function () {
    $mediumTag = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'M', 'name' => 'Medium']);

    $input = (object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
    ];

    $tags = [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id, $mediumTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ];

    $this->itemService->create($input, $tags);

    $item = Item::where('code', 'AJD-CX90233-23-S')->firstOrFail();

    $this->itemService->update($item->id, (object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'catalog_tab' => 'colorway',
        'product_name' => 'Slash Running Shirt',
        'price' => 100000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $this->assertDatabaseHas('items', ['code' => 'AJD-CX90233-23-S', 'name' => 'SLASH RUNNING SHIRT - BLUE - S']);
    $this->assertDatabaseHas('items', ['code' => 'AJD-CX90233-23-M', 'name' => 'SLASH RUNNING SHIRT - BLUE - M']);
});

test('it creates manufactured item with unified code and display name', function () {
    $input = (object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
        'description' => 'Test Item',
        'product_name' => 'Slash Running Shirt',
    ];

    $tags = [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ];

    expect($this->itemService->create($input, $tags))->toBeTrue();

    $this->assertDatabaseHas('item_group', [
        'name' => 'CX90233-23',
        'master' => 'CX90233-23',
        'variant' => '23',
    ]);

    $item = Item::where('code', 'AJD-CX90233-23-S')->firstOrFail();
    $parent = \App\Support\ItemPricing::ensureParentForItem($item->loadMissing(['group', 'tags']));

    expect(strtoupper(trim((string) $parent->product_name)))->toBe('SLASH RUNNING SHIRT');

    $this->assertDatabaseHas('items', [
        'pcode' => 'CX90233-23',
        'code' => 'AJD-CX90233-23-S',
        'name' => 'SLASH RUNNING SHIRT - BLUE - S',
    ]);
});

test('it saves image when provided', function () {
    Storage::fake('public');
    $file = UploadedFile::fake()->image('test.jpg');

    $input = (object) [
        'pcode' => 'CX90233-24',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
        'product_name' => 'Slash Running Shirt',
    ];

    $tags = [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ];

    $this->itemService->create($input, $tags, $file);

    expect(ItemGroup::where('master', 'CX90233-24')->where('variant', '24')->exists())->toBeTrue();
});

test('it creates asset lancar variants with cartesian color and size', function () {
    $pinkTag = Tag::factory()->create(['type' => Tag::TYPE_WARNA, 'code' => 'PINK', 'name' => 'PINK']);
    $mediumTag = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'M', 'name' => 'Medium']);
    $assetType = Tag::factory()->create([
        'type' => Tag::TYPE_TYPE,
        'item_type' => ItemType::ASSET_LANCAR->value,
        'code' => 'GLOVE',
        'name' => 'Glove',
    ]);

    $input = (object) [
        'pcode' => 'GLOVE-01',
        'type' => ItemType::ASSET_LANCAR->value,
        'product_name' => 'Boxing Gloves',
        'price' => 5000000,
        'cost' => 3000000,
    ];

    $tags = [
        'types' => [$assetType->id],
        'sizes' => [$this->sizeTag->id, $mediumTag->id],
        'warna' => [$this->warnaTag->id, $pinkTag->id],
        'jahit' => [],
    ];

    expect($this->itemService->create($input, $tags))->toBeTrue();

    $this->assertDatabaseHas('items', [
        'code' => 'GLOVE-01-BLUE-S',
        'name' => 'BOXING GLOVES - BLUE - S',
    ]);

    $this->assertDatabaseHas('items', [
        'code' => 'GLOVE-01-PINK-M',
        'name' => 'BOXING GLOVES - PINK - M',
    ]);

    expect(Item::where('code', 'like', 'GLOVE-01-%')->count())->toBe(4);
});

test('it applies per-sku overrides when creating asset lancar variants', function () {
    $pinkTag = Tag::factory()->create(['type' => Tag::TYPE_WARNA, 'code' => 'PINK', 'name' => 'PINK']);
    $mediumTag = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'M', 'name' => 'Medium']);
    $assetType = Tag::factory()->create([
        'type' => Tag::TYPE_TYPE,
        'item_type' => ItemType::ASSET_LANCAR->value,
        'code' => 'GLOVE',
        'name' => 'Glove',
    ]);

    $input = (object) [
        'pcode' => 'GLOVE-01',
        'type' => ItemType::ASSET_LANCAR->value,
        'product_name' => 'Boxing Gloves',
        'price' => 5000000,
        'cost' => 3000000,
        'description' => 'SHARED DESC',
        'description2' => 'SHARED NB',
        'reseller_price' => 4500000,
        'sku_overrides' => [
            'GLOVE-01-BLUE-S' => [
                'price' => 5100000,
                'cost' => 3100000,
                'reseller_price' => 4600000,
                'description' => 'BLUE S ONLY',
                'description2' => 'BLUE S NB',
            ],
            'GLOVE-01-PINK-M' => [
                'price' => 5200000,
            ],
        ],
    ];

    $tags = [
        'types' => [$assetType->id],
        'sizes' => [$this->sizeTag->id, $mediumTag->id],
        'warna' => [$this->warnaTag->id, $pinkTag->id],
        'jahit' => [],
    ];

    expect($this->itemService->create($input, $tags))->toBeTrue();

    $blueSmall = Item::where('code', 'GLOVE-01-BLUE-S')->first();
    $pinkMedium = Item::where('code', 'GLOVE-01-PINK-M')->first();
    $blueMedium = Item::where('code', 'GLOVE-01-BLUE-M')->first();

    expect((float) $blueSmall->price)->toBe(5100000.0)
        ->and((float) $blueSmall->cost)->toBe(3100000.0)
        ->and((float) $blueSmall->reseller_price)->toBe(4600000.0)
        ->and($blueSmall->description)->toBe('BLUE S ONLY')
        ->and($blueSmall->description2)->toBe('BLUE S NB')
        ->and((float) $pinkMedium->price)->toBe(5200000.0)
        ->and($pinkMedium->effectiveCost())->toBe(3000000.0)
        ->and(trim((string) ($pinkMedium->description ?? '')))->toBe('')
        ->and($blueMedium->effectivePrice())->toBe(5000000.0);
});

test('it rewrites asset lancar pcode prefix from the selected type tag on create', function () {
    $assetType = Tag::factory()->create([
        'type' => Tag::TYPE_TYPE,
        'item_type' => ItemType::ASSET_LANCAR->value,
        'code' => 'GLOVE',
        'name' => 'Glove',
    ]);

    $input = (object) [
        'pcode' => 'gloves-03',
        'type' => ItemType::ASSET_LANCAR->value,
        'product_name' => 'Boxing Gloves',
        'price' => 500000,
        'cost' => 300000,
    ];

    $this->itemService->create($input, [
        'types' => [$assetType->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [],
    ]);

    $this->assertDatabaseHas('items', [
        'code' => 'GLOVE-03-BLUE-S',
        'pcode' => 'GLOVE-03',
    ]);
});

test('it keeps three-segment asset pcodes when rewriting the type prefix on create', function () {
    $assetType = Tag::factory()->create([
        'type' => Tag::TYPE_TYPE,
        'item_type' => ItemType::ASSET_LANCAR->value,
        'code' => 'BAG',
        'name' => 'Bag',
    ]);

    $input = (object) [
        'pcode' => 'bag-16-03',
        'type' => ItemType::ASSET_LANCAR->value,
        'product_name' => 'Duffel Bag',
        'price' => 250000,
        'cost' => 150000,
    ];

    $this->itemService->create($input, [
        'types' => [$assetType->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [],
    ]);

    $this->assertDatabaseHas('items', [
        'code' => 'BAG-16-03-BLUE-S',
        'pcode' => 'BAG-16-03',
    ]);
});

test('it does not rewrite manufactured item pcode from the type tag on create', function () {
    $input = (object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'price' => 150000,
    ];

    $this->itemService->create($input, [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $this->assertDatabaseHas('items', [
        'code' => 'AJD-CX90233-23-S',
        'pcode' => 'CX90233-23',
    ]);
});

test('it rejects duplicate sku on create', function () {
    Item::factory()->create(['code' => 'AJD-CX90233-23-S']);

    $input = (object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'product_name' => 'Slash Running Shirt',
    ];

    $tags = [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ];

    $this->itemService->create($input, $tags);
})->throws(Exception::class, 'SKU already exists');

test('it preserves legacy_code when updating manufactured item to new sku format', function () {
    $item = Item::factory()->create([
        'type' => ItemType::ITEM,
        'code' => 'OLD-JUBELIO-SKU',
        'legacy_code' => 'OLD-JUBELIO-SKU',
        'pcode' => 'CX90233-23',
        'group_id' => null,
    ]);
    $item->tags()->sync([$this->typeTag->id, $this->sizeTag->id, $this->warnaTag->id]);

    $this->itemService->update($item->id, (object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'product_name' => 'Slash Running Shirt',
        'price' => 100000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => $this->warnaTag->id,
        'jahit' => [$this->jahitTag->id],
    ]);

    $item->refresh();

    expect($item->code)->toBe('AJD-CX90233-23-S')
        ->and($item->legacy_code)->toBe('OLD-JUBELIO-SKU');
});

test('it snapshots legacy_code from old code on first manufactured item identity update', function () {
    $item = Item::factory()->create([
        'type' => ItemType::ITEM,
        'code' => 'LEGACY-SKU-BEFORE-MIGRATION',
        'legacy_code' => null,
        'pcode' => 'CX90233-23',
        'group_id' => null,
    ]);
    $item->tags()->sync([$this->typeTag->id, $this->sizeTag->id, $this->warnaTag->id]);

    $this->itemService->update($item->id, (object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'product_name' => 'Slash Running Shirt',
        'price' => 100000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => $this->warnaTag->id,
        'jahit' => [$this->jahitTag->id],
    ]);

    $item->refresh();

    expect($item->code)->toBe('AJD-CX90233-23-S')
        ->and($item->legacy_code)->toBe('LEGACY-SKU-BEFORE-MIGRATION');
});

test('it snapshots legacy_code when updating asset lancar to a new sku', function () {
    $navyTag = Tag::factory()->create(['type' => Tag::TYPE_WARNA, 'code' => 'NAVY', 'name' => 'NAVY']);
    $assetType = Tag::factory()->create([
        'type' => Tag::TYPE_TYPE,
        'item_type' => ItemType::ASSET_LANCAR->value,
        'code' => 'GLOVE',
        'name' => 'Glove',
    ]);

    $item = Item::factory()->create([
        'type' => ItemType::ASSET_LANCAR,
        'group_id' => null,
        'code' => 'GLOVE-01-BLUE-S',
        'legacy_code' => null,
        'pcode' => 'GLOVE-01',
        'name' => 'BOXING GLOVES - BLUE - S',
        'price' => 500000,
        'cost' => 300000,
    ]);
    $item->tags()->sync([$assetType->id, $this->sizeTag->id, $this->warnaTag->id]);

    $this->itemService->update($item->id, (object) [
        'pcode' => 'GLOVE-01',
        'type' => ItemType::ASSET_LANCAR->value,
        'product_name' => 'Boxing Gloves',
        'price' => 500000,
        'cost' => 300000,
    ], [
        'types' => [$assetType->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => $navyTag->id,
    ]);

    $item->refresh();

    expect($item->code)->toBe('GLOVE-01-NAVY-S')
        ->and($item->legacy_code)->toBe('GLOVE-01-BLUE-S');
});

test('it does not overwrite an existing asset lancar legacy_code on edit', function () {
    $navyTag = Tag::factory()->create(['type' => Tag::TYPE_WARNA, 'code' => 'NAVY', 'name' => 'NAVY']);
    $assetType = Tag::factory()->create([
        'type' => Tag::TYPE_TYPE,
        'item_type' => ItemType::ASSET_LANCAR->value,
        'code' => 'GLOVE',
        'name' => 'Glove',
    ]);

    $item = Item::factory()->create([
        'type' => ItemType::ASSET_LANCAR,
        'group_id' => null,
        'code' => 'GLOVE-01-BLUE-S',
        'legacy_code' => 'OLD-GLOVE-JUBELIO',
        'pcode' => 'GLOVE-01',
        'name' => 'BOXING GLOVES - BLUE - S',
        'price' => 500000,
        'cost' => 300000,
    ]);
    $item->tags()->sync([$assetType->id, $this->sizeTag->id, $this->warnaTag->id]);

    $this->itemService->update($item->id, (object) [
        'pcode' => 'GLOVE-01',
        'type' => ItemType::ASSET_LANCAR->value,
        'product_name' => 'Boxing Gloves',
        'price' => 500000,
        'cost' => 300000,
    ], [
        'types' => [$assetType->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => $navyTag->id,
    ]);

    $item->refresh();

    expect($item->code)->toBe('GLOVE-01-NAVY-S')
        ->and($item->legacy_code)->toBe('OLD-GLOVE-JUBELIO');
});

test('it auto creates parent group when updating legacy asset lancar without group', function () {
    $item = Item::factory()->create([
        'type' => ItemType::ASSET_LANCAR,
        'group_id' => null,
        'code' => 'GLOVE-01-BLUE-S',
        'pcode' => 'GLOVE-01',
        'name' => 'BOXING GLOVES - BLUE - S',
        'price' => 500000,
        'cost' => 300000,
    ]);
    $item->tags()->sync([$this->sizeTag->id, $this->warnaTag->id]);

    $this->itemService->update($item->id, (object) [
        'pcode' => 'GLOVE-01',
        'type' => ItemType::ASSET_LANCAR->value,
        'price' => 550000,
        'cost' => 320000,
    ], [
        'sizes' => [$this->sizeTag->id],
        'warna' => $this->warnaTag->id,
    ]);

    $item->refresh();

    expect($item->group_id)->not->toBeNull();
    $this->assertDatabaseHas('item_group', [
        'id' => $item->group_id,
        'master' => 'GLOVE-01',
        'variant' => 'BLUE',
        'name' => 'BOXING GLOVES',
    ]);
    expect($item->code)->toBe('GLOVE-01-BLUE-S')
        ->and($item->price)->toBe('550000.00');
});

test('it loads the product name from an existing pcode when the form leaves it blank', function () {
    $assetType = Tag::factory()->create([
        'type' => Tag::TYPE_TYPE,
        'item_type' => ItemType::ASSET_LANCAR->value,
        'code' => 'ELBOW',
        'name' => 'Elbow',
    ]);
    $blackWhite = Tag::factory()->create(['type' => Tag::TYPE_WARNA, 'code' => 'NAVY', 'name' => 'NAVY']);

    $existing = Item::factory()->create([
        'type' => ItemType::ASSET_LANCAR,
        'pcode' => 'ELBOWSUPPORT-02',
        'code' => 'ELBOWSUPPORT-02-BLACKWHITE',
        'name' => 'ELBOW STRAP - BLACKWHITE',
        'group_id' => ItemGroup::factory()->create([
            'master' => 'ELBOWSUPPORT-02',
            'variant' => 'BLACKWHITE',
            'name' => 'ELBOW STRAP - BLACKWHITE (ELBOWSUPPORT-02)',
        ])->id,
    ]);

    expect($this->itemService->productNameForPcode(ItemType::ASSET_LANCAR, 'ELBOWSUPPORT-02'))
        ->toBe('ELBOW STRAP');

    $this->itemService->create((object) [
        'pcode' => 'ELBOWSUPPORT-02',
        'type' => ItemType::ASSET_LANCAR->value,
        'product_name' => '',
        'price' => 100000,
        'cost' => 50000,
    ], [
        'types' => [$assetType->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$blackWhite->id],
    ]);

    $this->assertDatabaseHas('items', [
        'code' => 'ELBOWSUPPORT-02-NAVY-S',
        'name' => 'ELBOW STRAP - NAVY - S',
    ]);

    expect($existing->fresh()->name)->toBe('ELBOW STRAP - BLACKWHITE');
});

test('it loads manufactured product name from sibling colorways under the same production master', function () {
    $clnType = Tag::factory()->create([
        'type' => Tag::TYPE_TYPE,
        'item_type' => ItemType::ITEM->value,
        'code' => 'CLN',
        'name' => 'Clean',
    ]);

    $existingGroup = ItemGroup::factory()->create([
        'master' => 'CX00122-03',
        'variant' => '03',
        'name' => 'RUNNING SHIRT',
        'description' => 'Shared running shirt copy',
    ]);

    Item::factory()->create([
        'type' => ItemType::ITEM,
        'group_id' => $existingGroup->id,
        'pcode' => 'CX00122-03',
        'code' => 'CLN-CX00122-03-S',
        'name' => 'RUNNING SHIRT - S',
    ])->tags()->sync([$clnType->id, $this->sizeTag->id, $this->warnaTag->id]);

    expect($this->itemService->catalogHintsForPcode(ItemType::ITEM, 'CX00122-35', 'CLN'))
        ->toMatchArray([
            'product_name' => 'RUNNING SHIRT',
            'description' => 'Shared running shirt copy',
        ]);
});

test('it loads manufactured parent title across type tags when the scoped lookup misses', function () {
    $ajdType = Tag::factory()->create([
        'type' => Tag::TYPE_TYPE,
        'item_type' => ItemType::ITEM->value,
        'code' => 'AJD',
        'name' => 'Jacket',
    ]);
    $clnType = Tag::factory()->create([
        'type' => Tag::TYPE_TYPE,
        'item_type' => ItemType::ITEM->value,
        'code' => 'CLN',
        'name' => 'Clean',
    ]);

    $existingGroup = ItemGroup::factory()->create([
        'master' => 'CX00122-03',
        'variant' => '03',
        'name' => 'ESSENTIAL SHORTS',
    ]);

    Item::factory()->create([
        'type' => ItemType::ITEM,
        'group_id' => $existingGroup->id,
        'pcode' => 'CX00122-03',
        'code' => 'AJD-CX00122-03-S',
        'name' => 'ESSENTIAL SHORTS - BLUE - S',
    ])->tags()->sync([$ajdType->id, $this->sizeTag->id, $this->warnaTag->id]);

    expect($this->itemService->catalogHintsForPcode(ItemType::ITEM, 'CX00122-33', 'CLN'))
        ->toMatchArray([
            'product_name' => 'ESSENTIAL SHORTS',
        ]);
});

test('it replaces parent-master placeholder when slash pcode is normalized to hyphen', function () {
    $legacyGroup = ItemGroup::factory()->create([
        'master' => 'CX00122/03',
        'variant' => '03',
        'name' => 'CX00122',
    ]);

    $legacyItem = Item::factory()->create([
        'type' => ItemType::ITEM,
        'group_id' => $legacyGroup->id,
        'pcode' => 'CX00122/03',
        'code' => 'AJD-CX00122-03-S',
        'name' => 'CX00122 - S',
    ]);
    $legacyItem->tags()->sync([$this->typeTag->id, $this->sizeTag->id, $this->warnaTag->id]);

    $titledGroup = ItemGroup::factory()->create([
        'master' => 'CX00122-04',
        'variant' => '04',
        'name' => 'ESSENTIAL SHORTS',
    ]);

    Item::factory()->create([
        'type' => ItemType::ITEM,
        'group_id' => $titledGroup->id,
        'pcode' => 'CX00122-04',
        'code' => 'AJD-CX00122-04-S',
        'name' => 'ESSENTIAL SHORTS - BLUE - S',
    ])->tags()->sync([$this->typeTag->id, $this->sizeTag->id, $this->warnaTag->id]);

    expect($this->itemService->productNameIsPcodePlaceholder(ItemType::ITEM, 'CX00122', 'CX00122-33', $legacyItem))
        ->toBeTrue()
        ->and($this->itemService->catalogHintsForPcode(ItemType::ITEM, 'CX00122-33'))
        ->toMatchArray([
            'product_name' => 'ESSENTIAL SHORTS',
        ]);
});

test('it loads manufactured parent title from legacy parent-only group master', function () {
    $legacyGroup = ItemGroup::factory()->create([
        'master' => 'CX00122',
        'variant' => '',
        'name' => 'ESSENTIAL SHORTS',
    ]);

    Item::factory()->create([
        'type' => ItemType::ITEM,
        'group_id' => $legacyGroup->id,
        'pcode' => 'CX00122/03',
        'code' => 'AJD-CX00122-03-S',
        'name' => 'ESSENTIAL SHORTS - BLUE - S',
    ])->tags()->sync([$this->typeTag->id, $this->sizeTag->id, $this->warnaTag->id]);

    expect($this->itemService->catalogHintsForPcode(ItemType::ITEM, 'CX00122-33'))
        ->toMatchArray([
            'product_name' => 'ESSENTIAL SHORTS',
        ]);
});

test('it does not append color twice when the submitted name is a unique stored group name', function () {
    $assetType = Tag::factory()->create([
        'type' => Tag::TYPE_TYPE,
        'item_type' => ItemType::ASSET_LANCAR->value,
        'code' => 'ELBOW',
        'name' => 'Elbow',
    ]);
    $blackWhite = Tag::factory()->create(['type' => Tag::TYPE_WARNA, 'code' => 'BLACKWHITE', 'name' => 'BLACKWHITE']);
    $allSize = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'AS', 'name' => 'All Size']);

    $group = ItemGroup::factory()->create([
        'master' => 'ELBOWSUPPORT-02',
        'variant' => 'BLACKWHITE',
        'name' => 'ELBOW STRAP - BLACKWHITE (ELBOWSUPPORT-02)',
    ]);

    $item = Item::factory()->create([
        'type' => ItemType::ASSET_LANCAR,
        'group_id' => $group->id,
        'pcode' => 'ELBOWSUPPORT-02',
        'code' => 'ELBOWSUPPORT-02-BLACKWHITE',
        'name' => 'ELBOW STRAP - BLACKWHITE',
        'cost' => 50000,
    ]);
    $item->tags()->sync([$assetType->id, $blackWhite->id, $allSize->id]);

    $this->itemService->update($item->id, (object) [
        'pcode' => 'ELBOWSUPPORT-02',
        'type' => ItemType::ASSET_LANCAR->value,
        'product_name' => 'ELBOW STRAP - BLACKWHITE (ELBOWSUPPORT-02)',
        'price' => 100000,
        'cost' => 50000,
    ], [
        'types' => [$assetType->id],
        'sizes' => [$allSize->id],
        'warna' => $blackWhite->id,
    ]);

    $item->refresh();

    expect($item->name)->toBe('ELBOW STRAP - BLACKWHITE')
        ->and($item->name)->not->toBe('ELBOW STRAP - BLACKWHITE (ELBOWSUPPORT-02) - BLACKWHITE');
});

test('it stores brand and genre on the parent and mirrors them on each size', function () {
    $mediumTag = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'M', 'name' => 'Medium']);

    $this->itemService->create((object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
        'description' => 'Mikro motif navy',
        'description2' => 'Group nb',
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id, $mediumTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $group = ItemGroup::where('master', 'CX90233-23')->where('variant', '23')->firstOrFail();

    $small = Item::where('code', 'AJD-CX90233-23-S')->firstOrFail();

    expect($group->name)->toBe('CX90233-23')
        ->and($small->catalogBrand())->toBe(\App\Enums\ItemBrand::CX9)
        ->and($small->catalogGenre())->toBe($this->typeTag->id)
        ->and($small->catalogDescription())->toBe('MIKRO MOTIF NAVY')
        ->and($small->catalogDescription2())->toBe('GROUP NB');

    $this->assertDatabaseHas('items', [
        'code' => 'AJD-CX90233-23-S',
        'pcode' => 'CX90233-23',
        'brand' => \App\Enums\ItemBrand::CX9->value,
        'genre' => $this->typeTag->id,
        'price' => 0,
    ]);
    $this->assertDatabaseHas('items', [
        'code' => 'AJD-CX90233-23-M',
        'pcode' => 'CX90233-23',
        'brand' => \App\Enums\ItemBrand::CX9->value,
        'genre' => $this->typeTag->id,
        'price' => 0,
    ]);

    $medium = Item::where('code', 'AJD-CX90233-23-M')->firstOrFail();

    $parentKey = app(\App\Services\Items\ItemIdentityBuilder::class)->itemParentKey($small);

    expect($small->effectivePrice())->toBe(100000.0)
        ->and($medium->effectivePrice())->toBe(100000.0)
        ->and((float) $group->price)->toBe(0.0);

    $this->assertDatabaseHas('item_parents', [
        'parent_key' => $parentKey,
        'price' => 100000,
    ]);
});

test('it syncs shared colorway attributes to every size when one item is edited', function () {
    $mediumTag = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'M', 'name' => 'Medium']);

    $this->itemService->create((object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
        'description' => 'Old desc',
        'description2' => 'Old nb',
        'restock_urgent_threshold' => 4,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id, $mediumTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $small = Item::where('code', 'AJD-CX90233-23-S')->firstOrFail();
    $medium = Item::where('code', 'AJD-CX90233-23-M')->firstOrFail();
    $medium->forceFill(['restock_urgent_threshold' => 9, 'cost' => 25000])->save();

    $this->itemService->update($small->id, (object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'catalog_tab' => 'colorway',
        'price' => 175000,
        'description' => 'Mikro motif camo hijau',
        'description2' => 'Updated nb',
        'restock_urgent_threshold' => 12,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $small->refresh();
    $medium->refresh();
    $group = $small->group()->firstOrFail();

    expect($small->catalogDescription())->toBe('MIKRO MOTIF CAMO HIJAU')
        ->and($small->catalogDescription2())->toBe('UPDATED NB')
        ->and($small->catalogBrand())->toBe(\App\Enums\ItemBrand::CX9)
        ->and($small->catalogGenre())->toBe($this->typeTag->id)
        ->and((float) $small->price)->toBe(175000.0)
        ->and($medium->effectivePrice())->toBe(100000.0)
        ->and((float) $medium->price)->toBe(0.0)
        ->and((string) $small->description)->toBe('')
        ->and((string) $medium->description)->toBe('')
        ->and($medium->catalogDescription())->toBe('MIKRO MOTIF CAMO HIJAU')
        ->and($small->restock_urgent_threshold)->toBe(12)
        ->and($medium->restock_urgent_threshold)->toBe(9)
        ->and((float) $medium->cost)->toBe(25000.0)
        ->and($small->name)->toBe('AJD-CX90233 - BLUE - S')
        ->and($medium->name)->toBe('AJD-CX90233 - BLUE - M');
});

test('it moves every size to the new pcode and clears group.name when product name is empty', function () {
    $mediumTag = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'M', 'name' => 'Medium']);

    $this->itemService->create((object) [
        'pcode' => 'CX00122-04',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id, $mediumTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $small = Item::where('code', 'AJD-CX00122-04-S')->firstOrFail();
    $medium = Item::where('code', 'AJD-CX00122-04-M')->firstOrFail();
    $group = $small->group;

    $this->itemService->updateColorway($group, (object) [
        'pcode' => 'CX00122-05',
        'product_name' => '',
    ], [
        ['id' => $small->id],
        ['id' => $medium->id],
    ]);

    $this->assertDatabaseHas('item_group', [
        'master' => 'CX00122-05',
        'variant' => '05',
        'name' => '',
    ]);
    $this->assertDatabaseHas('items', [
        'code' => 'AJD-CX00122-05-S',
        'pcode' => 'CX00122-05',
        'name' => 'AJD-CX00122 - BLUE - S',
    ]);
    $this->assertDatabaseHas('items', [
        'code' => 'AJD-CX00122-05-M',
        'pcode' => 'CX00122-05',
        'name' => 'AJD-CX00122 - BLUE - M',
    ]);
});

test('saving slash leftover pcode as hyphen keeps every size on the parent group page', function () {
    $mediumTag = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'M', 'name' => 'Medium']);
    $group = ItemGroup::factory()->create([
        'master' => 'CX00122/03',
        'variant' => '',
        'name' => 'CX00122/03',
        'description' => 'MIKRO MOTIF CAMO HIJAU',
    ]);

    $small = Item::factory()->create([
        'type' => ItemType::ITEM,
        'group_id' => $group->id,
        'pcode' => 'CX00122/03',
        'code' => 'AJDCX0012203S',
        'name' => 'CX00122/03 S',
        'price' => 100000,
    ]);
    $medium = Item::factory()->create([
        'type' => ItemType::ITEM,
        'group_id' => $group->id,
        'pcode' => 'CX00122/03',
        'code' => 'AJDCX0012203M',
        'name' => 'CX00122/03 M',
        'price' => 100000,
    ]);
    $small->tags()->sync([$this->typeTag->id, $this->warnaTag->id, $this->sizeTag->id, $this->jahitTag->id]);
    $medium->tags()->sync([$this->typeTag->id, $this->warnaTag->id, $mediumTag->id, $this->jahitTag->id]);

    $hierarchy = app(\App\Services\Items\ItemGroupHierarchyService::class);
    $builder = app(\App\Services\Items\ItemIdentityBuilder::class);
    $oldKey = $builder->itemParentKey($small->fresh(['group', 'tags']));

    $this->itemService->update($small->id, (object) [
        'pcode' => 'CX00122-03',
        'type' => ItemType::ITEM->value,
        'product_name' => 'CX00122/03',
        'price' => 100000,
        'description' => 'Mikro motif camo hijau',
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $small->refresh()->load(['group', 'tags']);
    $medium->refresh()->load(['group', 'tags']);
    $group->refresh();

    expect($group->id)->toBe($small->group_id)
        ->and($medium->group_id)->toBe($group->id)
        ->and($group->master)->toBe('CX00122-03')
        ->and($group->variant)->toBe('03')
        ->and($small->pcode)->toBe('CX00122-03')
        ->and($medium->pcode)->toBe('CX00122-03');

    $newKey = $builder->itemParentKey($small);
    $oldDetail = $hierarchy->parentDetail($oldKey, fetchJubelio: false);
    $newDetail = $hierarchy->parentDetail($newKey, fetchJubelio: false);
    $canonicalDetail = $hierarchy->parentDetail('1:AJD:CX00122', fetchJubelio: false);
    $slashDetail = $hierarchy->parentDetail('1:AJD:CX00122/03', fetchJubelio: false);

    expect($newKey)->toBe('1:AJD:CX00122')
        ->and($oldDetail)->not->toBeNull()
        ->and($newDetail)->not->toBeNull()
        ->and($canonicalDetail)->not->toBeNull()
        ->and($slashDetail)->not->toBeNull()
        ->and(collect($canonicalDetail['colors'])->pluck('group_id'))->toContain($group->id)
        ->and(collect($canonicalDetail['colors'][0]['size_rows'])->pluck('item_id')->all())
        ->toContain($small->id, $medium->id);
});

test('it keeps a custom group title when product name is not the pcode', function () {
    $mediumTag = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'M', 'name' => 'Medium']);

    $this->itemService->create((object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id, $mediumTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $small = Item::where('code', 'AJD-CX90233-23-S')->firstOrFail();

    $this->itemService->update($small->id, (object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'catalog_tab' => 'colorway',
        'product_name' => 'Slash Running Shirt',
        'price' => 120000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $this->assertDatabaseHas('item_group', ['name' => 'SLASH RUNNING SHIRT', 'master' => 'CX90233-23', 'variant' => '23']);
    $this->assertDatabaseHas('items', ['code' => 'AJD-CX90233-23-S', 'name' => 'SLASH RUNNING SHIRT - BLUE - S', 'price' => 120000]);

    $medium = Item::where('code', 'AJD-CX90233-23-M')->firstOrFail();

    expect($medium->name)->toBe('SLASH RUNNING SHIRT - BLUE - M')
        ->and($medium->effectivePrice())->toBe(100000.0)
        ->and((float) $medium->price)->toBe(0.0);
});

test('catalog hints stored colorway only omits parent title when group inherits', function () {
    $this->itemService->create((object) [
        'pcode' => 'CX93249-03',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $item = Item::where('code', 'AJD-CX93249-03-S')->firstOrFail();
    $parentKey = app(\App\Services\Items\ItemIdentityBuilder::class)->itemParentKey($item);
    ItemProductTitle::syncParentProductName($parentKey, 'PARENT RUNNING SHIRT');

    $groupIds = [$item->group_id];
    $this->itemService->applyParentGroupProductName(
        $parentKey,
        'PARENT RUNNING SHIRT',
        $groupIds,
        resetColorwayTitlesToInherit: true,
    );

    $item->refresh();
    $item->load('group');

    expect($item->name)->toContain('PARENT RUNNING SHIRT')
        ->and($this->itemService->catalogHintsForPcode(ItemType::ITEM, 'CX93249-03', null, true))
        ->toMatchArray(['product_name' => null]);
});

test('item update keeps warna label in manufactured display name', function () {
    $mintTag = Tag::factory()->create(['type' => Tag::TYPE_WARNA, 'code' => 'MINT', 'name' => 'MINT']);

    $this->itemService->create((object) [
        'pcode' => 'CI00062-13',
        'type' => ItemType::ITEM->value,
        'product_name' => 'LENNOX RUNNING T-SHIRT',
        'price' => 100000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$mintTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $item = Item::where('code', 'AJD-CI00062-13-S')->firstOrFail();

    $this->itemService->update($item->id, (object) [
        'pcode' => 'CI00062-13',
        'type' => ItemType::ITEM->value,
        'catalog_tab' => 'size',
        'restock_urgent_threshold' => 5,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$mintTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    expect($item->fresh()->name)->toBe('LENNOX RUNNING T-SHIRT - MINT - S');
});

test('item update on colorway tab with empty product name clears title to inherit parent', function () {
    $this->itemService->create((object) [
        'pcode' => 'CX93249-03',
        'type' => ItemType::ITEM->value,
        'product_name' => 'Colorway Override',
        'price' => 100000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $item = Item::where('code', 'AJD-CX93249-03-S')->firstOrFail();
    $parentKey = app(\App\Services\Items\ItemIdentityBuilder::class)->itemParentKey($item);
    \App\Support\ItemProductTitle::syncParentProductName($parentKey, 'PARENT RUNNING SHIRT');

    $this->itemService->update($item->id, (object) [
        'pcode' => 'CX93249-03',
        'type' => ItemType::ITEM->value,
        'catalog_tab' => 'colorway',
        'product_name' => '',
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $item->refresh();
    $item->load('group');

    expect($item->group->name)->toBe('')
        ->and(\App\Support\ItemProductTitle::resolveBareTitle($item->fresh(['group', 'tags'])))->toBe('PARENT RUNNING SHIRT');
});

test('item update from sku catalog tab preserves colorway title and ignores stale product_name', function () {
    $this->itemService->create((object) [
        'pcode' => 'CX93249-03',
        'type' => ItemType::ITEM->value,
        'product_name' => 'Essential Shorts',
        'price' => 100000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $item = Item::where('code', 'AJD-CX93249-03-S')->firstOrFail();
    $parentKey = app(\App\Services\Items\ItemIdentityBuilder::class)->itemParentKey($item);
    \App\Support\ItemProductTitle::syncParentProductName($parentKey, 'PARENT SHIRT');

    $this->itemService->update($item->id, (object) [
        'pcode' => 'CX93249-03',
        'type' => ItemType::ITEM->value,
        'catalog_tab' => 'size',
        'product_name' => 'PARENT SHIRT',
        'restock_urgent_threshold' => 5,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $this->assertDatabaseHas('item_group', [
        'master' => 'CX93249-03',
        'variant' => '03',
        'name' => 'CX93249-03',
    ]);
});

test('rename group product name does not overwrite parent group product name', function () {
    $redTag = Tag::factory()->create(['type' => Tag::TYPE_WARNA, 'code' => 'RED', 'name' => 'RED']);

    $this->itemService->create((object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'product_name' => 'Colorway Red',
        'price' => 100000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $this->itemService->create((object) [
        'pcode' => 'CX90233-24',
        'type' => ItemType::ITEM->value,
        'product_name' => 'Colorway Blue',
        'price' => 100000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$redTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $groupRed = ItemGroup::where('master', 'CX90233-23')->firstOrFail();
    $sample = $groupRed->items()->firstOrFail();
    $parentKey = app(\App\Services\Items\ItemIdentityBuilder::class)->itemParentKey($sample);
    \App\Support\ItemProductTitle::syncParentProductName($parentKey, 'SHARED PARENT');

    $this->itemService->renameGroupProductName($groupRed, 'Only Red Title');

    expect(\App\Support\ItemProductTitle::parentProductNameForKey($parentKey))->toBe('SHARED PARENT');
});

test('it updates group name from pcode placeholder when product_name is set on edit', function () {
    $this->itemService->create((object) [
        'pcode' => 'CX93249-03',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $item = Item::where('code', 'AJD-CX93249-03-S')->firstOrFail();

    $this->itemService->update($item->id, (object) [
        'pcode' => 'CX93249-03',
        'type' => ItemType::ITEM->value,
        'catalog_tab' => 'colorway',
        'product_name' => 'Essential Shorts',
        'price' => 100000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $this->assertDatabaseHas('item_group', [
        'master' => 'CX93249-03',
        'variant' => '03',
        'name' => 'ESSENTIAL SHORTS',
    ]);
    $this->assertDatabaseHas('items', [
        'code' => 'AJD-CX93249-03-S',
        'name' => 'ESSENTIAL SHORTS - BLUE - S',
    ]);
});

test('two manufactured colorways can share the same product title without a suffix', function () {
    $redTag = Tag::factory()->create(['type' => Tag::TYPE_WARNA, 'code' => 'RED', 'name' => 'RED']);

    $this->itemService->create((object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'product_name' => 'Essential Shorts',
        'price' => 100000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $this->itemService->create((object) [
        'pcode' => 'CX90233-24',
        'type' => ItemType::ITEM->value,
        'product_name' => 'Essential Shorts',
        'price' => 100000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$redTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $item = Item::where('code', 'AJD-CX90233-23-S')->firstOrFail();
    $parent = \App\Support\ItemPricing::ensureParentForItem($item->loadMissing(['group', 'tags']));

    expect(strtoupper(trim((string) $parent->product_name)))->toBe('ESSENTIAL SHORTS');

    $this->assertDatabaseHas('item_group', [
        'master' => 'CX90233-23',
        'variant' => '23',
        'name' => 'CX90233-23',
    ]);
    $this->assertDatabaseHas('item_group', [
        'master' => 'CX90233-24',
        'variant' => '24',
        'name' => 'CX90233-24',
    ]);
});

test('it skips sibling identity rewrite when the target sku already exists elsewhere', function () {
    $assetType = Tag::factory()->create([
        'type' => Tag::TYPE_TYPE,
        'item_type' => ItemType::ASSET_LANCAR->value,
        'code' => 'FABRICBAND',
        'name' => 'Fabric Band',
    ]);
    $mintTag = Tag::factory()->create(['type' => Tag::TYPE_WARNA, 'code' => 'MINT', 'name' => 'MINT']);
    $lightTag = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'LIGHT', 'name' => 'Light']);
    $mediumTag = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'MEDIUM', 'name' => 'Medium']);

    $legacyGroup = ItemGroup::factory()->create([
        'master' => 'FABRICBAND-03-09',
        'variant' => '',
        'name' => 'FABRIC BAND - 09',
    ]);

    $light = Item::factory()->create([
        'type' => ItemType::ASSET_LANCAR,
        'code' => 'FABRICBAND-03-09-LIGHT',
        'pcode' => 'FABRICBAND-03-09',
        'group_id' => $legacyGroup->id,
        'name' => 'FABRIC BAND - 09 - LIGHT',
    ]);
    $light->tags()->sync([$assetType->id, $mintTag->id, $lightTag->id]);

    $legacyMedium = Item::factory()->create([
        'type' => ItemType::ASSET_LANCAR,
        'code' => 'FABRICBAND-03-09-MEDIUM',
        'pcode' => 'FABRICBAND-03-09',
        'group_id' => $legacyGroup->id,
        'name' => 'FABRIC BAND - 09 - MEDIUM',
    ]);
    $legacyMedium->tags()->sync([$assetType->id, $mediumTag->id]);

    $canonicalGroup = ItemGroup::factory()->create([
        'master' => 'FABRICBAND-03',
        'variant' => 'MINT',
        'name' => 'FABRIC BAND',
    ]);

    $canonicalMedium = Item::factory()->create([
        'type' => ItemType::ASSET_LANCAR,
        'code' => 'FABRICBAND-03-MINT-MEDIUM',
        'pcode' => 'FABRICBAND-03',
        'group_id' => $canonicalGroup->id,
        'name' => 'FABRIC BAND - MINT - MEDIUM',
    ]);
    $canonicalMedium->tags()->sync([$assetType->id, $mintTag->id, $mediumTag->id]);

    $this->itemService->updateColorway($legacyGroup, (object) [
        'pcode' => 'FABRICBAND-03',
        'product_name' => 'Fabric Band',
    ], [
        ['id' => $light->id, 'price' => 49000, 'cost' => 8189],
    ]);

    $light->refresh();
    $legacyMedium->refresh();

    expect($light->code)->toBe('FABRICBAND-03-MINT-LIGHT')
        ->and($light->name)->toBe('FABRIC BAND - MINT - LIGHT')
        ->and($legacyMedium->code)->toBe('FABRICBAND-03-09-MEDIUM')
        ->and(Item::where('code', 'FABRICBAND-03-MINT-MEDIUM')->count())->toBe(1);
});

test('it does not copy asset cost or price onto sibling sizes when one sku is edited', function () {
    $mediumTag = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'M', 'name' => 'Medium']);
    $assetType = Tag::factory()->create([
        'type' => Tag::TYPE_TYPE,
        'item_type' => ItemType::ASSET_LANCAR->value,
        'code' => 'GLOVE',
        'name' => 'Glove',
    ]);

    $this->itemService->create((object) [
        'pcode' => 'GLOVE-01',
        'type' => ItemType::ASSET_LANCAR->value,
        'product_name' => 'Boxing Gloves',
        'price' => 500000,
        'cost' => 300000,
    ], [
        'types' => [$assetType->id],
        'sizes' => [$this->sizeTag->id, $mediumTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [],
    ]);

    $small = Item::where('code', 'GLOVE-01-BLUE-S')->firstOrFail();
    $medium = Item::where('code', 'GLOVE-01-BLUE-M')->firstOrFail();
    $medium->forceFill(['cost' => 310000])->save();

    $this->itemService->update($small->id, (object) [
        'pcode' => 'GLOVE-01',
        'type' => ItemType::ASSET_LANCAR->value,
        'product_name' => 'Boxing Gloves',
        'price' => 550000,
        'cost' => 305000,
    ], [
        'types' => [$assetType->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => $this->warnaTag->id,
    ]);

    $small->refresh();
    $medium->refresh();

    expect((float) $small->price)->toBe(550000.0)
        ->and($medium->effectivePrice())->toBe(500000.0)
        ->and((float) $medium->price)->toBe(0.0)
        ->and((float) $small->cost)->toBe(305000.0)
        ->and((float) $medium->cost)->toBe(310000.0)
        ->and($small->name)->toBe('BOXING GLOVES - BLUE - S')
        ->and($medium->name)->toBe('BOXING GLOVES - BLUE - M');
});
