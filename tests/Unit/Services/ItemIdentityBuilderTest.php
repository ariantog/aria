<?php

use App\Enums\ItemType;
use App\Models\Item;
use App\Models\Tag;
use App\Services\Items\ItemIdentityBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->builder = new ItemIdentityBuilder;

    $this->typeTag = Tag::factory()->create([
        'type' => Tag::TYPE_TYPE,
        'code' => 'AJD',
        'name' => 'Jacket',
    ]);

    $this->sizeTag = Tag::factory()->create([
        'type' => Tag::TYPE_SIZE,
        'code' => 'S',
        'name' => 'Small',
    ]);

    $this->warnaTag = Tag::factory()->create([
        'type' => Tag::TYPE_WARNA,
        'code' => 'BLUE',
        'name' => 'BLUE',
    ]);

    $this->allSizeTag = Tag::factory()->create([
        'type' => Tag::TYPE_SIZE,
        'code' => 'AS',
        'name' => 'All Size',
    ]);
});

describe('pcode validation', function () {
    it('accepts manufactured item pcode', function () {
        $this->builder->validatePcode(ItemType::ITEM, 'CX90233-23');

        expect(true)->toBeTrue();
    });

    it('accepts leftover slash manufactured pcode as the hyphenated form', function () {
        $this->builder->validatePcode(ItemType::ITEM, 'CX00122/03');

        expect($this->builder->normalizeManufacturedPcode('CX00122/03'))->toBe('CX00122-03')
            ->and($this->builder->parsePcode(ItemType::ITEM, 'CX00122/03'))->toBe([
                'master' => 'CX00122',
                'variant' => '03',
            ])
            ->and($this->builder->canonicalManufacturedMaster('CX00122/03'))->toBe('CX00122');
    });

    it('rejects invalid manufactured item pcode', function () {
        $this->builder->validatePcode(ItemType::ITEM, 'INVALID');
    })->throws(InvalidArgumentException::class);

    it('accepts asset lancar pcode', function () {
        $this->builder->validatePcode(ItemType::ASSET_LANCAR, 'GLOVE-01');

        expect(true)->toBeTrue();
    });

    it('accepts three-segment asset lancar pcode', function () {
        $this->builder->validatePcode(ItemType::ASSET_LANCAR, 'BAG-16-03');

        expect(true)->toBeTrue();
    });

    it('rejects invalid asset lancar pcode', function () {
        $this->builder->validatePcode(ItemType::ASSET_LANCAR, 'GLOVE');
    })->throws(InvalidArgumentException::class);
});

describe('applyAssetTypePrefixToPcode', function () {
    it('rewrites the first hyphen segment to the type tag code', function () {
        $gloveType = Tag::factory()->create([
            'type' => Tag::TYPE_TYPE,
            'code' => 'GLOVE',
            'name' => 'Glove',
        ]);

        expect($this->builder->applyAssetTypePrefixToPcode('gloves-03', $gloveType))->toBe('GLOVE-03')
            ->and($this->builder->applyAssetTypePrefixToPcode('glove-21', $gloveType))->toBe('GLOVE-21');
    });

    it('keeps two-segment pcodes when the prefix already matches', function () {
        $bagType = Tag::factory()->create([
            'type' => Tag::TYPE_TYPE,
            'code' => 'BAG',
            'name' => 'Bag',
        ]);

        expect($this->builder->applyAssetTypePrefixToPcode('BAG-16', $bagType))->toBe('BAG-16');
    });

    it('preserves legacy three-segment asset pcodes', function () {
        $bagType = Tag::factory()->create([
            'type' => Tag::TYPE_TYPE,
            'code' => 'BAG',
            'name' => 'Bag',
        ]);

        expect($this->builder->applyAssetTypePrefixToPcode('BAG-16-03', $bagType))->toBe('BAG-16-03');
    });
});

