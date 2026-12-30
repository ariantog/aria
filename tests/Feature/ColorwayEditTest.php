<?php

use App\Enums\ItemType;
use App\Models\Item;
use App\Models\ItemGroup;
use App\Models\Tag;
use App\Models\User;
use App\Services\ImageService;
use App\Services\InventoryService;
use App\Services\Items\ItemIdentityBuilder;
use App\Services\ItemService;
use App\Support\ItemPricing;
use App\Support\ItemProductTitle;

beforeEach(function () {
    $this->user = User::factory()->create();
    expect($this->user->is_superadmin)->toBeTrue();

    $this->itemService = new ItemService(
        app(ImageService::class),
        app(InventoryService::class),
        new ItemIdentityBuilder,
    );

    $this->typeTag = Tag::factory()->create(['type' => Tag::TYPE_TYPE, 'code' => 'AJD', 'name' => 'Jacket']);
    $this->sizeTag = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'S', 'name' => 'Small']);
    $this->mediumTag = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'M', 'name' => 'Medium']);
    $this->warnaTag = Tag::factory()->create(['type' => Tag::TYPE_WARNA, 'code' => 'BLUE', 'name' => 'BLUE']);
    $this->jahitTag = Tag::factory()->create(['type' => Tag::TYPE_JAHIT, 'code' => 'J1', 'name' => 'Jahit1']);
});

