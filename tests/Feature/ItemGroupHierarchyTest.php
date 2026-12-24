<?php

use App\Enums\ItemType;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\ItemGroup;
use App\Models\ItemParent;
use App\Models\ItemParentPrice;
use App\Support\ItemPricing;
use App\Models\Tag;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Items\ItemGroupHierarchyService;
use App\Services\Items\ItemIdentityBuilder;
use App\Support\ItemImageResolver;
use App\Support\ItemProductTitle;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->builder = app(ItemIdentityBuilder::class);
    $this->hierarchy = app(ItemGroupHierarchyService::class);

    $this->typeTag = Tag::factory()->create([
        'type' => Tag::TYPE_TYPE,
        'item_type' => ItemType::ITEM->value,
        'code' => 'AJD',
        'name' => 'Jacket',
    ]);

    $this->sizeS = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'S', 'name' => 'S']);
    $this->sizeM = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'M', 'name' => 'M']);
    $this->pinkTag = Tag::factory()->create(['type' => Tag::TYPE_WARNA, 'code' => 'PINK', 'name' => 'PINK']);
    $this->blackTag = Tag::factory()->create(['type' => Tag::TYPE_WARNA, 'code' => 'BLACK', 'name' => 'BLACK']);
});

it('lists parent groups by type and master pcode', function () {
    $pinkGroup = ItemGroup::factory()->create(['master' => 'CX93024', 'variant' => '05', 'name' => 'RUNNING SHIRT']);
    $blackGroup = ItemGroup::factory()->create(['master' => 'CX93024', 'variant' => '06', 'name' => 'RUNNING SHIRT']);

    $pinkS = Item::factory()->create([
        'group_id' => $pinkGroup->id,
        'type' => ItemType::ITEM,
        'pcode' => 'CX93024-05',
        'code' => 'AJD-CX93024-05-S',
    ]);
    $pinkS->tags()->attach([$this->typeTag->id, $this->pinkTag->id, $this->sizeS->id]);

    $blackM = Item::factory()->create([
        'group_id' => $blackGroup->id,
        'type' => ItemType::ITEM,
        'pcode' => 'CX93024-06',
        'code' => 'AJD-CX93024-06-M',
    ]);
    $blackM->tags()->attach([$this->typeTag->id, $this->blackTag->id, $this->sizeM->id]);

    $parents = $this->hierarchy->paginateParents([], 50);

    expect($parents->total())->toBe(1);
    expect($parents->first()['label'])->toBe('AJD CX93024');
});

it('paginates parent groups without breaking the count query', function () {
    foreach (['05', '06'] as $suffix) {
        $group = ItemGroup::factory()->create([
            'master' => 'CX94001-'.$suffix,
            'variant' => $suffix,
            'name' => 'PAGINATED SHIRT',
        ]);

        $item = Item::factory()->create([
            'group_id' => $group->id,
            'type' => ItemType::ITEM,
            'pcode' => 'CX94001-'.$suffix,
            'code' => 'AJD-CX94001-'.$suffix.'-S',
        ]);
        $item->tags()->attach([$this->typeTag->id, $this->pinkTag->id, $this->sizeS->id]);
    }

    $assetGroup = ItemGroup::factory()->create(['master' => 'GLOVE-02', 'variant' => 'RED', 'name' => 'GLOVE']);
    $asset = Item::factory()->create([
        'group_id' => $assetGroup->id,
        'type' => ItemType::ASSET_LANCAR,
        'pcode' => 'GLOVE-02',
        'code' => 'GLOVE-02-RED-S',
    ]);
    $asset->tags()->attach([$this->pinkTag->id, $this->sizeS->id]);

    $pageOne = $this->hierarchy->paginateParents([], 1);

    expect($pageOne->total())->toBe(2)
        ->and($pageOne->count())->toBe(1);
});