describe('buildCode', function () {
    it('builds manufactured item code without color segment', function () {
        $code = $this->builder->buildCode(
            ItemType::ITEM,
            'CX90324-05',
            $this->typeTag,
            $this->warnaTag,
            $this->sizeTag,
        );

        expect($code)->toBe('AJD-CX90324-05-S');
    });

    it('omits size segment for all-size tag on manufactured items', function () {
        $code = $this->builder->buildCode(
            ItemType::ITEM,
            'CX90324-05',
            $this->typeTag,
            $this->warnaTag,
            $this->allSizeTag,
        );

        expect($code)->toBe('AJD-CX90324-05');
    });

    it('builds asset lancar code with color and size', function () {
        $code = $this->builder->buildCode(
            ItemType::ASSET_LANCAR,
            'GLOVE-01',
            null,
            $this->warnaTag,
            $this->sizeTag,
        );

        expect($code)->toBe('GLOVE-01-BLUE-S');
    });

    it('omits size segment for all-size tag on asset lancar', function () {
        $code = $this->builder->buildCode(
            ItemType::ASSET_LANCAR,
            'GLOVE-01',
            null,
            $this->warnaTag,
            $this->allSizeTag,
        );

        expect($code)->toBe('GLOVE-01-BLUE');
    });
});

describe('buildManufacturedDisplayName', function () {
    it('does not duplicate warna when legacy title already embeds the color label', function () {
        $brown = Tag::factory()->create(['type' => Tag::TYPE_WARNA, 'code' => 'BROWN', 'name' => 'BROWN']);

        expect($this->builder->buildItemDisplayName(
            \App\Enums\ItemType::ITEM,
            'JENNIE FITTED JACKET - BROWN',
            $brown,
            $this->sizeTag,
        ))->toBe('JENNIE FITTED JACKET - BROWN - S');
    });

    it('includes warna tag label between title and size', function () {
        expect($this->builder->buildManufacturedDisplayName('SLASH RUNNING SHIRT', $this->sizeTag, $this->warnaTag))
            ->toBe('SLASH RUNNING SHIRT - BLUE - S');
    });

    it('omits warna segment when tag is absent', function () {
        expect($this->builder->buildManufacturedDisplayName('SLASH RUNNING SHIRT', $this->sizeTag))
            ->toBe('SLASH RUNNING SHIRT - S');
    });
});

describe('buildName', function () {
    it('builds display name from group name, color, and size', function () {
        $name = $this->builder->buildName(
            'SLASH RUNNING SHIRT',
            $this->warnaTag,
            $this->sizeTag,
        );

        expect($name)->toBe('SLASH RUNNING SHIRT - BLUE - S');
    });

    it('omits size name for all-size tag', function () {
        $name = $this->builder->buildName(
            'SLASH RUNNING SHIRT',
            $this->warnaTag,
            $this->allSizeTag,
        );

        expect($name)->toBe('SLASH RUNNING SHIRT - BLUE');
    });

    it('uses warna name for display while buildCode uses warna code', function () {
        $warna = Tag::factory()->create([
            'type' => Tag::TYPE_WARNA,
            'code' => 'GW',
            'name' => 'GREYWHITE',
        ]);

        expect($this->builder->buildCode(
            ItemType::ASSET_LANCAR,
            'GLOVE-01',
            null,
            $warna,
            $this->sizeTag,
        ))->toBe('GLOVE-01-GW-S');

        expect($this->builder->buildName(
            'ELBOW STRAP',
            $warna,
            $this->sizeTag,
        ))->toBe('ELBOW STRAP - GREYWHITE - S');
    });
});

describe('parsePcode', function () {
    it('parses manufactured item pcode into master and variant', function () {
        expect($this->builder->parsePcode(ItemType::ITEM, 'CX90233-23'))
            ->toBe(['master' => 'CX90233', 'variant' => '23']);
    });

    it('keeps asset lancar pcode as master', function () {
        expect($this->builder->parsePcode(ItemType::ASSET_LANCAR, 'GLOVE-01'))
            ->toBe(['master' => 'GLOVE-01', 'variant' => null]);
    });
});