test('updateColorway with empty product name clears stored title to inherit parent', function () {
    $this->itemService->create((object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'product_name' => 'Colorway Only Title',
        'price' => 100000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $small = Item::where('code', 'AJD-CX90233-23-S')->firstOrFail();
    $group = $small->group()->firstOrFail();
    $parentKey = app(ItemIdentityBuilder::class)->itemParentKey($small);
    ItemProductTitle::syncParentProductName($parentKey, 'PARENT RUNNING SHIRT');

    $this->itemService->updateColorway(
        $group,
        (object) ['pcode' => 'CX90233-23', 'product_name' => ''],
        [['id' => $small->id, 'price' => 100000]],
    );

    $group->refresh();
    $small->refresh();

    expect($group->name)->toBe('')
        ->and(ItemProductTitle::resolveBareTitle($small->fresh(['group', 'tags'])))->toBe('PARENT RUNNING SHIRT');
});

test('updateColorway renames group and regenerates item display names', function () {
    $this->itemService->create((object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id, $this->mediumTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $small = Item::where('code', 'AJD-CX90233-23-S')->firstOrFail();
    $medium = Item::where('code', 'AJD-CX90233-23-M')->firstOrFail();
    $group = $small->group()->firstOrFail();

    $this->itemService->updateColorway(
        $group,
        (object) [
            'pcode' => 'CX90233-23',
            'product_name' => 'Slash Running Shirt',
        ],
        [
            ['id' => $small->id, 'price' => 100000, 'description' => 'New desc'],
            ['id' => $medium->id, 'price' => 100000],
        ],
    );

    $group->refresh();
    $small->refresh();
    $medium->refresh();

    expect($group->name)->toBe('SLASH RUNNING SHIRT')
        ->and($small->description)->toBe('NEW DESC')
        ->and($small->name)->toBe('SLASH RUNNING SHIRT - BLUE - S')
        ->and($medium->name)->toBe('SLASH RUNNING SHIRT - BLUE - M');
});

test('updateColorway persists per-sku ongkir from matrix row', function () {
    $this->itemService->create((object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $small = Item::where('code', 'AJD-CX90233-23-S')->firstOrFail();
    $group = $small->group()->firstOrFail();

    $this->itemService->updateColorway(
        $group,
        (object) ['pcode' => 'CX90233-23', 'product_name' => 'CX90233-23'],
        [
            ['id' => $small->id, 'price' => 100000, 'ongkir' => 12500.50],
        ],
    );

    expect((float) $small->fresh()->ongkir)->toBe(12500.5);
});

test('updateColorway changes price on one size without affecting siblings', function () {
    $this->itemService->create((object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id, $this->mediumTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $small = Item::where('code', 'AJD-CX90233-23-S')->firstOrFail();
    $medium = Item::where('code', 'AJD-CX90233-23-M')->firstOrFail();
    $group = $small->group()->firstOrFail();

    $this->itemService->updateColorway(
        $group,
        (object) ['pcode' => 'CX90233-23', 'product_name' => 'CX90233-23'],
        [
            ['id' => $small->id, 'price' => 175000],
            ['id' => $medium->id, 'price' => 100000],
        ],
    );

    $small->refresh();
    $medium->refresh();

    expect((float) $small->price)->toBe(175000.0)
        ->and((float) $medium->price)->toBe(100000.0);
});

test('single item update does not broadcast price to sibling sizes', function () {
    $this->itemService->create((object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
        'description' => 'Old desc',
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id, $this->mediumTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $small = Item::where('code', 'AJD-CX90233-23-S')->firstOrFail();
    $medium = Item::where('code', 'AJD-CX90233-23-M')->firstOrFail();

    $this->itemService->update($small->id, (object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'price' => 175000,
        'description' => 'Updated desc',
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $small->refresh();
    $medium->refresh();

    expect((float) $small->price)->toBe(175000.0)
        ->and((float) $medium->price)->toBe(0.0)
        ->and($medium->catalogDescription())->toBe('OLD DESC');
});

test('colorway edit page renders with size matrix and preview', function () {
    $group = ItemGroup::factory()->create([
        'master' => 'CX90233-23',
        'variant' => '23',
        'name' => 'CX90233-23',
        'description' => 'Test colorway',
    ]);

    $item = Item::factory()->create([
        'type' => ItemType::ITEM,
        'group_id' => $group->id,
        'pcode' => 'CX90233-23',
        'code' => 'AJD-CX90233-23-S',
        'name' => 'CX90233-23 - BLUE - S',
        'price' => 100000,
        'description' => '',
        'description2' => '',
    ]);
    $item->tags()->sync([$this->typeTag->id, $this->warnaTag->id, $this->sizeTag->id, $this->jahitTag->id]);
    seedParentCatalogFromGroup($group, $item);

    $response = $this->actingAs($this->user)
        ->get(route('items.colorway-edit', $group));

    $response->assertOk()
        ->assertSee('Edit colorway', false)
        ->assertSee('data-testid="colorway-desc-'.$item->id.'"', false)
        ->assertSee('TEST COLORWAY', false)
        ->assertSee('data-testid="colorway-size-matrix"', false)
        ->assertSee('data-testid="colorway-name-preview"', false)
        ->assertSee('data-testid="colorway-save"', false)
        ->assertSee('data-testid="colorway-mass-price"', false)
        ->assertSee('data-testid="colorway-mass-reseller"', false)
        ->assertSee('data-mass-pricing="price"', false)
        ->assertSee('data-mass-pricing="reseller_price"', false)
        ->assertSee('id="colorway-save-form"', false)
        ->assertSee('data-testid="item-form-shared-tags"', false)
        ->assertDontSee('data-testid="item-form-sku-size"', false)
        ->assertDontSee('Size override', false)
        ->assertDontSee('Sell (eff.)', false)
        ->assertSee('AJD-CX90233-23-S', false)
        ->assertSee('data-testid="colorway-mass-description"', false)
        ->assertSee('data-testid="colorway-add-size-row"', false)
        ->assertSee('data-testid="colorway-mass-ongkir"', false)
        ->assertSee('draftSkuPreview', false)
        ->assertSee('buildSkuCode', false)
        ->assertDontSee('id="colorway-description"', false);

    $html = $response->getContent();

    expect($html)->toContain('id="colorway-pcode"')
        ->and($html)->toContain('value="CX90233-23"')
        ->and($html)->not->toContain("return confirm('Save this colorway")
        ->and($html)->not->toContain('id="colorwayApplyPricingForm"')
        ->and($html)->toContain('<textarea rows="2" x-model="mass.description"')
        ->and($html)->toContain('<textarea rows="2" x-model="mass.description2"')
        ->and($html)->toContain("this.\$root.querySelectorAll('[data-mass-text=\"' + field + '\"]')", false)
        ->and($html)->toContain("el.dispatchEvent(new Event('input', { bubbles: true }))", false);
});

test('colorway matrix prefills description from group when item column is empty', function () {
    $group = ItemGroup::factory()->create([
        'master' => 'CX90233-24',
        'variant' => '24',
        'name' => 'CX90233-24',
        'description' => 'LEGACY COLORWAY DESC',
        'description2' => 'LEGACY NB',
    ]);

    $item = Item::factory()->create([
        'type' => ItemType::ITEM,
        'group_id' => $group->id,
        'pcode' => 'CX90233-24',
        'code' => 'AJD-CX90233-24-S',
        'description' => '',
        'description2' => '',
    ]);
    $item->tags()->sync([$this->typeTag->id, $this->warnaTag->id, $this->sizeTag->id, $this->jahitTag->id]);
    seedParentCatalogFromGroup($group, $item);

    $this->actingAs($this->user)
        ->get(route('items.colorway-edit', $group))
        ->assertOk()
        ->assertSee('LEGACY COLORWAY DESC', false)
        ->assertSee('LEGACY NB', false)
        ->assertSee('name="items['.$item->id.'][description]"', false);
});

test('colorway edit matrix prefills price from colorway when sku amount is unset', function () {
    $group = ItemGroup::factory()->create([
        'master' => 'CX90233-23',
        'variant' => '23',
        'name' => 'CX90233-23',
        'price' => 275000,
        'reseller_price' => 250000,
    ]);

    $item = Item::factory()->create([
        'type' => ItemType::ITEM,
        'group_id' => $group->id,
        'pcode' => 'CX90233-23',
        'code' => 'AJD-CX90233-23-S',
        'price' => 0,
        'reseller_price' => 0,
    ]);
    $item->tags()->sync([$this->typeTag->id, $this->warnaTag->id, $this->sizeTag->id, $this->jahitTag->id]);
    seedParentCatalogFromGroup($group, $item);

    $this->actingAs($this->user)
        ->get(route('items.colorway-edit', $group))
        ->assertOk()
        ->assertSee('name="items['.$item->id.'][pricing][price][value]"', false)
        ->assertSee('value="275000"', false)
        ->assertSee('value="250000"', false);
});

test('manufactured colorway edit preview includes warna label in saved display names', function () {
    $group = ItemGroup::factory()->create([
        'master' => 'CX90032-06',
        'variant' => '06',
        'name' => 'CX90032-06',
    ]);

    $item = Item::factory()->create([
        'type' => ItemType::ITEM,
        'group_id' => $group->id,
        'pcode' => 'CX90032-06',
        'code' => 'AJD-CX90032-06-M',
        'name' => 'CX90032-06 - BLACK - M',
        'price' => 100000,
    ]);
    $blackTag = Tag::factory()->create(['type' => Tag::TYPE_WARNA, 'code' => 'BLACK', 'name' => 'Black']);
    $mediumTag = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'M', 'name' => 'Medium']);
    $item->tags()->sync([$this->typeTag->id, $blackTag->id, $mediumTag->id, $this->jahitTag->id]);

    expect(ItemProductTitle::buildDisplayNameWithBareTitle($item->fresh(['group', 'tags']), 'Renamed Shirt'))
        ->toBe('RENAMED SHIRT - BLACK - M');

    $this->actingAs($this->user)
        ->get(route('items.colorway-edit', $group))
        ->assertOk()
        ->assertSee('AJD-CX90032-06-M', false)
        ->assertSee('06', false)
        ->assertSee('BLACK', false)
        ->assertDontSee('warnaCode":"BLACK', false)
        ->assertDontSee('AJD-CX90032-06-BLACK-M', false);
});

test('manufactured sku edit prefills pricing from parent and hides scope radios', function () {
    $group = ItemGroup::factory()->create([
        'master' => 'CX90233-23',
        'variant' => '23',
        'name' => 'CX90233-23',
    ]);

    $item = Item::factory()->create([
        'type' => ItemType::ITEM,
        'group_id' => $group->id,
        'pcode' => 'CX90233-23',
        'code' => 'AJD-CX90233-23-S',
        'price' => 0,
        'reseller_price' => 0,
    ]);
    $item->tags()->sync([$this->typeTag->id, $this->warnaTag->id, $this->sizeTag->id, $this->jahitTag->id]);

    $parentKey = app(\App\Services\Items\ItemIdentityBuilder::class)->itemParentKey($item);
    \App\Models\ItemParentPrice::query()->create([
        'parent_key' => $parentKey,
        'price' => 275000,
        'reseller_price' => 250000,
    ]);

    $this->actingAs($this->user)
        ->get(route('items.edit', $item))
        ->assertOk()
        ->assertSee('data-testid="item-form-pricing-colorway-hint"', false)
        ->assertDontSee('data-testid="item-form-pricing-price-value"', false)
        ->assertDontSee('data-testid="item-scope-all-colorway"', false)
        ->assertDontSee('data-testid="item-form-pricing-cost-value"', false);
});

test('manufactured item edit shows size attributes only with colorway link', function () {
    $this->itemService->create((object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $small = Item::where('code', 'AJD-CX90233-23-S')->firstOrFail();

    $this->actingAs($this->user)
        ->get(route('items.edit', $small))
        ->assertOk()
        ->assertDontSee('data-testid="item-form-sku-size"', false)
        ->assertDontSee('data-testid="item-form-shared-tags"', false)
        ->assertSee(route('items.colorway-edit', $small->group_id), false);
});

test('updateColorway applies shared type tag to every sku code', function () {
    $otherType = Tag::factory()->create(['type' => Tag::TYPE_TYPE, 'code' => 'PNT', 'name' => 'Pants']);

    $this->itemService->create((object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id, $this->mediumTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $small = Item::where('code', 'AJD-CX90233-23-S')->firstOrFail();
    $medium = Item::where('code', 'AJD-CX90233-23-M')->firstOrFail();
    $group = $small->group()->firstOrFail();

    $this->itemService->updateColorway(
        $group,
        (object) [
            'pcode' => 'CX90233-23',
            'product_name' => 'CX90233-23',
            'tags' => [
                'types' => [$otherType->id],
                'warna' => [$this->warnaTag->id],
                'jahit' => [$this->jahitTag->id],
            ],
        ],
        [
            ['id' => $small->id, 'price' => 100000],
            ['id' => $medium->id, 'price' => 100000],
        ],
    );

    $small->refresh();
    $medium->refresh();

    expect($small->code)->toBe('PNT-CX90233-23-S')
        ->and($medium->code)->toBe('PNT-CX90233-23-M');
});

test('colorway catalog save does not apply colorway pricing or clear size overrides', function () {
    $this->itemService->create((object) [
        'pcode' => 'CX90233-23',
        'type' => ItemType::ITEM->value,
        'price' => 100000,
    ], [
        'types' => [$this->typeTag->id],
        'sizes' => [$this->sizeTag->id, $this->mediumTag->id],
        'warna' => [$this->warnaTag->id],
        'jahit' => [$this->jahitTag->id],
    ]);

    $small = Item::where('code', 'AJD-CX90233-23-S')->firstOrFail();
    $medium = Item::where('code', 'AJD-CX90233-23-M')->firstOrFail();
    $group = $small->group()->firstOrFail();

    ItemPricing::apply($small, 'price', ItemPricing::SCOPE_SIZE, 175000);

    $this->itemService->updateColorway(
        $group,
        (object) [
            'pcode' => 'CX90233-23',
            'product_name' => 'Title Only Change',
            'tags' => [
                'types' => [$this->typeTag->id],
                'warna' => [$this->warnaTag->id],
                'jahit' => [$this->jahitTag->id],
            ],
        ],
        [
            ['id' => $small->id],
            ['id' => $medium->id],
        ],
    );

    $group->refresh();
    $small->refresh();
    $medium->refresh();

    expect($group->name)->toBe('TITLE ONLY CHANGE')
        ->and((float) $small->price)->toBe(175000.0)
        ->and((float) $medium->price)->toBe(0.0);
});

test('colorway update redirects to canonical group when items move off stale group row', function () {
    $canonicalGroup = ItemGroup::factory()->create([
        'master' => 'CX90233-23',
        'variant' => '23',
        'name' => 'CANONICAL',
    ]);

    $staleGroup = ItemGroup::factory()->create([
        'master' => 'CX90233',
        'variant' => '',
        'name' => 'CX90233-23',
    ]);

    $item = Item::factory()->create([
        'type' => ItemType::ITEM,
        'group_id' => $staleGroup->id,
        'pcode' => 'CX90233-23',
        'code' => 'AJD-CX90233-23-S',
        'name' => 'CX90233-23 - BLUE - S',
        'price' => 100000,
    ]);
    $item->tags()->sync([$this->typeTag->id, $this->warnaTag->id, $this->sizeTag->id, $this->jahitTag->id]);

    $response = $this->actingAs($this->user)
        ->put(route('items.colorway-update', $staleGroup), [
            'pcode' => 'CX90233-23',
            'product_name' => 'After Save Title',
            'tags' => [
                'types' => $this->typeTag->id,
                'warna' => $this->warnaTag->id,
                'jahit' => $this->jahitTag->id,
            ],
            'items' => [
                $item->id => [
                    'size_tag_id' => $this->sizeTag->id,
                    'pricing' => [
                        'price' => ['scope' => 'size', 'value' => 100000],
                    ],
                ],
            ],
        ]);

    $item->refresh();

    expect($item->group_id)->toBe($canonicalGroup->id);

    $response->assertRedirect(route('items.colorway-edit', $canonicalGroup));

    $this->actingAs($this->user)
        ->get(route('items.colorway-edit', $staleGroup))
        ->assertRedirect(route('items.colorway-edit', $canonicalGroup));
});

test('colorway update via HTTP persists per-size price and reseller', function () {
    $group = ItemGroup::factory()->create([
        'master' => 'CX90233-23',
        'variant' => '23',
        'name' => 'CX90233-23',
    ]);

    $small = Item::factory()->create([
        'type' => ItemType::ITEM,
        'group_id' => $group->id,
        'pcode' => 'CX90233-23',
        'code' => 'AJD-CX90233-23-S',
        'name' => 'CX90233-23 - BLUE - S',
        'price' => 100000,
    ]);
    $medium = Item::factory()->create([
        'type' => ItemType::ITEM,
        'group_id' => $group->id,
        'pcode' => 'CX90233-23',
        'code' => 'AJD-CX90233-23-M',
        'name' => 'CX90233-23 - BLUE - M',
        'price' => 100000,
    ]);
    $small->tags()->sync([$this->typeTag->id, $this->warnaTag->id, $this->sizeTag->id, $this->jahitTag->id]);
    $medium->tags()->sync([$this->typeTag->id, $this->warnaTag->id, $this->mediumTag->id, $this->jahitTag->id]);

    $this->actingAs($this->user)
        ->put(route('items.colorway-update', $group), [
            'pcode' => 'CX90233-23',
            'product_name' => 'Renamed Shirt',
            'tags' => [
                'types' => $this->typeTag->id,
                'warna' => $this->warnaTag->id,
                'jahit' => $this->jahitTag->id,
            ],
            'items' => [
                $small->id => [
                    'size_tag_id' => $this->sizeTag->id,
                    'description' => 'Via form',
                    'pricing' => [
                        'price' => ['scope' => 'size', 'value' => 150000],
                        'reseller_price' => ['scope' => 'size', 'value' => 140000],
                    ],
                ],
                $medium->id => [
                    'size_tag_id' => $this->mediumTag->id,
                    'pricing' => [
                        'price' => ['scope' => 'size', 'value' => 120000],
                        'reseller_price' => ['scope' => 'size', 'value' => 110000],
                    ],
                ],
            ],
        ])
        ->assertRedirect(route('items.colorway-edit', $group));

    $group->refresh();
    $small->refresh();
    $medium->refresh();

    expect($group->name)->toBe('RENAMED SHIRT')
        ->and($small->description)->toBe('VIA FORM')
        ->and((float) $small->price)->toBe(150000.0)
        ->and((float) $medium->price)->toBe(120000.0)
        ->and((float) $small->reseller_price)->toBe(140000.0)
        ->and((float) $medium->reseller_price)->toBe(110000.0)
        ->and($small->name)->toBe('RENAMED SHIRT - BLUE - S');
});

test('asset colorway edit loads when warna tag missing but group variant matches a tag', function () {
    $gloveType = Tag::factory()->create(['type' => Tag::TYPE_TYPE, 'code' => 'GLOVE', 'name' => 'Glove']);
    $size = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'S', 'name' => 'Small']);

    $group = ItemGroup::factory()->create([
        'master' => 'GLOVE-01',
        'variant' => 'BLACK',
        'name' => 'ELBOW STRAP',
    ]);

    $item = Item::factory()->create([
        'type' => ItemType::ASSET_LANCAR,
        'group_id' => $group->id,
        'pcode' => 'GLOVE-01',
        'code' => 'GLOVE-01-BLACK-S',
        'name' => 'ELBOW STRAP - BLACK - S',
        'price' => 50000,
    ]);
    $item->tags()->sync([$gloveType->id, $size->id]);

    $this->actingAs($this->user)
        ->get(route('items.colorway-edit', $group))
        ->assertOk()
        ->assertSee('GLOVE-01-BLACK-S', false)
        ->assertSee('data-testid="colorway-save"', false);
});

test('asset colorway update infers warna from group variant when form omits warna tag', function () {
    $gloveType = Tag::factory()->create(['type' => Tag::TYPE_TYPE, 'code' => 'GLOVE', 'name' => 'Glove']);
    $size = Tag::factory()->create(['type' => Tag::TYPE_SIZE, 'code' => 'S', 'name' => 'Small']);

    $group = ItemGroup::factory()->create([
        'master' => 'GLOVE-01',
        'variant' => 'BLUE',
        'name' => 'ELBOW STRAP',
    ]);

    $item = Item::factory()->create([
        'type' => ItemType::ASSET_LANCAR,
        'group_id' => $group->id,
        'pcode' => 'GLOVE-01',
        'code' => 'GLOVE-01-BLUE-S',
        'name' => 'ELBOW STRAP - BLUE - S',
        'price' => 50000,
    ]);
    $item->tags()->sync([$gloveType->id, $size->id]);

    $this->itemService->updateColorway(
        $group,
        (object) [
            'pcode' => 'GLOVE-01',
            'product_name' => 'Updated Strap',
            'tags' => [
                'types' => [$gloveType->id],
            ],
        ],
        [['id' => $item->id, 'price' => 55000]],
    );

    $item->refresh();
    $group->refresh();

    expect($group->name)->toBe('UPDATED STRAP')
        ->and($item->tags->firstWhere('type', Tag::TYPE_WARNA)?->id)->toBe($this->warnaTag->id)
        ->and($item->code)->toBe('GLOVE-01-BLUE-S');
});