it('lists parent groups newest item_group id first', function () {
    $olderGroup = ItemGroup::factory()->create(['master' => 'CX95001', 'variant' => '01', 'name' => 'OLDER']);
    $olderItem = Item::factory()->create([
        'group_id' => $olderGroup->id,
        'type' => ItemType::ITEM,
        'pcode' => 'CX95001-01',
        'code' => 'AJD-CX95001-01-S',
    ]);
    $olderItem->tags()->attach([$this->typeTag->id, $this->pinkTag->id, $this->sizeS->id]);

    $newerGroup = ItemGroup::factory()->create(['master' => 'CX95002', 'variant' => '02', 'name' => 'NEWER']);
    $newerItem = Item::factory()->create([
        'group_id' => $newerGroup->id,
        'type' => ItemType::ITEM,
        'pcode' => 'CX95002-02',
        'code' => 'AJD-CX95002-02-S',
    ]);
    $newerItem->tags()->attach([$this->typeTag->id, $this->blackTag->id, $this->sizeS->id]);

    $parents = $this->hierarchy->paginateParents([], 50);

    expect($parents->pluck('label')->all())->toBe(['AJD CX95002', 'AJD CX95001']);
});

it('parent detail totals exclude virtual warehouse stock', function () {
    $group = ItemGroup::factory()->create(['master' => 'CX93024', 'variant' => '05', 'name' => 'RUNNING SHIRT']);

    $item = Item::factory()->create([
        'group_id' => $group->id,
        'type' => ItemType::ITEM,
        'pcode' => 'CX93024-05',
        'code' => 'AJD-CX93024-05-S',
    ]);
    $item->tags()->attach([$this->typeTag->id, $this->pinkTag->id, $this->sizeS->id]);

    $physical = Addrbook::factory()->warehouse()->create(['name' => 'Gudang Fisik']);
    $virtual = Addrbook::factory()->create([
        'name' => 'V-WH Channel',
        'type' => Addrbook::TYPE_V_WAREHOUSE,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $physical->id,
        'item_id' => $item->id,
        'warehouse_type' => (string) Addrbook::TYPE_WAREHOUSE,
        'quantity' => 10,
    ]);
    WarehouseItem::create([
        'warehouse_id' => $virtual->id,
        'item_id' => $item->id,
        'warehouse_type' => (string) Addrbook::TYPE_V_WAREHOUSE,
        'quantity' => 50,
    ]);

    $parentKey = $this->builder->itemParentKey($item->load('tags', 'group'));
    $detail = $this->hierarchy->parentDetail($parentKey, fetchJubelio: false);

    expect($detail['total_warehouse_qty'])->toBe(10.0)
        ->and($detail['warehouse_names'])->toBe(['Gudang Fisik'])
        ->and($detail['colors'][0]['in_warehouse_qty'])->toBe(10.0)
        ->and($detail['colors'][0]['size_rows'][0]['warehouse_qty'])->toBe(10.0);
});

it('renders parent detail with color sections and size rows', function () {
    $pinkGroup = ItemGroup::factory()->create(['master' => 'CX93024', 'variant' => '05', 'name' => 'RUNNING SHIRT']);

    $pinkS = Item::factory()->create([
        'group_id' => $pinkGroup->id,
        'type' => ItemType::ITEM,
        'pcode' => 'CX93024-05',
        'code' => 'AJD-CX93024-05-S',
        'name' => 'RUNNING SHIRT - PINK - S',
    ]);
    $pinkS->tags()->attach([$this->typeTag->id, $this->pinkTag->id, $this->sizeS->id]);

    $parentKey = $this->builder->itemParentKey($pinkS->load('tags', 'group'));
    $detail = $this->hierarchy->parentDetail($parentKey, fetchJubelio: false);

    expect($detail['label'])->toBe('AJD CX93024');
    expect($detail['colors'])->toHaveCount(1);
    expect($detail['colors'][0]['code'])->toBe('05');
    expect($detail['colors'][0]['name'])->toBe('PINK');
    expect($detail['colors'][0]['anchor_id'])->toBe('color-05');
    expect($detail['colors'][0]['size_rows'])->toHaveCount(1);
    expect($detail['colors'][0]['size_rows'][0]['size'])->toBe('S');
    expect($detail['warehouse_breakdown'])->toBeArray();
    expect($detail['warehouse_names'])->toBeArray();
    expect($detail['colors'][0]['warehouse_breakdown'])->toBeArray();
});