describe('itemColorInfo', function () {
    it('uses pcode variant as color code for manufactured items even when a warna tag exists', function () {
        $group = \App\Models\ItemGroup::factory()->create([
            'master' => 'CX90032-06',
            'variant' => '06',
            'name' => 'CX90032-06',
        ]);

        $item = Item::factory()->create([
            'type' => ItemType::ITEM,
            'group_id' => $group->id,
            'pcode' => 'CX90032-06',
        ]);
        $item->setRelation('group', $group);
        $item->setRelation('tags', collect([$this->warnaTag]));

        expect($this->builder->itemColorInfo($item))->toBe([
            'code' => '06',
            'name' => 'BLUE',
        ]);
    });
});

describe('groupVariant', function () {
    it('uses pcode suffix for manufactured items', function () {
        expect($this->builder->groupVariant(ItemType::ITEM, 'CX90233-23', $this->warnaTag))
            ->toBe('23');
    });

    it('uses warna code for asset lancar', function () {
        expect($this->builder->groupVariant(ItemType::ASSET_LANCAR, 'GLOVE-01', $this->warnaTag))
            ->toBe('BLUE');
    });
});

describe('groupMatchesExpectedColorway', function () {
    it('accepts canonical manufactured master and variant', function () {
        $group = \App\Models\ItemGroup::factory()->make([
            'master' => 'CX00122-04',
            'variant' => '04',
        ]);

        expect($this->builder->groupMatchesExpectedColorway(
            $group,
            ItemType::ITEM,
            'CX00122-04',
            $this->warnaTag,
        ))->toBeTrue();
    });

    it('accepts legacy manufactured parent master with color variant', function () {
        $group = \App\Models\ItemGroup::factory()->make([
            'master' => 'CX00122',
            'variant' => '04',
        ]);

        expect($this->builder->groupMatchesExpectedColorway(
            $group,
            ItemType::ITEM,
            'CX00122-04',
            $this->warnaTag,
        ))->toBeTrue();
    });

    it('accepts leftover slash manufactured master', function () {
        $group = \App\Models\ItemGroup::factory()->make([
            'master' => 'CX00122/04',
            'variant' => '',
        ]);

        expect($this->builder->groupMatchesExpectedColorway(
            $group,
            ItemType::ITEM,
            'CX00122-04',
            $this->warnaTag,
        ))->toBeTrue();
    });

    it('rejects wrong manufactured colorway', function () {
        $group = \App\Models\ItemGroup::factory()->make([
            'master' => 'CX00122-05',
            'variant' => '05',
        ]);

        expect($this->builder->groupMatchesExpectedColorway(
            $group,
            ItemType::ITEM,
            'CX00122-04',
            $this->warnaTag,
        ))->toBeFalse();
    });
});

describe('asset sku splitting', function () {
    it('splits two-segment asset pcodes', function () {
        expect($this->builder->splitAssetSku('GLOVE-01-BLACK-S'))
            ->toBe(['pcode' => 'GLOVE-01', 'remainder' => 'BLACK-S']);
    });

    it('splits three-segment asset pcodes before warna', function () {
        expect($this->builder->splitAssetSku('BAG-16-03-BLACK'))
            ->toBe(['pcode' => 'BAG-16-03', 'remainder' => 'BLACK']);
    });
});