it('parent detail includes effective sell price per sku and shows it on the page', function () {
    $parent = ItemParent::query()->create(['parent_key' => '1:AJD:CX93024', 'price' => 199_000]);
    $pinkGroup = ItemGroup::factory()->create([
        'parent_id' => $parent->id,
        'master' => 'CX93024',
        'variant' => '05',
        'name' => 'RUNNING SHIRT',
    ]);

    $pinkS = Item::factory()->create([
        'group_id' => $pinkGroup->id,
        'type' => ItemType::ITEM,
        'pcode' => 'CX93024-05',
        'code' => 'AJD-CX93024-05-S',
        'name' => 'RUNNING SHIRT - PINK - S',
        'price' => 0,
    ]);
    $pinkS->tags()->attach([$this->typeTag->id, $this->pinkTag->id, $this->sizeS->id]);

    $detail = $this->hierarchy->parentDetailForParent($parent, fetchJubelio: false);

    expect($detail['colors'][0]['size_rows'][0]['price'])->toBe(199_000.0);

    $this->actingAs($this->user)
        ->get(route('items.group-parent-detail', $parent->id))
        ->assertOk()
        ->assertSee('>Price<', false)
        ->assertSee('data-testid="group-parent-row-price-'.$pinkS->id.'"', false)
        ->assertSee('Rp '.format_amount(199_000, 0), false);
});

it('builds export payload with warehouse columns per sku', function () {
    $pinkGroup = ItemGroup::factory()->create(['master' => 'CX93024', 'variant' => '05', 'name' => 'RUNNING SHIRT']);

    $pinkS = Item::factory()->create([
        'group_id' => $pinkGroup->id,
        'type' => ItemType::ITEM,
        'pcode' => 'CX93024-05',
        'code' => 'AJD-CX93024-05-S',
        'name' => 'RUNNING SHIRT - PINK - S',
    ]);
    $pinkS->tags()->attach([$this->typeTag->id, $this->pinkTag->id, $this->sizeS->id]);

    $parentKey = $this->builder->itemParentKey($pinkS->load('tags', 'group'));
    $payload = $this->hierarchy->exportPayload($parentKey);

    expect($payload)->not->toBeNull();
    expect($payload['rows'])->toHaveCount(1);
    expect($payload['rows'][0]['item_code'])->toBe('AJD-CX93024-05-S');
    expect($payload['rows'][0]['color_code'])->toBe('05');
    expect($payload['warehouse_names'])->toBeArray();
});

it('parent detail finds leftover slash-master groups under the canonical CX00122 page', function () {
    $group = ItemGroup::factory()->create([
        'master' => 'CX00122/03',
        'variant' => '',
        'name' => 'CX00122/03',
    ]);
    $item = Item::factory()->create([
        'group_id' => $group->id,
        'type' => ItemType::ITEM,
        'pcode' => 'CX00122/03',
        'code' => 'AJD-CX00122-03-S',
    ]);
    $item->tags()->attach([$this->typeTag->id, $this->pinkTag->id, $this->sizeS->id]);

    $detail = $this->hierarchy->parentDetail('1:AJD:CX00122', fetchJubelio: false);
    $slashDetail = $this->hierarchy->parentDetail('1:AJD:CX00122/03', fetchJubelio: false);

    expect($detail)->not->toBeNull()
        ->and($slashDetail)->not->toBeNull()
        ->and(collect($detail['colors'])->pluck('group_id'))->toContain($group->id)
        ->and($this->builder->itemParentKey($item->fresh(['tags', 'group'])))->toBe('1:AJD:CX00122');
});

it('group list shows parent catalog title when colorway group names are pcode placeholders', function () {
    $clnTag = Tag::factory()->create([
        'type' => Tag::TYPE_TYPE,
        'item_type' => ItemType::ITEM->value,
        'code' => 'CLN',
        'name' => 'Short',
    ]);

    $group = ItemGroup::factory()->create([
        'master' => 'CI00103',
        'variant' => '01',
        'name' => 'CI00103',
    ]);

    $item = Item::factory()->create([
        'group_id' => $group->id,
        'type' => ItemType::ITEM,
        'pcode' => 'CI00103-01',
        'code' => 'CLN-CI00103-01-S',
    ]);
    $item->tags()->attach([$clnTag->id, $this->pinkTag->id, $this->sizeS->id]);

    $parentKey = $this->builder->itemParentKey($item->fresh(['tags', 'group']));

    ItemParentPrice::query()->create([
        'parent_key' => $parentKey,
        'product_name' => 'KELSIE RUNNING SHORT',
    ]);

    $parents = $this->hierarchy->paginateParents(['kode' => 'CI00103'], 50);
    $match = collect($parents->items())->firstWhere('label', 'CLN CI00103');

    expect($match)->not->toBeNull()
        ->and($match['product_name'])->toBe('KELSIE RUNNING SHORT');

    $filtered = $this->hierarchy->paginateParents(['product_name' => 'KELSIE'], 50);

    expect(collect($filtered->items())->pluck('label'))->toContain('CLN CI00103');

    ItemParentPrice::query()->where('parent_key', $parentKey)->delete();
    ItemProductTitle::flushRequestCache();
});

it('parent detail product name uses parent catalog title not colorway pcode placeholder', function () {
    $group = ItemGroup::factory()->create([
        'master' => 'CP26006',
        'variant' => '01',
        'name' => 'CP26006-01',
    ]);

    $item = Item::factory()->create([
        'group_id' => $group->id,
        'type' => ItemType::ITEM,
        'pcode' => 'CP26006-01',
        'code' => 'C34-CP26006-01-S',
    ]);
    $item->tags()->attach([$this->typeTag->id, $this->pinkTag->id, $this->sizeS->id]);

    $parentKey = $this->builder->itemParentKey($item->fresh(['tags', 'group']));

    ItemParentPrice::query()->create([
        'parent_key' => $parentKey,
        'product_name' => 'COMPRESSION SHORT',
    ]);

    $detail = $this->hierarchy->parentDetail($parentKey, fetchJubelio: false);

    expect($detail['product_name'])->toBe('COMPRESSION SHORT')
        ->and($detail['uses_placeholder'])->toBeFalse();

    ItemParentPrice::query()->where('parent_key', $parentKey)->delete();
    ItemProductTitle::flushRequestCache();

    $detailWithoutParent = $this->hierarchy->parentDetail($parentKey, fetchJubelio: false);

    expect($detailWithoutParent['product_name'])->toBe('CP26006')
        ->and($detailWithoutParent['uses_placeholder'])->toBeTrue();
});

it('saves parent group descriptions from the parent detail page', function () {
    $parent = ItemParent::query()->create(['parent_key' => '1:AJD:CX88001']);
    $group = ItemGroup::factory()->create([
        'parent_id' => $parent->id,
        'master' => 'CX88001',
        'variant' => '01',
        'description' => 'OLD COLORWAY',
        'description2' => '',
    ]);

    $item = Item::factory()->create([
        'group_id' => $group->id,
        'type' => ItemType::ITEM,
        'pcode' => 'CX88001-01',
        'code' => 'AJD-CX88001-01-S',
    ]);
    $item->tags()->attach([$this->typeTag->id, $this->pinkTag->id, $this->sizeS->id]);

    $this->actingAs($this->user)
        ->put(route('items.group-parent-update-descriptions', $parent->id), [
            'description' => 'Parent shared text',
            'description2' => 'Parent NB',
            'reset_colorway_descriptions' => '1',
        ])
        ->assertRedirect(route('items.group-parent-detail', $parent->id));

    $parent->refresh();

    expect($parent->description)->toBe('PARENT SHARED TEXT')
        ->and(\App\Support\ItemCatalog::description($item->fresh(['group.parent'])))->toBe('PARENT SHARED TEXT');
});