describe('stored group names', function () {
    it('stores bare asset lancar product title without warna suffix', function () {
        expect($this->builder->storedGroupName(
            ItemType::ASSET_LANCAR,
            'HIP THRUST PAD',
            'HIPTHRUST-02',
            'AQUAMARINE',
        ))->toBe('HIP THRUST PAD');
    });

    it('derives product display name from stored asset group name', function () {
        expect($this->builder->productDisplayName(
            ItemType::ASSET_LANCAR,
            'HIP THRUST PAD - AQUAMARINE',
            'AQUAMARINE',
        ))->toBe('HIP THRUST PAD');
    });

    it('strips uniqueness suffixes and color from stored group names', function () {
        expect($this->builder->productDisplayName(
            ItemType::ASSET_LANCAR,
            'ELBOW STRAP - BLACKWHITE (ELBOWSUPPORT-02)',
            'BLACKWHITE',
            'ELBOWSUPPORT-02',
        ))->toBe('ELBOW STRAP');

        expect($this->builder->productDisplayName(
            ItemType::ASSET_LANCAR,
            'ELBOW STRAP - BLACKWHITE (ELBOWSUPPORT-02) - BLACKWHITE',
            'BLACKWHITE',
            'ELBOWSUPPORT-02',
        ))->toBe('ELBOW STRAP');
    });

    it('builds item names as title color and optional size', function () {
        $warna = Tag::factory()->create(['type' => Tag::TYPE_WARNA, 'code' => 'BLACKWHITE', 'name' => 'BLACKWHITE']);

        expect($this->builder->buildName(
            'ELBOW STRAP - BLACKWHITE (ELBOWSUPPORT-02)',
            $warna,
            $this->allSizeTag,
        ))->toBe('ELBOW STRAP - BLACKWHITE');

        expect($this->builder->buildName(
            'ELBOW STRAP',
            $warna,
            $this->sizeTag,
        ))->toBe('ELBOW STRAP - BLACKWHITE - S');
    });

    it('fits stored group names to the production varchar(255) column', function () {
        $long = str_repeat('A', 300);

        expect(mb_strlen($long))->toBeGreaterThan(ItemIdentityBuilder::GROUP_NAME_MAX_LENGTH)
            ->and(mb_strlen($this->builder->fitStoredGroupName($long)))->toBe(ItemIdentityBuilder::GROUP_NAME_MAX_LENGTH);
    });

    it('allows colliding asset group names without a uniqueness suffix', function () {
        \App\Models\ItemGroup::factory()->create([
            'master' => 'ELBOWSTRAP-01',
            'variant' => 'BLACKWHITE',
            'name' => 'ELBOW STRAP',
        ]);

        $name = $this->builder->uniqueStoredGroupName(
            'ELBOW STRAP',
            'ELBOWSUPPORT-02',
            'BLACKWHITE',
        );

        expect($name)->toBe('ELBOW STRAP');
    });

    it('keeps the preferred name when the same master and variant already own it', function () {
        \App\Models\ItemGroup::factory()->create([
            'master' => 'ELBOWSUPPORT-02',
            'variant' => 'BLACKWHITE',
            'name' => 'ELBOW STRAP',
        ]);

        expect($this->builder->uniqueStoredGroupName(
            'ELBOW STRAP',
            'ELBOWSUPPORT-02',
            'BLACKWHITE',
        ))->toBe('ELBOW STRAP');
    });
});

describe('findCanonicalGroup manufactured TYPE', function () {
    it('does not reuse a colorway that mixes another TYPE family', function () {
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

        $mixedGroup = \App\Models\ItemGroup::factory()->create([
            'master' => 'CI00021',
            'variant' => '01',
        ]);

        $cpj = Item::factory()->create([
            'group_id' => $mixedGroup->id,
            'pcode' => 'CI00021-01',
            'code' => 'CPJCI0002101S',
        ]);
        $cpj->tags()->attach($cpjTag->id);

        $c78 = Item::factory()->create([
            'group_id' => $mixedGroup->id,
            'pcode' => 'CI00021-01',
            'code' => 'C78CI0002101S',
        ]);
        $c78->tags()->attach($c78Tag->id);

        expect($this->builder->findCanonicalGroup('CI00021', '01', 'CPJ'))->toBeNull()
            ->and($this->builder->findCanonicalGroup('CI00021', '01', 'C78'))->toBeNull()
            ->and($this->builder->manufacturedTypeCodesInGroup($mixedGroup))->toBe(['CPJ', 'C78']);
    });
});

describe('parent grouping', function () {
    it('builds manufactured parent key and label', function () {
        $group = \App\Models\ItemGroup::factory()->create([
            'master' => 'CX93024',
            'variant' => '05',
            'name' => 'RUNNING SHIRT',
        ]);

        $item = Item::factory()->create([
            'group_id' => $group->id,
            'type' => ItemType::ITEM,
            'pcode' => 'CX93024-05',
            'code' => 'AJD-CX93024-05-S',
        ]);
        $item->tags()->attach($this->typeTag->id);

        expect($this->builder->itemParentKey($item))->toBe('1:AJD:CX93024');
        expect($this->builder->itemParentLabel($item))->toBe('AJD CX93024');
    });

    it('builds asset lancar parent key and label', function () {
        $group = \App\Models\ItemGroup::factory()->create([
            'master' => 'GLOVE-01',
            'variant' => 'BLACK',
            'name' => 'BOXING GLOVE',
        ]);

        $item = Item::factory()->create([
            'group_id' => $group->id,
            'type' => ItemType::ASSET_LANCAR,
            'pcode' => 'GLOVE-01',
            'code' => 'GLOVE-01-BLACK-S',
        ]);
        $item->tags()->attach($this->warnaTag->id);

        expect($this->builder->itemParentKey($item))->toBe('2:GLOVE-01');
        expect($this->builder->itemParentLabel($item))->toBe('GLOVE-01');
    });
});

describe('Item SKU resolution', function () {
    it('finds items by canonical code', function () {
        $item = Item::factory()->create([
            'code' => 'AJD-CX90324-05-S',
            'legacy_code' => 'OLD-SKU-1',
        ]);

        expect(Item::findBySku('AJD-CX90324-05-S')?->id)->toBe($item->id);
    });

    it('finds items by legacy code', function () {
        $item = Item::factory()->create([
            'code' => 'AJD-CX90324-05-S',
            'legacy_code' => 'OLD-SKU-1',
        ]);

        expect(Item::findBySku('OLD-SKU-1')?->id)->toBe($item->id);
    });

    it('batch resolves mixed canonical and legacy skus', function () {
        $itemA = Item::factory()->create(['code' => 'NEW-A', 'legacy_code' => 'OLD-A']);
        $itemB = Item::factory()->create(['code' => 'NEW-B', 'legacy_code' => 'OLD-B']);

        $resolved = Item::findManyBySkus(['OLD-A', 'NEW-B']);

        expect($resolved->get('OLD-A')?->id)->toBe($itemA->id)
            ->and($resolved->get('NEW-B')?->id)->toBe($itemB->id);
    });

    it('prefers legacy_code match when another item still uses the same sku as code', function () {
        $stale = Item::factory()->create(['code' => 'ACCHJ0000601M', 'legacy_code' => '']);
        $converted = Item::factory()->create([
            'code' => 'ACC-HJ00006-01-M',
            'legacy_code' => 'ACCHJ0000601M',
        ]);

        expect(Item::findBySku('ACCHJ0000601M')?->id)->toBe($converted->id)
            ->and(Item::findManyBySkus(['ACCHJ0000601M'])->get('ACCHJ0000601M')?->id)->toBe($converted->id)
            ->and($stale->id)->not->toBe($converted->id);
    });
});

describe('warnaTagForItem', function () {
    it('resolves asset warna from item_group.variant when pivot tag is missing', function () {
        $group = \App\Models\ItemGroup::factory()->create([
            'master' => 'GLOVE-01',
            'variant' => 'BLUE',
        ]);

        $item = Item::factory()->create([
            'type' => ItemType::ASSET_LANCAR,
            'group_id' => $group->id,
            'pcode' => 'GLOVE-01',
            'code' => 'GLOVE-01-BLUE-S',
        ]);

        expect($this->builder->warnaTagForItem($item)?->id)->toBe($this->warnaTag->id);
    });
});