it('renders group list and parent detail pages', function () {
    $group = ItemGroup::factory()->create(['master' => 'GLOVE-01', 'variant' => 'BLACK', 'name' => 'BOXING GLOVE']);

    $item = Item::factory()->create([
        'group_id' => $group->id,
        'type' => ItemType::ASSET_LANCAR,
        'pcode' => 'GLOVE-01',
        'code' => 'GLOVE-01-BLACK-S',
    ]);
    $item->tags()->attach([$this->blackTag->id, $this->sizeS->id]);

    ItemPricing::ensureParentForItem($item->load('tags', 'group'));
    $parentId = (int) $group->fresh()->parent_id;

    $this->actingAs($this->user)
        ->get(route('items.group'))
        ->assertOk()
        ->assertSee('GLOVE-01', false);

    $this->actingAs($this->user)
        ->get(route('items.group-parent-detail', $parentId))
        ->assertOk()
        ->assertSee('data-testid="group-parent-pricing-ongkir-value"', false)
        ->assertSee('BLACK', false)
        ->assertSee('id="color-black"', false)
        ->assertSee('Warehouse focus', false)
        ->assertSee('Total only', false)
        ->assertSee('Export Excel', false)
        ->assertSee('all channels', false)
        ->assertSee('How to read quantities', false)
        ->assertDontSee('data-testid="group-parent-brand"', false)
        ->assertDontSee('data-testid="group-parent-genre"', false);
});

it('parent detail hides other type skus in a mixed colorway group', function () {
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

    $cpjParent = ItemParent::query()->create(['parent_key' => '1:CPJ:CI00021', 'product_name' => 'LELIA LEGGING']);
    $mixedGroup = ItemGroup::factory()->create([
        'parent_id' => $cpjParent->id,
        'master' => 'CI00021',
        'variant' => '01',
        'name' => 'LELIA LEGGING',
    ]);

    $cpjItem = Item::factory()->create([
        'group_id' => $mixedGroup->id,
        'type' => ItemType::ITEM,
        'pcode' => 'CI00021-01',
        'code' => 'CPJCI0002101S',
        'price' => 429_900,
    ]);
    $cpjItem->tags()->attach([$cpjTag->id, $this->pinkTag->id, $this->sizeS->id]);

    $c78Item = Item::factory()->create([
        'group_id' => $mixedGroup->id,
        'type' => ItemType::ITEM,
        'pcode' => 'CI00021-01',
        'code' => 'C78CI0002101S',
        'price' => 515_900,
    ]);
    $c78Item->tags()->attach([$c78Tag->id, $this->pinkTag->id, $this->sizeM->id]);

    $cpjDetail = $this->hierarchy->parentDetailForParent($cpjParent, fetchJubelio: false);

    expect(collect($cpjDetail['colors'][0]['size_rows'])->pluck('code'))
        ->toContain('CPJCI0002101S')
        ->not->toContain('C78CI0002101S');
});

it('parent detail by id excludes colorways linked to wrong type family parent_id', function () {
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

    $cpjParent = ItemParent::query()->create(['parent_key' => '1:CPJ:CI00021', 'product_name' => 'LELIA LEGGING']);
    $c78Parent = ItemParent::query()->create(['parent_key' => '1:C78:CI00021']);

    $cpjGroup = ItemGroup::factory()->create([
        'parent_id' => $cpjParent->id,
        'master' => 'CI00021',
        'variant' => '01',
        'name' => 'LELIA LEGGING',
    ]);
    $c78Group = ItemGroup::factory()->create([
        'parent_id' => $cpjParent->id,
        'master' => 'CI00021',
        'variant' => '01',
        'name' => 'LELIA LEGGING',
    ]);

    $cpjItem = Item::factory()->create([
        'group_id' => $cpjGroup->id,
        'type' => ItemType::ITEM,
        'pcode' => 'CI00021-01',
        'code' => 'CPJCI0002101S',
        'price' => 429_900,
    ]);
    $cpjItem->tags()->attach([$cpjTag->id, $this->pinkTag->id, $this->sizeS->id]);

    $c78Item = Item::factory()->create([
        'group_id' => $c78Group->id,
        'type' => ItemType::ITEM,
        'pcode' => 'CI00021-01',
        'code' => 'C78CI0002101S',
        'price' => 515_900,
    ]);
    $c78Item->tags()->attach([$c78Tag->id, $this->pinkTag->id, $this->sizeS->id]);

    $cpjDetail = $this->hierarchy->parentDetailForParent($cpjParent, fetchJubelio: false);
    $c78Detail = $this->hierarchy->parentDetailForParent($c78Parent, fetchJubelio: false);

    expect(collect($cpjDetail['group_ids']))->toContain($cpjGroup->id)
        ->and(collect($cpjDetail['group_ids']))->not->toContain($c78Group->id)
        ->and(collect($c78Detail['group_ids']))->toContain($c78Group->id)
        ->and(collect($c78Detail['group_ids']))->not->toContain($cpjGroup->id);
});

it('parent detail by id merges colorways from parent_key and resolves their images', function () {
    $imageRoot = storage_path('framework/testing/parent-image');
    File::deleteDirectory($imageRoot);
    Config::set('core-nation.item_image_path', $imageRoot.DIRECTORY_SEPARATOR);
    Config::set('core-nation.item_image_url', 'http://localhost/test-asset/');
    File::ensureDirectoryExists(config('core-nation.item_image_path'));

    $parent = ItemParent::query()->create(['parent_key' => '1:AJD:CX93099']);
    $linkedGroup = ItemGroup::factory()->create([
        'parent_id' => $parent->id,
        'master' => 'CX93099',
        'variant' => '01',
    ]);
    $legacyGroup = ItemGroup::factory()->create([
        'parent_id' => 0,
        'master' => 'CX93099',
        'variant' => '02',
    ]);

    $linkedItem = Item::factory()->create([
        'group_id' => $linkedGroup->id,
        'type' => ItemType::ITEM,
        'pcode' => 'CX93099-01',
        'code' => 'AJD-CX93099-01-S',
    ]);
    $linkedItem->tags()->attach([$this->typeTag->id, $this->pinkTag->id, $this->sizeS->id]);

    $legacyItem = Item::factory()->create([
        'group_id' => $legacyGroup->id,
        'type' => ItemType::ITEM,
        'pcode' => 'CX93099-02',
        'code' => 'AJD-CX93099-02-M',
    ]);
    $legacyItem->tags()->attach([$this->typeTag->id, $this->blackTag->id, $this->sizeM->id]);

    $resolver = app(ItemImageResolver::class);

    foreach ([$linkedGroup->id, $legacyGroup->id, $linkedItem->id, $legacyItem->id] as $candidateId) {
        $path = $resolver->resolveExistingDiskPathForId((int) $candidateId);
        if ($path !== null && is_file($path)) {
            unlink($path);
        }
    }

    $diskPath = $resolver->diskPathForId((int) $linkedGroup->id);
    File::ensureDirectoryExists(dirname($diskPath));
    File::put($diskPath, 'first-colorway-image');

    $detail = $this->hierarchy->parentDetailForParent($parent->fresh(), fetchJubelio: false);

    expect($detail['colors'])->toHaveCount(2)
        ->and($detail['image_url'])->toBe($resolver->publicUrlForId($linkedGroup->id));

    File::deleteDirectory($imageRoot);
});

it('exports parent group stock to excel', function () {
    $group = ItemGroup::factory()->create(['master' => 'GLOVE-01', 'variant' => 'BLACK', 'name' => 'BOXING GLOVE']);

    $item = Item::factory()->create([
        'group_id' => $group->id,
        'type' => ItemType::ASSET_LANCAR,
        'pcode' => 'GLOVE-01',
        'code' => 'GLOVE-01-BLACK-S',
    ]);
    $item->tags()->attach([$this->blackTag->id, $this->sizeS->id]);

    ItemPricing::ensureParentForItem($item->load('tags', 'group'));
    $parentId = (int) $group->fresh()->parent_id;

    $response = $this->actingAs($this->user)
        ->get(route('items.group-parent-export', $parentId));

    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('spreadsheetml.sheet');
});
