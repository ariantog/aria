<?php

namespace App\Services;

use App\Enums\ItemBrand;
use App\Enums\ItemType;
use App\Models\Item;
use App\Models\ItemGroup;
use App\Models\ItemParentPrice;
use App\Models\Tag;
use App\Services\Items\ItemIdentityBuilder;
use App\Support\ItemCatalog;
use App\Support\ItemCatalogTitleForm;
use App\Support\ItemInventorySettings;
use App\Support\ItemPricing;
use App\Support\ItemProductTitle;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class ItemService
{
    public function __construct(
        protected ImageService $imageService,
        protected InventoryService $inventoryService,
        protected ItemIdentityBuilder $identityBuilder,
    ) {}

    /**
     * @throws Exception
     */
    public function update(int $id, object $input, array $tags, ?UploadedFile $file = null): Item
    {
        $inputType = $this->resolveItemType($input->type ?? ItemType::ITEM->value);

        return DB::transaction(function () use ($id, $input, $tags, $file, $inputType) {
            $item = Item::with(['group', 'tags'])->findOrFail($id);
            $sourceGroupId = (int) $item->group_id;
            $siblings = $sourceGroupId > 0
                ? Item::with('tags')
                    ->where('group_id', $sourceGroupId)
                    ->where('id', '!=', $item->id)
                    ->get()
                : collect();
            $pcode = $this->resolvePcodeForUpdate($item, $inputType, $input);

            try {
                $this->identityBuilder->validatePcode($inputType, $pcode);
            } catch (InvalidArgumentException $e) {
                throw new Exception($e->getMessage());
            }

            $input->pcode = $pcode;
            $currentTagIds = array_filter(explode(',', (string) $item->tag_ids));

            $tags = $this->sortTags($tags, $inputType);

            if (empty($tags['types'])) {
                $tags['types'] = Tag::whereIn('id', $currentTagIds)
                    ->where('type', Tag::TYPE_TYPE)
                    ->pluck('id')
                    ->toArray();
            }

            if (empty($tags['sizes'])) {
                $tags['sizes'] = Tag::whereIn('id', $currentTagIds)
                    ->where('type', Tag::TYPE_SIZE)
                    ->pluck('id')
                    ->toArray();
            }

            if (($inputType === ItemType::ITEM || $inputType === ItemType::ASSET_LANCAR) && empty($tags['warna'])) {
                $tags['warna'] = Tag::whereIn('id', $currentTagIds)
                    ->where('type', Tag::TYPE_WARNA)
                    ->pluck('id')
                    ->toArray();
            }

            if ($inputType === ItemType::ASSET_LANCAR && empty($tags['warna'])) {
                $inferred = $this->identityBuilder->warnaTagForItem($item);
                if ($inferred) {
                    $tags['warna'] = [$inferred->id];
                }
            }

            $typeId = (int) ($tags['types'][0] ?? 0);
            $sizeId = (int) ($tags['sizes'][0] ?? 0);
            $warnaId = (int) ($tags['warna'][0] ?? 0);

            $typeTag = Tag::find($typeId);
            $sizeTag = Tag::find($sizeId);
            $warnaTag = $warnaId ? Tag::find($warnaId) : null;

            $pcode = strtoupper(trim((string) $input->pcode));
            $catalogTab = $this->normalizeCatalogTab($input->catalog_tab ?? null);
            $catalogInput = $this->inputForCatalogScope($input, $catalogTab);
            $groupName = $this->groupNameFromInput($catalogInput, $inputType, $pcode, $item->group, $item);
            $group = $this->resolveGroup($inputType, $pcode, $groupName, $warnaTag, $catalogInput, $item, $typeTag);

            if ($catalogTab === 'colorway' && $this->userClearedColorwayProductName($catalogInput)) {
                $this->clearColorwayTitleOverrides($group);
                $group->name = '';
                $group->save();
            }

            $this->applyItemIdentity(
                $item,
                $inputType,
                $pcode,
                $group,
                $typeTag,
                $warnaTag,
                $sizeTag,
                $input,
                isUpdate: true,
                productName: $catalogTab === 'colorway' ? $groupName : null,
            );

            $item->group_id = $group->id;
            $tagIds = $this->collectTagIds($tags, $typeId, $sizeId, $warnaId ?: null);
            $item->tag_ids = implode(',', $tagIds);
            $item->save();
            $item->tags()->sync($tagIds);

            if ($catalogTab === 'colorway') {
                $this->persistGroupCatalogAttributes($group, $item, $catalogInput, $typeTag);
            }

            $this->persistItemLocalAttributes($item, $input);
            $this->persistItemOngkir($item, $input);
            $this->applyInventorySettings($item, $input);
            $this->persistItemPricing($item, $input, forCreate: false);
            $item->save();

            foreach ($siblings as $sibling) {
                $this->applySharedUpdateToSibling(
                    $sibling,
                    $catalogInput,
                    $inputType,
                    $pcode,
                    $group,
                    $typeTag,
                    $warnaTag,
                    $tags,
                    $typeId,
                    $warnaId ?: null,
                    $groupName,
                    $catalogTab,
                );
            }

            $this->syncItemNamesForGroup($group->fresh());

            if ($file) {
                $this->imageService->saveImage($group, $file);
            }

            return $item->fresh(['group', 'tags']);
        });
    }

    /**
     * Update shared catalog fields on one colorway and per-SKU price / cost / restock threshold.
     *
     * Pcode changes are applied to every SKU in the colorway. Shared tags (type, warna, jahit)
     * apply to every item; each SKU keeps its own size tag.
     *
     * @param  list<array{id: int, price?: mixed, cost?: mixed, restock_urgent_threshold?: mixed}>  $itemRows
     *
     * @throws Exception
     */
    public function updateColorway(
        ItemGroup $group,
        object $input,
        array $itemRows,
        array $newItemRows = [],
        ?UploadedFile $file = null,
    ): ItemGroup {
        return DB::transaction(function () use ($group, $input, $itemRows, $newItemRows, $file) {
            $items = Item::with('tags')->where('group_id', $group->id)->get();
            $sample = $items->first();

            if (! $sample) {
                throw new Exception('Colorway has no items.');
            }

            $itemType = $this->resolveItemType($sample->type);
            $pcode = strtoupper(trim((string) $sample->pcode));
            $pcodeAtStart = $pcode;
            $typeTag = $sample->tags->firstWhere('type', Tag::TYPE_TYPE);

            if (property_exists($input, 'pcode') && trim((string) ($input->pcode ?? '')) !== '') {
                $submittedPcode = $itemType === ItemType::ITEM
                    ? $this->identityBuilder->normalizeManufacturedPcode((string) $input->pcode)
                    : strtoupper(trim((string) $input->pcode));
                $this->identityBuilder->validatePcode($itemType, $submittedPcode);

                if ($submittedPcode !== $pcode) {
                    $group = $this->reidentityColorwayPcode($group, $items, $submittedPcode);
                    $items = Item::with('tags')->where('group_id', $group->id)->get();
                    $sample = $items->first() ?? $sample;
                    $pcode = $submittedPcode;
                    $typeTag = $sample->tags->firstWhere('type', Tag::TYPE_TYPE);
                }
            }

            if (isset($input->tags) && is_array($input->tags)) {
                $group = $this->applyColorwaySharedTags($input, $itemType, $pcode, $group, $items);
                $items = Item::with('tags')->where('group_id', $group->id)->get();
                $sample = $items->first() ?? $sample;
                $typeTag = $sample->tags->firstWhere('type', Tag::TYPE_TYPE);
            }

            if ($this->userClearedColorwayProductName($input)) {
                $this->clearColorwayTitleOverrides($group);
                $group->name = '';
                $group->save();

                if ($pcode !== $pcodeAtStart) {
                    $parent = ItemPricing::ensureParentForItem($sample->loadMissing(['group', 'tags']));
                    ItemProductTitle::syncParentProductNameById((int) $parent->id, '');
                }
            } else {
                $groupName = $this->groupNameFromInput($input, $itemType, $pcode, $group, $sample);
                $storedName = $this->identityBuilder->uniqueStoredGroupName(
                    $this->identityBuilder->storedGroupName(
                        $itemType,
                        $groupName,
                        $pcode,
                        (string) ($group->variant ?? ''),
                    ),
                    (string) ($group->master ?? ''),
                    (string) ($group->variant ?? ''),
                );

                $group->name = $storedName;
            }

            $group->save();

            $catalogAttributes = [
                'brand' => ItemCatalog::brand($sample),
                'genre' => ItemCatalog::genre($sample),
            ];

            if (isset($input->url)) {
                $catalogAttributes['url'] = $this->normalizeUrl($input->url);
            }

            ItemCatalog::applyToGroup($group, $catalogAttributes, $sample);

            $mirror = [
                'brand' => $catalogAttributes['brand'],
                'genre' => $catalogAttributes['genre'],
            ];

            foreach ($items as $item) {
                ItemCatalog::mirrorToItem($item, $mirror);
                $item->save();
            }

            $this->syncItemNamesForGroup($group->fresh());

            $itemsById = $items->keyBy('id');
            $groupName = trim((string) ($group->name ?? '')) !== ''
                ? (string) $group->name
                : $this->groupNameFromInput($input, $itemType, $pcode, $group, $sample);

            foreach ($itemRows as $row) {
                $itemId = (int) ($row['id'] ?? 0);
                $item = $itemsById->get($itemId);

                if (! $item) {
                    continue;
                }

                $this->applyColorwayMatrixRow(
                    $item,
                    $row,
                    $itemType,
                    $pcode,
                    $group,
                    $itemsById,
                );
            }

            if ($newItemRows !== []) {
                $this->assertUniqueColorwaySizeTags($itemsById, $newItemRows);

                foreach ($newItemRows as $row) {
                    $this->createColorwayMatrixItem(
                        $group,
                        $input,
                        $itemType,
                        $pcode,
                        $groupName,
                        $row,
                        $itemsById,
                    );
                }

                $this->syncItemNamesForGroup($group->fresh());
            }

            if ($file) {
                $this->imageService->saveImage($group, $file);
            }

            return $group->fresh();
        });
    }

    /**
     * Rename the product name on a group and regenerate display names for every item in it.
     */
    public function renameGroupProductName(ItemGroup $group, string $productName): ItemGroup
    {
        $productName = strtoupper(trim($productName));

        if ($productName === '') {
            throw new Exception('Product name is required.');
        }

        return DB::transaction(function () use ($group, $productName) {
            $sampleItem = $group->items()->first();
            $itemType = $sampleItem
                ? $this->resolveItemType($sampleItem->getAttributes()['type'] ?? $sampleItem->type)
                : ItemType::ITEM;
            $productName = $this->identityBuilder->productDisplayName(
                $itemType,
                $productName,
                (string) ($group->variant ?? ''),
                (string) ($group->master ?? ''),
            );
            $storedName = $this->identityBuilder->uniqueStoredGroupName(
                $this->identityBuilder->storedGroupName(
                    $itemType,
                    $productName,
                    (string) ($sampleItem?->pcode ?? ''),
                    (string) ($group->variant ?? ''),
                ),
                (string) ($group->master ?? ''),
                (string) ($group->variant ?? ''),
            );
            $group->name = $storedName;
            $group->save();

            $this->syncItemNamesForGroup($group);

            return $group->fresh();
        });
    }

    /**
     * Store parent product title and refresh SKU display names from catalog resolution.
     *
     * @param  list<int>  $groupIds
     */
    public function applyParentGroupProductName(
        int|string $parentId,
        string $productName,
        array $groupIds,
        bool $resetColorwayTitlesToInherit = false,
    ): void {
        $productName = strtoupper(trim($productName));

        if ($productName === '') {
            throw new Exception('Product name is required.');
        }

        $parentId = $this->resolveParentId($parentId);

        DB::transaction(function () use ($parentId, $productName, $groupIds, $resetColorwayTitlesToInherit): void {
            ItemProductTitle::syncParentProductNameById($parentId, $productName);

            ItemGroup::query()
                ->whereIn('id', $groupIds)
                ->update(['parent_id' => $parentId]);

            if ($resetColorwayTitlesToInherit) {
                foreach ($groupIds as $groupId) {
                    $group = ItemGroup::query()->find($groupId);

                    if ($group === null) {
                        continue;
                    }

                    $sampleItem = $group->items()->first();

                    if ($sampleItem === null) {
                        continue;
                    }

                    $itemType = $this->resolveItemType($sampleItem->getAttributes()['type'] ?? $sampleItem->type);
                    $pcode = strtoupper(trim((string) $sampleItem->pcode));
                    $group->name = $this->identityBuilder->uniqueStoredGroupName(
                        $this->identityBuilder->storedGroupName(
                            $itemType,
                            '',
                            $pcode,
                            (string) ($group->variant ?? ''),
                        ),
                        (string) ($group->master ?? ''),
                        (string) ($group->variant ?? ''),
                    );
                    if (Schema::hasColumn($group->getTable(), 'alias')) {
                        $group->alias = '';
                    }
                    $group->save();
                }

                if ($groupIds !== [] && ItemCatalog::itemColumnExists('alias')) {
                    Item::query()->whereIn('group_id', $groupIds)->update(['alias' => '']);
                }
            }

            foreach ($groupIds as $groupId) {
                $group = ItemGroup::query()->find($groupId);
                if ($group !== null) {
                    $this->syncItemNamesForGroup($group);
                }
            }
        });
    }

    /**
     * Store parent group descriptions. Colorways with their own text are kept unless reset is requested.
     *
     * @param  list<int>  $groupIds
     */
    public function applyParentGroupDescriptions(
        int|string $parentId,
        string $description,
        string $description2,
        array $groupIds,
        bool $resetColorwayDescriptionsToInherit = false,
    ): void {
        $parentId = $this->resolveParentId($parentId);

        DB::transaction(function () use (
            $parentId,
            $description,
            $description2,
            $groupIds,
            $resetColorwayDescriptionsToInherit,
        ): void {
            ItemCatalog::syncParentDescriptionsById($parentId, $description, $description2);

            ItemGroup::query()
                ->whereIn('id', $groupIds)
                ->update(['parent_id' => $parentId]);

            if (! $resetColorwayDescriptionsToInherit) {
                return;
            }

            foreach ($groupIds as $groupId) {
                $group = ItemGroup::query()->find($groupId);

                if ($group === null) {
                    continue;
                }

                ItemCatalog::resetDescriptionMirrorsForColorway($group);
            }
        });
    }

    /**
     * @param  array<string, array{scope?: mixed, value?: mixed}>  $pricingRows
     */
    public function applyParentGroupPricing(int|string $parentId, array $pricingRows, bool $cascadeOverrides = false): void
    {
        $parentId = $this->resolveParentId($parentId);

        DB::transaction(function () use ($parentId, $pricingRows, $cascadeOverrides): void {
            ItemPricing::applyForParent($parentId, $pricingRows, $cascadeOverrides);
        });
    }

    /**
     * Apply shared brand / genre (type tag) to every colorway group under a parent.
     *
     * @param  list<int>  $groupIds
     */
    public function applyParentGroupBrandGenre(array $groupIds, ?ItemBrand $brand, ?int $genreTagId): void
    {
        if ($groupIds === []) {
            return;
        }

        DB::transaction(function () use ($groupIds, $brand, $genreTagId): void {
            foreach ($groupIds as $groupId) {
                $group = ItemGroup::query()->with('items')->find($groupId);

                if ($group === null) {
                    continue;
                }

                $sample = $group->items->first();

                if ($sample === null) {
                    continue;
                }

                $pcode = strtoupper(trim((string) $sample->pcode));
                $attributes = [];

                if ($brand !== null) {
                    $attributes['brand'] = $brand;
                }

                if ($genreTagId !== null && $genreTagId > 0) {
                    $attributes['genre'] = $genreTagId;
                }

                if ($attributes === []) {
                    continue;
                }

                ItemCatalog::applyToGroup($group, $attributes, $sample);
                $group->loadMissing('parent');

                $mirror = [
                    'brand' => $attributes['brand'] ?? ItemCatalog::brand($sample),
                    'genre' => $attributes['genre'] ?? ItemCatalog::genre($sample),
                ];

                foreach ($group->items as $item) {
                    ItemCatalog::mirrorToItem($item, $mirror);
                    $item->save();
                }
            }
        });
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Item>  $items
     */
    /**
     * @param  \Illuminate\Support\Collection<int, Item>  $items
     *
     * @throws Exception
     */
    protected function applyColorwaySharedTags(
        object $input,
        ItemType $itemType,
        string $pcode,
        ItemGroup $group,
        $items,
    ): ItemGroup {
        $tags = $this->sortTags($input->tags, $itemType);

        if ($itemType === ItemType::ITEM && count($tags['warna']) !== 1) {
            throw new Exception('Select exactly one warna for this colorway.');
        }

        if ($itemType === ItemType::ASSET_LANCAR && empty($tags['warna'])) {
            $sample = $items->first();
            $inferred = $sample ? $this->identityBuilder->warnaTagForItem($sample) : null;
            if ($inferred) {
                $tags['warna'] = [$inferred->id];
            } else {
                throw new Exception('Please select a color (warna).');
            }
        }

        if ($itemType === ItemType::ASSET_LANCAR && empty($tags['types'])) {
            throw new Exception('Please select a type tag.');
        }

        if ($itemType === ItemType::ITEM && empty($tags['types'])) {
            throw new Exception('Please select a type (SKU prefix).');
        }

        if ($itemType === ItemType::ITEM && empty($tags['jahit'])) {
            throw new Exception('Please select a jahit tag.');
        }

        $typeId = (int) ($tags['types'][0] ?? 0);
        $warnaId = (int) ($tags['warna'][0] ?? 0);
        $typeTag = Tag::find($typeId);
        $warnaTag = $warnaId ? Tag::find($warnaId) : null;

        if (! $typeTag) {
            throw new Exception('Invalid type tag.');
        }

        if ($itemType === ItemType::ITEM && ! $warnaTag) {
            throw new Exception('Invalid warna tag.');
        }

        $sample = $items->first();
        $groupName = $this->groupNameFromInput($input, $itemType, $pcode, $group, $sample);
        $resolvedGroup = $group;
        $scopedInput = $input;

        foreach ($items as $item) {
            $sizeTag = $item->tags->firstWhere('type', Tag::TYPE_SIZE);
            if (! $sizeTag && (int) $item->size > 0) {
                $sizeTag = Tag::find((int) $item->size);
            }

            if ($itemType === ItemType::ASSET_LANCAR && ! $warnaTag) {
                continue;
            }

            try {
                $targetCode = $this->identityBuilder->buildCode($itemType, $pcode, $typeTag, $warnaTag, $sizeTag);
            } catch (InvalidArgumentException $e) {
                throw new Exception($e->getMessage());
            }

            if (Item::query()->whereSku($targetCode)->where('id', '!=', $item->id)->exists()) {
                throw new Exception("SKU {$targetCode} already exists.");
            }

            $resolvedGroup = $this->resolveGroup(
                $itemType,
                $pcode,
                $groupName,
                $warnaTag,
                $scopedInput,
                $item,
                $typeTag,
            );

            $itemInput = (object) [];
            $this->applyItemIdentity(
                $item,
                $itemType,
                $pcode,
                $resolvedGroup,
                $typeTag,
                $warnaTag,
                $sizeTag,
                $itemInput,
                isUpdate: true,
                productName: null,
            );

            $sizeId = (int) ($sizeTag?->id ?? 0);
            $tagIds = $this->collectTagIds($tags, $typeId, $sizeId, $warnaId ?: null);
            $item->group_id = $resolvedGroup->id;
            $item->tag_ids = implode(',', $tagIds);
            $item->save();
            $item->tags()->sync($tagIds);
        }

        $this->syncItemNamesForGroup($resolvedGroup->fresh());

        return $resolvedGroup->fresh();
    }

    protected function reidentityColorwayPcode(ItemGroup $group, $items, string $newPcode): ItemGroup
    {
        $sample = $items->first();

        if ($sample === null) {
            throw new Exception('Colorway has no items.');
        }

        $itemType = $this->resolveItemType($sample->type);
        $scopedInput = (object) [];
        $groupName = $this->groupNameFromInput($scopedInput, $itemType, $newPcode, $group, $sample);
        $resolvedGroup = $group;

        foreach ($items as $item) {
            $typeTag = $item->tags->firstWhere('type', Tag::TYPE_TYPE);
            $sizeTag = $item->tags->firstWhere('type', Tag::TYPE_SIZE);
            $warnaTag = $this->identityBuilder->warnaTagForItem($item);

            if ($itemType === ItemType::ASSET_LANCAR && ! $warnaTag) {
                continue;
            }

            try {
                $targetCode = $this->identityBuilder->buildCodeOrStored(
                    $itemType,
                    $newPcode,
                    $typeTag,
                    $warnaTag,
                    $sizeTag,
                    (string) $item->code,
                );
            } catch (InvalidArgumentException) {
                continue;
            }

            if (Item::query()->whereSku($targetCode)->where('id', '!=', $item->id)->exists()) {
                continue;
            }

            $resolvedGroup = $this->resolveGroup(
                $itemType,
                $newPcode,
                $groupName,
                $warnaTag,
                $scopedInput,
                $item,
                $typeTag,
            );

            $this->applyItemIdentity(
                $item,
                $itemType,
                $newPcode,
                $resolvedGroup,
                $typeTag,
                $warnaTag,
                $sizeTag,
                $scopedInput,
                isUpdate: true,
                productName: null,
            );

            $item->group_id = $resolvedGroup->id;
            $item->save();
        }

        $this->syncItemNamesForGroup($resolvedGroup->fresh());

        return $resolvedGroup->fresh();
    }

    /**
     * @throws Exception
     */
    public function create(object $input, array $tags, ?UploadedFile $file = null): bool
    {
        $inputType = $this->resolveItemType($input->type ?? ItemType::ITEM->value);

        try {
            $this->identityBuilder->validatePcode($inputType, (string) ($input->pcode ?? ''));
        } catch (InvalidArgumentException $e) {
            throw new Exception($e->getMessage());
        }

        $tags = $this->sortTags($tags, $inputType);
        $pcode = strtoupper(trim((string) $input->pcode));

        if ($inputType === ItemType::ASSET_LANCAR && ! empty($tags['types'])) {
            $typeTag = Tag::find((int) $tags['types'][0]);
            $submittedPcode = $pcode;
            $pcodeAlreadyExists = Item::query()
                ->where('type', ItemType::ASSET_LANCAR)
                ->whereRaw('UPPER(TRIM(pcode)) = ?', [$submittedPcode])
                ->exists();

            if (! $pcodeAlreadyExists) {
                $pcode = $this->identityBuilder->applyAssetTypePrefixToPcode($pcode, $typeTag);
                $input->pcode = $pcode;
            }
        }

        $catalogTab = trim((string) ($input->catalog_tab ?? '')) === ''
            ? 'group'
            : $this->normalizeCatalogTab($input->catalog_tab);
        $catalogInput = $this->inputForCatalogScope($input, $catalogTab);
        $groupName = $catalogTab === 'group'
            ? ($inputType === ItemType::ITEM
                ? $this->identityBuilder->normalizeManufacturedPcode($pcode)
                : strtoupper(trim($pcode)))
            : $this->groupNameFromInput($catalogInput, $inputType, $pcode);

        if ($inputType === ItemType::ITEM && count($tags['warna']) !== 1) {
            throw new Exception('Manufactured items require exactly one WARNA tag.');
        }

        if ($inputType === ItemType::ASSET_LANCAR && empty($tags['warna'])) {
            throw new Exception('Asset lancar requires at least one WARNA tag.');
        }

        if ($inputType === ItemType::ASSET_LANCAR && empty($tags['types'])) {
            throw new Exception('Asset lancar requires a TYPE tag.');
        }

        return DB::transaction(function () use ($input, $catalogInput, $catalogTab, $tags, $file, $inputType, $groupName, $pcode) {
            $totalCreated = 0;
            $pricedGroupIds = [];
            $parentCatalogSynced = [];
            $firstItemWithImage = null;
            $warnaIds = $tags['warna'];
            $typeLoops = ! empty($tags['types']) ? $tags['types'] : [0];

            foreach ($typeLoops as $typeId) {
                foreach ($warnaIds as $warnaId) {
                    foreach ($tags['sizes'] as $sizeId) {
                        $typeTag = (int) $typeId > 0 ? Tag::find((int) $typeId) : null;
                        $sizeTag = Tag::find((int) $sizeId);
                        $warnaTag = $warnaId ? Tag::find((int) $warnaId) : null;

                        $group = $this->resolveGroup(
                            $inputType,
                            $pcode,
                            $groupName,
                            $warnaTag,
                            $catalogInput,
                            null,
                            $typeTag,
                        );

                        $item = $this->createSingleItem(
                            $group,
                            $input,
                            $inputType,
                            $typeTag,
                            $warnaTag,
                            $sizeTag,
                            $tags,
                            (int) $typeId,
                            (int) $sizeId,
                            $warnaId ? (int) $warnaId : null,
                            $groupName,
                        );

                        if (! in_array($group->id, $pricedGroupIds, true)) {
                            $this->persistItemPricing($item, $input, forCreate: true, catalogTab: $catalogTab);
                            $pricedGroupIds[] = $group->id;
                        }

                        if ($catalogTab === 'group') {
                            $item->loadMissing('group');
                            $parentId = (int) ItemPricing::ensureParentForItem($item)->id;
                            if (! in_array($parentId, $parentCatalogSynced, true)) {
                                $this->persistParentCatalogOnCreate($group, $item, $input, $typeTag);
                                $parentCatalogSynced[] = $parentId;
                            }
                        } elseif ($catalogTab === 'colorway') {
                            $this->persistGroupCatalogAttributes($group, $item, $catalogInput, $typeTag);
                        }

                        $this->applySkuOverrides($item, $input);

                        if ($file) {
                            if (! $firstItemWithImage) {
                                $this->imageService->saveItemImage($item, $file);
                                $firstItemWithImage = $item;
                            } else {
                                $this->imageService->copyItemImage($firstItemWithImage, $item);
                            }
                        }

                        $totalCreated++;
                    }
                }
            }

            if ($totalCreated < 1) {
                throw new Exception('Must have at least one TYPE, SIZE and WARNA tag.');
            }

            return true;
        });
    }

    protected function createSingleItem(
        ItemGroup $group,
        object $input,
        ItemType $itemType,
        ?Tag $typeTag,
        ?Tag $warnaTag,
        ?Tag $sizeTag,
        array $tags,
        int $typeId,
        int $sizeId,
        ?int $warnaId,
        string $groupName,
    ): Item {
        $item = new Item;
        $item->type = $itemType;
        $item->group_id = $group->id;

        $this->applyItemIdentity(
            $item,
            $itemType,
            (string) $input->pcode,
            $group,
            $typeTag,
            $warnaTag,
            $sizeTag,
            $input,
            productName: $groupName,
        );

        $tagIds = $this->collectTagIds($tags, $typeId, $sizeId, $warnaId);
        $item->tag_ids = implode(',', $tagIds);
        $item->save();
        $item->tags()->sync($tagIds);
        $item->load('tags');
        $item->name = ItemProductTitle::buildDisplayName($item);
        $this->applyInventorySettings($item, $input);
        $item->save();

        $item->setRelation('group', $group);
        ItemPricing::ensureParentForItem($item);

        return $item;
    }

    protected function applyInventorySettings(Item $item, object $input): void
    {
        $type = $item->type instanceof ItemType ? $item->type : ItemType::coerce($item->type);
        if ($type === null) {
            return;
        }

        $item->track_inventory = ItemInventorySettings::resolveTrackInventory($type, $input, $item->exists ? $item : null);
        $item->allow_decimal_quantity = ItemInventorySettings::resolveAllowDecimalQuantity($type, $input, $item->exists ? $item : null);
    }

    protected function applyItemIdentity(
        Item $item,
        ItemType $itemType,
        string $pcode,
        ItemGroup $group,
        ?Tag $typeTag,
        ?Tag $warnaTag,
        ?Tag $sizeTag,
        object $input,
        bool $isUpdate = false,
        ?string $productName = null,
    ): void {
        $pcode = strtoupper(trim($pcode));
        $code = $this->identityBuilder->buildCode($itemType, $pcode, $typeTag, $warnaTag, $sizeTag);

        if (Item::query()->whereSku($code)->where('id', '!=', $item->id ?? 0)->exists()) {
            throw new Exception("SKU already exists: {$code}");
        }

        if ($isUpdate) {
            $this->preserveLegacyCode($item, $code);
        }

        if ($isUpdate && $productName === null) {
            $item->setRelation('group', $group);
            $displayName = ItemProductTitle::resolveBareTitle($item);
        } else {
            $displayName = $this->identityBuilder->productDisplayName(
                $itemType,
                $productName ?? (string) $group->name,
                (string) ($group->variant ?? ''),
                (string) ($group->master ?? ''),
            );
        }

        $item->pcode = $pcode;
        $item->code = $code;
        $item->name = $this->identityBuilder->buildItemDisplayName($itemType, $displayName, $warnaTag, $sizeTag);
        if (! $isUpdate) {
            $item->price = 0;
            $item->cost = 0;
            $item->cost_cnh = 0;
            $item->ongkir = 0;
        }
        $item->restock_urgent_threshold = $this->normalizeRestockUrgentThreshold(
            $input->restock_urgent_threshold ?? $item->restock_urgent_threshold
        );
        if (! $isUpdate) {
            $this->persistItemOngkir($item, $input);
        }
        $item->size = $sizeTag?->id ?? 0;
        $mirror = [
            'brand' => ItemBrand::fromPcode($pcode),
            'genre' => $typeTag?->id ?? 0,
        ];
        ItemCatalog::mirrorToItem($item, $mirror);
    }

    protected function resolveGroup(
        ItemType $type,
        string $pcode,
        string $groupName,
        ?Tag $warnaTag,
        object $input,
        ?Item $sourceItem = null,
        ?Tag $typeTag = null,
    ): ItemGroup {
        $pcode = $type === ItemType::ITEM
            ? $this->identityBuilder->normalizeManufacturedPcode($pcode)
            : strtoupper(trim($pcode));
        $groupMaster = $this->identityBuilder->groupMaster($type, $pcode);
        $variant = $this->identityBuilder->groupVariant($type, $pcode, $warnaTag);
        $storedName = $this->identityBuilder->uniqueStoredGroupName(
            $this->identityBuilder->storedGroupName($type, $groupName, $pcode, $variant),
            $groupMaster,
            $variant,
        );

        $manufacturedTypeCode = $this->manufacturedTypeCodeForResolve($type, $typeTag, $sourceItem);

        $group = $this->identityBuilder->findCanonicalGroup($groupMaster, $variant, $manufacturedTypeCode)
            ?? $this->reuseLeftoverColorwayGroup($sourceItem, $pcode, $groupMaster, $variant, $manufacturedTypeCode);

        if ($group) {
            $group->master = $groupMaster;
            $group->variant = $variant;
        } else {
            $group = ItemGroup::firstOrCreate(
                [
                    'master' => $groupMaster,
                    'variant' => $variant,
                ],
                [
                    'name' => $storedName,
                ],
            );
        }

        if (strtoupper(trim((string) $group->name)) !== strtoupper($storedName)) {
            $group->name = $storedName;
        }

        $group->save();

        return $group;
    }

    /**
     * Leftover colorways stored the slash pcode on item_group.master or name
     * (CX00122/03). Reuse that row when saving the hyphenated pcode so SKUs
     * stay on the same group instead of disappearing from the parent page.
     */
    protected function reuseLeftoverColorwayGroup(
        ?Item $sourceItem,
        string $pcode,
        string $groupMaster,
        string $variant,
        ?string $manufacturedTypeCode = null,
    ): ?ItemGroup {
        $group = $sourceItem?->group;

        if (! $group) {
            return null;
        }

        $normalizedMaster = $this->identityBuilder->normalizeManufacturedPcode((string) ($group->master ?? ''));
        $normalizedName = $this->identityBuilder->normalizeManufacturedPcode((string) ($group->name ?? ''));
        $normalizedItemPcode = $this->identityBuilder->normalizeManufacturedPcode((string) ($sourceItem->pcode ?? ''));
        $productionMaster = $this->identityBuilder->canonicalManufacturedMaster($groupMaster);

        if ($normalizedMaster === $pcode || $normalizedName === $pcode) {
            return $this->returnGroupIfTypeMatches($group, $manufacturedTypeCode);
        }

        if ($normalizedItemPcode === $pcode && (
            $normalizedMaster === ''
            || $normalizedMaster === $groupMaster
            || ($productionMaster !== null && $this->identityBuilder->canonicalManufacturedMaster((string) ($group->master ?? '')) === $productionMaster)
        )) {
            $groupVariant = strtoupper(trim((string) ($group->variant ?? '')));

            if ($groupVariant === '' || $groupVariant === $variant || $this->identityBuilder->normalizeManufacturedPcode($groupVariant) === $pcode) {
                return $this->returnGroupIfTypeMatches($group, $manufacturedTypeCode);
            }
        }

        return null;
    }

    protected function manufacturedTypeCodeForResolve(
        ItemType $type,
        ?Tag $typeTag,
        ?Item $sourceItem,
    ): ?string {
        if ($type !== ItemType::ITEM) {
            return null;
        }

        if ($typeTag !== null) {
            return strtoupper(trim((string) $typeTag->code));
        }

        if ($sourceItem === null) {
            return null;
        }

        $sourceItem->loadMissing(['tags' => fn ($q) => $q->where('type', Tag::TYPE_TYPE)]);

        return $this->identityBuilder->manufacturedTypeCode($sourceItem);
    }

    protected function returnGroupIfTypeMatches(?ItemGroup $group, ?string $manufacturedTypeCode): ?ItemGroup
    {
        if ($group === null) {
            return null;
        }

        if ($manufacturedTypeCode === null || $manufacturedTypeCode === '') {
            return $group;
        }

        return $this->identityBuilder->groupAcceptsManufacturedType($group, $manufacturedTypeCode)
            ? $group
            : null;
    }

    /**
     * Move a manufactured SKU onto a colorway row that matches its TYPE tag (CPJ vs C78, etc.).
     */
    public function relocateItemToCanonicalColorway(Item $item): ItemGroup
    {
        $item->loadMissing(['tags', 'group']);
        $itemType = $this->resolveItemType($item->type);

        if ($itemType !== ItemType::ITEM) {
            return $item->group ?? ItemGroup::query()->findOrFail((int) $item->group_id);
        }

        $typeTag = $item->tags->firstWhere('type', Tag::TYPE_TYPE);
        $warnaTag = $this->identityBuilder->warnaTagForItem($item);
        $pcode = (string) $item->pcode;
        $input = (object) [];
        $groupName = $this->groupNameFromInput($input, $itemType, $pcode, $item->group, $item);

        $group = $this->resolveGroup($itemType, $pcode, $groupName, $warnaTag, $input, $item, $typeTag);

        if ((int) $item->group_id !== (int) $group->id) {
            $item->group_id = $group->id;
            $item->save();
            ItemPricing::ensureParentForItem($item->fresh(['group', 'tags']));
        }

        return $group->fresh();
    }

    protected function groupNameFromInput(
        object $input,
        ItemType $type,
        string $pcode,
        ?ItemGroup $existing = null,
        ?Item $item = null,
    ): string {
        $productNameSubmitted = property_exists($input, 'product_name') || isset($input->product_name);
        $name = $productNameSubmitted
            ? trim((string) ($input->product_name ?? ''))
            : trim((string) ($input->alias ?? $input->name ?? ''));

        if ($name !== '' && ! $this->isPcodeLikeProductName($name, $pcode, $item)) {
            return $this->identityBuilder->productDisplayName(
                $type,
                $name,
                (string) ($existing?->variant ?? ''),
                (string) ($existing?->master ?? ''),
            );
        }

        if ($item !== null && $productNameSubmitted && $name === '') {
            return $type === ItemType::ITEM
                ? $this->identityBuilder->normalizeManufacturedPcode($pcode)
                : strtoupper(trim($pcode));
        }

        if ($item !== null && $existing !== null && ! $productNameSubmitted) {
            $existingStored = trim((string) ($existing->name ?? ''));
            if ($existingStored !== ''
                && ! ItemCatalogTitleForm::groupNameIsPlaceholder($type, $existingStored, $pcode, $existing, $this->identityBuilder)) {
                return $this->identityBuilder->productDisplayName(
                    $type,
                    $existingStored,
                    (string) ($existing->variant ?? ''),
                    (string) ($existing->master ?? ''),
                );
            }
        }

        // Create: inherit a custom title already stored for this pcode.
        // Update: an empty / pcode-like name means group.name tracks pcode.
        if ($item === null) {
            $fromPcode = $this->productNameForPcode($type, $pcode);

            if ($fromPcode !== null && ! $this->isPcodeLikeProductName($fromPcode, $pcode, null)) {
                return $fromPcode;
            }
        }

        if ($type === ItemType::ITEM || ($type === ItemType::ASSET_LANCAR && $item === null)) {
            return $type === ItemType::ITEM
                ? $pcode
                : strtoupper(trim($pcode));
        }

        $fallback = trim((string) ($existing?->name ?? ''));

        if ($fallback !== '') {
            return $this->identityBuilder->productDisplayName(
                $type,
                $fallback,
                (string) ($existing?->variant ?? ''),
                (string) ($existing?->master ?? ''),
            );
        }

        if ($item !== null) {
            $derived = $this->deriveLegacyAssetProductName($item);

            if ($derived !== '') {
                return $this->identityBuilder->productDisplayName($type, $derived, '', '');
            }
        }

        throw new Exception('Product name is required.');
    }

    /**
     * Bare product title already stored for this pcode, if any.
     */
    public function productNameForPcode(ItemType $type, string $pcode, ?int $excludeItemId = null): ?string
    {
        return $this->catalogHintsForPcode($type, $pcode, excludeItemId: $excludeItemId)['product_name'] ?? null;
    }

    /**
     * Shared colorway catalog hints from an existing pcode (title + group details).
     *
     * @return array{
     *     product_name: ?string,
     *     description: string,
     *     description2: string,
     *     url: string,
     *     reseller_price: float,
     * }|null
     */
    public function catalogHintsForPcode(
        ItemType $type,
        string $pcode,
        ?string $typeCode = null,
        bool $storedColorwayTitleOnly = false,
        ?int $excludeItemId = null,
    ): ?array {
        $pcode = strtoupper(trim($pcode));

        if ($pcode === '') {
            return null;
        }

        $normalizedPcode = $type === ItemType::ITEM
            ? $this->identityBuilder->normalizeManufacturedPcode($pcode)
            : $pcode;

        $item = Item::query()
            ->where('type', $type)
            ->where(function (Builder $query) use ($pcode, $normalizedPcode, $type) {
                $query->whereRaw('UPPER(TRIM(pcode)) = ?', [$pcode]);

                if ($type === ItemType::ITEM && $normalizedPcode !== $pcode) {
                    $query->orWhereRaw('UPPER(REPLACE(TRIM(pcode), "/", "-")) = ?', [$normalizedPcode]);
                }
            })
            ->when($excludeItemId !== null, fn (Builder $query) => $query->where('id', '!=', $excludeItemId))
            ->with(['group', 'tags'])
            ->orderByDesc('id')
            ->first();

        $catalog = $item !== null
            ? $this->catalogHintsFromItem($type, $pcode, $item)
            : null;

        if ($type === ItemType::ITEM && ! $storedColorwayTitleOnly) {
            $resolvedTypeCode = $this->normalizeManufacturedTypeCodeHint($typeCode)
                ?? ($item !== null ? $this->identityBuilder->manufacturedTypeCode($item) : null);

            $catalogProductName = $catalog['product_name'] ?? null;
            $needsParent = $catalog === null
                || $catalogProductName === null
                || $this->isPcodeLikeProductName((string) $catalogProductName, $normalizedPcode, $item);

            if ($needsParent) {
                $parent = $this->manufacturedParentCatalogHints($normalizedPcode, $resolvedTypeCode);

                if ($parent !== null) {
                    if ($catalog !== null
                        && $catalogProductName !== null
                        && $this->isPcodeLikeProductName((string) $catalogProductName, $normalizedPcode, $item)) {
                        $catalog['product_name'] = null;
                    }

                    $catalog = $catalog === null
                        ? $parent
                        : $this->mergeCatalogHints($catalog, $parent);
                }
            }
        }

        if ($storedColorwayTitleOnly && $catalog !== null) {
            $catalog['product_name'] = $this->normalizeStoredColorwayHintProductName(
                $type,
                $normalizedPcode,
                $catalog['product_name'] ?? null,
                $item,
            );
        }

        return $catalog;
    }

    protected function normalizeStoredColorwayHintProductName(
        ItemType $type,
        string $pcode,
        mixed $productName,
        ?Item $item,
    ): ?string {
        $productName = is_string($productName) ? trim($productName) : null;

        if ($productName === null || $productName === '') {
            return null;
        }

        if ($this->isPcodeLikeProductName($productName, $pcode, $item)) {
            return null;
        }

        if ($item?->group !== null
            && ItemCatalogTitleForm::groupNameIsPlaceholder(
                $type,
                (string) $item->group->name,
                $pcode,
                $item->group,
                $this->identityBuilder,
            )) {
            return null;
        }

        return $productName;
    }

    public function productNameIsPcodePlaceholder(ItemType $type, string $name, string $pcode, ?Item $item = null): bool
    {
        if ($type === ItemType::ITEM) {
            $pcode = $this->identityBuilder->normalizeManufacturedPcode($pcode);
        }

        return $this->isPcodeLikeProductName($name, $pcode, $item);
    }

    /**
     * @return array{
     *     product_name: ?string,
     *     description: string,
     *     description2: string,
     *     url: string,
     *     reseller_price: float,
     * }
     */
    protected function catalogHintsFromItem(ItemType $type, string $pcode, Item $item): array
    {
        $productName = null;
        $group = $item->group;
        $groupUsesPlaceholder = $group !== null
            && ItemCatalogTitleForm::groupNameIsPlaceholder(
                $type,
                (string) $group->name,
                $pcode,
                $group,
                $this->identityBuilder,
            );

        if ($group !== null && ! $groupUsesPlaceholder) {
            $fromGroup = $this->identityBuilder->productDisplayName(
                $type,
                (string) $group->name,
                (string) ($group->variant ?? ''),
                (string) ($group->master ?? ''),
            );

            if ($fromGroup !== '' && $fromGroup !== $pcode) {
                $productName = $fromGroup;
            }
        }

        if ($productName === null && $group === null) {
            $fromItem = $type === ItemType::ASSET_LANCAR
                ? $this->deriveLegacyAssetProductName($item)
                : strtoupper(trim(explode(' - ', (string) $item->name, 2)[0]));

            if ($fromItem !== '' && $fromItem !== $pcode) {
                $productName = $this->identityBuilder->productDisplayName($type, $fromItem, '', '');
            }
        }

        if ($type === ItemType::ITEM
            && $productName !== null
            && $this->isPcodeLikeProductName($productName, $pcode, $item)) {
            $productName = null;
        }

        return [
            'product_name' => $productName,
            'description' => $group
                ? trim((string) ($group->description ?? ''))
                : ItemCatalog::description($item),
            'description2' => $group
                ? trim((string) ($group->description2 ?? ''))
                : ItemCatalog::description2($item),
            'url' => $group
                ? trim((string) ($group->url ?? ''))
                : '',
            'price' => ItemPricing::resolve($item, 'price'),
            'reseller_price' => ItemPricing::resolve($item, 'reseller_price'),
            'cost' => ItemPricing::resolve($item, 'cost'),
            'cost_cnh' => ItemPricing::resolve($item, 'cost_cnh'),
        ];
    }

    /**
     * @param  array{
     *     product_name: ?string,
     *     description: string,
     *     description2: string,
     *     url: string,
     *     reseller_price: float,
     * }  $primary
     * @param  array{
     *     product_name: ?string,
     *     description: string,
     *     description2: string,
     *     url: string,
     *     reseller_price: float,
     * }  $fallback
     * @return array{
     *     product_name: ?string,
     *     description: string,
     *     description2: string,
     *     url: string,
     *     reseller_price: float,
     * }
     */
    protected function mergeCatalogHints(array $primary, array $fallback): array
    {
        if (($primary['product_name'] ?? null) === null && ($fallback['product_name'] ?? null) !== null) {
            $primary['product_name'] = $fallback['product_name'];
        }

        foreach (['description', 'description2', 'url'] as $field) {
            if (trim((string) ($primary[$field] ?? '')) === '' && trim((string) ($fallback[$field] ?? '')) !== '') {
                $primary[$field] = $fallback[$field];
            }
        }

        foreach (['price', 'reseller_price', 'cost', 'cost_cnh'] as $moneyField) {
            if ((float) ($primary[$moneyField] ?? 0) === 0.0 && (float) ($fallback[$moneyField] ?? 0) !== 0.0) {
                $primary[$moneyField] = $fallback[$moneyField];
            }
        }

        return $primary;
    }

    /**
     * @return array{
     *     product_name: ?string,
     *     description: string,
     *     description2: string,
     *     url: string,
     *     price: float,
     *     reseller_price: float,
     *     cost: float,
     *     cost_cnh: float,
     * }|null
     */
    protected function catalogHintsFromParentPriceRecord(string $parentKey): ?array
    {
        $record = ItemParentPrice::query()->where('parent_key', $parentKey)->first();

        if ($record === null) {
            return null;
        }

        $productName = trim((string) ($record->product_name ?? ''));
        $price = (float) ($record->price ?? 0);
        $resellerPrice = (float) ($record->reseller_price ?? 0);
        $cost = (float) ($record->cost ?? 0);
        $costCnh = (float) ($record->cost_cnh ?? 0);

        if ($productName === ''
            && $price === 0.0
            && $resellerPrice === 0.0
            && $cost === 0.0
            && $costCnh === 0.0) {
            return null;
        }

        return [
            'product_name' => $productName !== '' ? $productName : null,
            'description' => '',
            'description2' => '',
            'url' => '',
            'price' => $price,
            'reseller_price' => $resellerPrice,
            'cost' => $cost,
            'cost_cnh' => $costCnh,
        ];
    }

    protected function normalizeManufacturedTypeCodeHint(?string $typeCode): ?string
    {
        $typeCode = strtoupper(trim((string) $typeCode));

        if ($typeCode === '' || $typeCode === '???' || $typeCode === 'UNK') {
            return null;
        }

        return $typeCode;
    }

    /**
     * Product title and shared catalog from sibling colorways under the same production master (e.g. CX00122).
     *
     * @return array{
     *     product_name: ?string,
     *     description: string,
     *     description2: string,
     *     url: string,
     *     reseller_price: float,
     * }|null
     */
    protected function manufacturedParentCatalogHints(string $pcode, ?string $typeCode = null): ?array
    {
        $master = $this->identityBuilder->canonicalManufacturedMaster($pcode);

        if ($master === null) {
            return null;
        }

        $recordHints = $typeCode !== null
            ? $this->catalogHintsFromParentPriceRecord(
                ItemType::ITEM->value.':'.$typeCode.':'.$master,
            )
            : null;

        $groups = collect();
        $productName = null;
        $typeScopes = $typeCode !== null ? [$typeCode, null] : [null];

        foreach ($typeScopes as $scope) {
            $groups = $this->manufacturedGroupsForParentMaster($master, $scope);

            if ($groups->isEmpty()) {
                continue;
            }

            $productName = $this->resolveManufacturedParentProductName($groups, $master, $pcode);

            if ($productName !== null) {
                break;
            }
        }

        if ($groups->isEmpty()) {
            return $recordHints;
        }

        $description = $this->firstNonEmptyGroupField($groups, 'description');
        $description2 = $this->firstNonEmptyGroupField($groups, 'description2');
        $url = $this->firstNonEmptyGroupField($groups, 'url');
        $resellerPrice = (float) $groups
            ->map(fn (ItemGroup $group) => (float) ($group->reseller_price ?? 0))
            ->filter(fn (float $value) => $value !== 0.0)
            ->first() ?? 0.0;

        if ($productName === null
            && $description === ''
            && $description2 === ''
            && $url === ''
            && $resellerPrice === 0.0) {
            return $recordHints;
        }

        $groupHints = [
            'product_name' => $productName,
            'description' => $description,
            'description2' => $description2,
            'url' => $url,
            'price' => 0.0,
            'reseller_price' => $resellerPrice,
            'cost' => 0.0,
            'cost_cnh' => 0.0,
        ];

        return $recordHints !== null
            ? $this->mergeCatalogHints($groupHints, $recordHints)
            : $groupHints;
    }

    /**
     * @return Collection<int, ItemGroup>
     */
    protected function manufacturedGroupsForParentMaster(string $master, ?string $typeCode = null): Collection
    {
        $query = ItemGroup::query()
            ->whereHas('items', fn (Builder $q) => $q
                ->where('type', ItemType::ITEM)
                ->whereNull('deleted_at'))
            ->where(function (Builder $outer) use ($master) {
                $outer->where(function (Builder $masterQuery) use ($master) {
                    $masterQuery->whereRaw('UPPER(TRIM(item_group.master)) = ?', [$master])
                        ->orWhereRaw("UPPER(REPLACE(TRIM(item_group.master), '/', '-')) = ?", [$master])
                        ->orWhereRaw("UPPER(REPLACE(TRIM(item_group.master), '/', '-')) LIKE ?", [$master.'-%'])
                        ->orWhereRaw("UPPER(REPLACE(TRIM(item_group.master), '/', '-')) LIKE ?", ['%-'.$master])
                        ->orWhereRaw("UPPER(REPLACE(TRIM(item_group.master), '/', '-')) LIKE ?", ['%-'.$master.'-%']);
                })->orWhereHas('items', function (Builder $itemQuery) use ($master) {
                    $itemQuery->where('type', ItemType::ITEM)
                        ->whereNull('deleted_at')
                        ->where(function (Builder $pcodeQuery) use ($master) {
                            $pcodeQuery->whereRaw('UPPER(REPLACE(TRIM(items.pcode), "/", "-")) LIKE ?', [$master.'-%'])
                                ->orWhereRaw('UPPER(REPLACE(TRIM(items.pcode), "/", "-")) = ?', [$master]);
                        });
                });
            });

        if ($typeCode !== null) {
            $query->whereHas('items', function (Builder $q) use ($typeCode) {
                $q->where(function (Builder $inner) use ($typeCode) {
                    $inner->whereHas('tags', fn (Builder $t) => $t
                        ->where('tags.type', Tag::TYPE_TYPE)
                        ->whereRaw('UPPER(tags.code) = ?', [$typeCode]))
                        ->orWhereRaw('UPPER(items.code) LIKE ?', [$typeCode.'-%']);
                });
            });
        }

        return $query->get();
    }

    /**
     * @param  Collection<int, ItemGroup>  $groups
     */
    protected function resolveManufacturedParentProductName(Collection $groups, string $master, string $pcode): ?string
    {
        $names = $groups
            ->map(fn (ItemGroup $group) => trim((string) ($group->name ?? '')))
            ->filter()
            ->unique()
            ->values();

        $preferred = $names->first(
            fn (string $name) => strtoupper($name) !== $master
                && strtoupper($name) !== strtoupper($pcode)
        );

        $raw = $preferred ?? $names->first();

        if ($raw === null || $raw === '') {
            return null;
        }

        $display = $this->identityBuilder->productDisplayName(
            ItemType::ITEM,
            $raw,
            '',
            $master,
        );

        if ($display === '' || strtoupper($display) === $master || strtoupper($display) === strtoupper($pcode)) {
            return null;
        }

        return $display;
    }

    /**
     * @param  Collection<int, ItemGroup>  $groups
     */
    protected function firstNonEmptyGroupField(Collection $groups, string $field): string
    {
        return (string) $groups
            ->map(fn (ItemGroup $group) => trim((string) ($group->{$field} ?? '')))
            ->filter(fn (string $value) => $value !== '')
            ->first() ?? '';
    }

    /**
     * Snapshot the previous SKU for Jubelio before code changes on edit
     * (manufactured items and asset lancar). Never overwrites an existing legacy_code.
     */
    protected function preserveLegacyCode(Item $item, string $newCode): void
    {
        if (trim((string) ($item->legacy_code ?? '')) !== '') {
            return;
        }

        $currentCode = strtoupper(trim((string) ($item->code ?? '')));
        $newCode = strtoupper(trim($newCode));

        if ($currentCode !== '' && $currentCode !== $newCode) {
            $item->legacy_code = $currentCode;
        }
    }

    /**
     * Derive pcode for legacy rows on update (e.g. asset lancar SKU not yet normalized).
     */
    protected function resolvePcodeForUpdate(Item $item, ItemType $type, object $input): string
    {
        $stored = strtoupper(trim((string) $item->pcode));

        if ($stored !== '') {
            if ($type === ItemType::ITEM) {
                return $this->identityBuilder->normalizeManufacturedPcode($stored);
            }

            try {
                $this->identityBuilder->validatePcode($type, $stored);

                return $stored;
            } catch (InvalidArgumentException) {
                // Fall through for legacy asset lancar rows.
            }
        }

        $pcode = strtoupper(trim((string) ($input->pcode ?? '')));

        if ($type === ItemType::ITEM && $pcode !== '') {
            $pcode = $this->identityBuilder->normalizeManufacturedPcode($pcode);
        }

        if ($pcode !== '') {
            try {
                $this->identityBuilder->validatePcode($type, $pcode);

                return $pcode;
            } catch (InvalidArgumentException) {
                // Fall through for legacy asset lancar rows.
            }
        }

        if ($type === ItemType::ASSET_LANCAR) {
            $derived = $this->identityBuilder->assetLancarParentPcode($item);
            $this->identityBuilder->validatePcode($type, $derived);

            return $derived;
        }

        if ($pcode !== '') {
            throw new Exception('pcode format invalid.');
        }

        throw new Exception('pcode is required');
    }

    protected function deriveLegacyAssetProductName(Item $item): string
    {
        $name = trim((string) $item->name);

        if ($name === '') {
            return $this->identityBuilder->assetLancarParentPcode($item);
        }

        if (str_contains($name, ' - ')) {
            return trim(explode(' - ', $name, 2)[0]);
        }

        return $name;
    }

    protected function syncItemNamesForGroup(ItemGroup $group): void
    {
        $this->syncParentProductNameFromGroup($group);

        $items = Item::with('tags')->where('group_id', $group->id)->get();

        foreach ($items as $item) {
            $item->name = ItemProductTitle::buildDisplayName($item);
            $item->save();
        }
    }

    protected function syncParentProductNameFromGroup(ItemGroup $group): void
    {
        $sample = $group->items()->first();
        if ($sample === null) {
            return;
        }

        $itemType = $this->resolveItemType($sample->getAttributes()['type'] ?? $sample->type);
        $pcode = strtoupper(trim((string) $sample->pcode));
        $storedName = trim((string) ($group->name ?? ''));

        if ($storedName === ''
            || $this->isPlaceholderProductName($itemType, $storedName, $pcode)
            || ItemCatalogTitleForm::groupNameIsPlaceholder($itemType, $storedName, $pcode, $group, $this->identityBuilder)) {
            return;
        }

        $title = $this->identityBuilder->productDisplayName(
            $itemType,
            $storedName,
            (string) ($group->variant ?? ''),
            (string) ($group->master ?? ''),
        );
        $parent = ItemPricing::ensureParentForItem($sample->loadMissing(['group', 'tags']));
        ItemProductTitle::syncParentProductNameById((int) $parent->id, $title);
    }

    /** Regenerate items.name for every SKU in a colorway from catalog + tags. */
    public function rebuildDisplayNamesForGroup(ItemGroup $group): void
    {
        $this->syncItemNamesForGroup($group);
    }

    public function isPlaceholderProductName(ItemType $type, string $groupName, string $pcode): bool
    {
        if ($type !== ItemType::ITEM) {
            return false;
        }

        return strtoupper(trim($groupName)) === strtoupper(trim($pcode));
    }

    protected function userClearedColorwayProductName(object $input): bool
    {
        if (! property_exists($input, 'product_name') && ! isset($input->product_name)) {
            return false;
        }

        return trim((string) ($input->product_name ?? '')) === '';
    }

    protected function clearColorwayTitleOverrides(ItemGroup $group): void
    {
        if (Schema::hasColumn($group->getTable(), 'alias')) {
            $group->alias = '';
        }

        if (ItemCatalog::itemColumnExists('alias')) {
            Item::query()->where('group_id', $group->id)->update(['alias' => '']);
        }
    }

    protected function normalizeCatalogTab(mixed $tab): string
    {
        $tab = is_string($tab) ? strtolower(trim($tab)) : '';

        return in_array($tab, ['size', 'colorway', 'group'], true) ? $tab : 'size';
    }

    /**
     * Whether the request object includes a catalog field (empty string is allowed).
     */
    protected function inputIncludes(object $input, string $field): bool
    {
        return property_exists($input, $field);
    }

    /**
     * Strip colorway-level catalog fields when the user saved from another catalog tab.
     */
    protected function inputForCatalogScope(object $input, string $catalogTab): object
    {
        if ($catalogTab === 'colorway') {
            return $input;
        }

        $scoped = clone $input;
        unset($scoped->product_name, $scoped->description, $scoped->description2, $scoped->url);

        return $scoped;
    }

    protected function collectTagIds(array $tags, int $typeId, int $sizeId, ?int $warnaId): array
    {
        $jahitTags = $tags['jahit'] ?? [];
        if (! is_array($jahitTags)) {
            $jahitTags = $jahitTags ? [$jahitTags] : [];
        }

        $tagIds = array_merge(
            $jahitTags,
            array_filter([$typeId, $sizeId, $warnaId]),
        );

        $tagIds = array_unique(array_filter($tagIds));
        sort($tagIds);

        return $tagIds;
    }

    protected function applySharedUpdateToSibling(
        Item $sibling,
        object $input,
        ItemType $itemType,
        string $pcode,
        ItemGroup $group,
        ?Tag $typeTag,
        ?Tag $warnaTag,
        array $tags,
        int $typeId,
        ?int $warnaId,
        string $groupName,
        string $catalogTab = 'size',
    ): void {
        $sizeTag = $sibling->tags->firstWhere('type', Tag::TYPE_SIZE);
        if (! $sizeTag && (int) $sibling->size > 0) {
            $sizeTag = Tag::find((int) $sibling->size);
        }

        $targetCode = $this->identityBuilder->buildCode($itemType, $pcode, $typeTag, $warnaTag, $sizeTag);

        if (Item::query()->whereSku($targetCode)->where('id', '!=', $sibling->id)->exists()) {
            return;
        }

        $siblingInput = clone $input;
        $siblingInput->price = $sibling->price;
        $siblingInput->cost = $sibling->cost;
        $siblingInput->restock_urgent_threshold = $sibling->restock_urgent_threshold;

        $sibling->group_id = $group->id;

        $this->applyItemIdentity(
            $sibling,
            $itemType,
            $pcode,
            $group,
            $typeTag,
            $warnaTag,
            $sizeTag,
            $siblingInput,
            isUpdate: true,
            productName: $catalogTab === 'colorway' ? $groupName : null,
        );

        $sizeId = (int) ($sizeTag?->id ?? 0);
        $tagIds = $this->collectTagIds($tags, $typeId, $sizeId, $warnaId);
        $sibling->tag_ids = implode(',', $tagIds);
        $sibling->save();
        $sibling->tags()->sync($tagIds);
    }

    protected function persistParentCatalogOnCreate(ItemGroup $group, Item $item, object $input, ?Tag $typeTag): void
    {
        $item->loadMissing(['group', 'tags']);
        $group->loadMissing('parent');

        $attributes = [
            'brand' => $item->brand instanceof ItemBrand
                ? $item->brand
                : ItemBrand::fromPcode((string) $item->pcode),
            'genre' => (int) ($typeTag?->id ?? $item->catalogGenre()),
        ];

        if ($this->inputIncludes($input, 'description')) {
            $attributes['description'] = $input->description;
        }

        if ($this->inputIncludes($input, 'description2')) {
            $attributes['description2'] = $input->description2;
        }

        if (isset($input->reseller_price)) {
            $attributes['reseller_price'] = $input->reseller_price;
        }

        if (isset($input->url)) {
            $attributes['url'] = $this->normalizeUrl($input->url);
        }

        $previousGroupText = [
            'description' => trim((string) ($group->parent?->description ?? $group->description ?? '')),
            'description2' => trim((string) ($group->parent?->description2 ?? $group->description2 ?? '')),
        ];

        ItemCatalog::applySharedCatalog($group, $item, $attributes);
        ItemCatalog::syncDescriptionMirrorsForGroup($group, $input, $item, $previousGroupText);

        if ($this->inputIncludes($input, 'product_name')) {
            $itemType = $this->resolveItemType($item->getAttributes()['type'] ?? $item->type);
            $pcode = strtoupper(trim((string) $item->pcode));
            $productName = trim((string) ($input->product_name ?? ''));

            if ($productName === '') {
                $productName = trim((string) ($this->productNameForPcode($itemType, $pcode, $item->id) ?? ''));
            }

            if ($productName !== '' && ! $this->isPcodeLikeProductName($productName, $pcode, $item)) {
                $parent = ItemPricing::ensureParentForItem($item);
                $title = $this->identityBuilder->productDisplayName(
                    $itemType,
                    $productName,
                    (string) ($group->variant ?? ''),
                    (string) ($group->master ?? ''),
                );
                ItemProductTitle::syncParentProductNameById((int) $parent->id, $title);
            }
        }

        $this->refreshItemDisplayNamesForGroup($group->refresh());
    }

    /** Regenerate items.name for SKUs in a colorway without syncing parent from group.name. */
    protected function refreshItemDisplayNamesForGroup(ItemGroup $group): void
    {
        $items = Item::with('tags')->where('group_id', $group->id)->get();

        foreach ($items as $item) {
            $item->name = ItemProductTitle::buildDisplayName($item);
            $item->save();
        }
    }

    protected function persistGroupCatalogAttributes(ItemGroup $group, Item $item, object $input, ?Tag $typeTag): void
    {
        $attributes = [
            'brand' => $item->brand instanceof ItemBrand
                ? $item->brand
                : ItemBrand::fromPcode((string) $item->pcode),
            'genre' => (int) ($typeTag?->id ?? $item->catalogGenre()),
        ];

        if ($this->inputIncludes($input, 'description')) {
            $attributes['description'] = $input->description;
        }

        if ($this->inputIncludes($input, 'description2')) {
            $attributes['description2'] = $input->description2;
        }

        if (isset($input->reseller_price)) {
            $attributes['reseller_price'] = $input->reseller_price;
        }

        if (isset($input->url)) {
            $attributes['url'] = $this->normalizeUrl($input->url);
        }

        $group->loadMissing('parent');
        $previousGroupText = [
            'description' => trim((string) ($group->parent?->description ?? $group->description ?? '')),
            'description2' => trim((string) ($group->parent?->description2 ?? $group->description2 ?? '')),
        ];

        ItemCatalog::applyToGroup($group, $attributes, $item);
        ItemCatalog::syncDescriptionMirrorsForGroup($group, $input, $item, $previousGroupText);
    }

    protected function persistItemPricing(Item $item, object $input, bool $forCreate = false, ?string $catalogTab = null): void
    {
        if (isset($input->pricing) && is_array($input->pricing)) {
            $pricingRows = [];
            foreach ($input->pricing as $field => $row) {
                if (! is_array($row)) {
                    continue;
                }

                $value = max(0, (float) ($row['value'] ?? 0));
                if ($value <= 0) {
                    continue;
                }

                $pricingRows[$field] = $row;
            }

            if ($pricingRows !== []) {
                ItemPricing::applyFormRows($item, $pricingRows);

                return;
            }
        }

        $legacyRows = [];
        $legacyScope = $forCreate
            ? $this->resolveCreatePricingScope($item, $catalogTab)
            : ItemPricing::SCOPE_SIZE;

        foreach (ItemPricing::FIELDS as $field) {
            if (! property_exists($input, $field) && ! isset($input->{$field})) {
                continue;
            }

            $value = max(0, (float) ($input->{$field} ?? 0));
            if ($value <= 0) {
                continue;
            }

            $legacyRows[$field] = [
                'scope' => $legacyScope,
                'value' => $value,
            ];
        }

        if ($legacyRows !== []) {
            ItemPricing::applyFormRows($item, $legacyRows);
        }

        if (! $forCreate && (property_exists($input, 'item_reseller_price') || isset($input->item_reseller_price))) {
            ItemPricing::apply(
                $item,
                'reseller_price',
                ItemPricing::SCOPE_SIZE,
                max(0, (float) ($input->item_reseller_price ?? 0)),
            );
        }
    }

    protected function resolveCreatePricingScope(Item $item, ?string $catalogTab = null): string
    {
        $item->loadMissing('group');
        $parentId = ItemPricing::parentIdForItem($item);

        if ($catalogTab === 'group') {
            return ItemPricing::parentGroupHasStoredPricing($parentId)
                ? ItemPricing::SCOPE_SIZE
                : ItemPricing::SCOPE_GROUP;
        }

        return ItemPricing::parentGroupHasStoredPricing($parentId)
            ? ItemPricing::SCOPE_SIZE
            : ItemPricing::SCOPE_COLORWAY;
    }

    protected function resolveParentId(int|string $parentIdOrKey, ?Item $sample = null): int
    {
        if (is_int($parentIdOrKey)) {
            return $parentIdOrKey;
        }

        $numeric = trim((string) $parentIdOrKey);
        if ($numeric !== '' && ctype_digit($numeric)) {
            return (int) $numeric;
        }

        $parentKey = (string) $parentIdOrKey;
        $existing = ItemParentPrice::query()->where('parent_key', $parentKey)->first();
        if ($existing !== null) {
            return (int) $existing->id;
        }

        if ($sample !== null) {
            return (int) ItemPricing::ensureParentForItem($sample->loadMissing(['group', 'tags']))->id;
        }

        $record = new ItemParentPrice;
        if (Schema::hasColumn($record->getTable(), 'parent_key')) {
            $record->parent_key = $parentKey;
        }
        $record->save();

        return (int) $record->id;
    }

    protected function persistItemLocalAttributes(Item $item, object $input): void
    {
        $attributes = [];

        if (property_exists($input, 'item_description') || isset($input->item_description)) {
            $attributes['description'] = strtoupper((string) ($input->item_description ?? ''));
        }

        if (property_exists($input, 'item_description2') || isset($input->item_description2)) {
            $attributes['description2'] = strtoupper((string) ($input->item_description2 ?? ''));
        }

        if ($attributes === []) {
            return;
        }

        ItemCatalog::mirrorToItem($item, $attributes);
    }

    protected function persistItemOngkir(Item $item, object $input): void
    {
        if (! property_exists($input, 'ongkir') && ! isset($input->ongkir)) {
            return;
        }

        $item->ongkir = max(0, (float) ($input->ongkir ?? 0));
    }

    protected function applySkuOverrides(Item $item, object $input): void
    {
        $overrides = $input->sku_overrides ?? null;
        if (! is_array($overrides)) {
            return;
        }

        $code = strtoupper(trim((string) $item->code));
        $row = $overrides[$code] ?? null;
        if (! is_array($row)) {
            return;
        }

        $local = [];

        $pricingRow = [];
        foreach (ItemPricing::FIELDS as $field) {
            if (! array_key_exists($field, $row) || $row[$field] === '' || $row[$field] === null) {
                continue;
            }

            $pricingRow[$field] = [
                'scope' => ItemPricing::SCOPE_SIZE,
                'value' => max(0, (float) $row[$field]),
            ];
        }

        if ($pricingRow !== []) {
            ItemPricing::applyFormRows($item, $pricingRow);
        }

        if (array_key_exists('description', $row)) {
            $local['description'] = strtoupper(trim((string) ($row['description'] ?? '')));
        }

        if (array_key_exists('description2', $row)) {
            $local['description2'] = strtoupper(trim((string) ($row['description2'] ?? '')));
        }

        if (array_key_exists('restock_urgent_threshold', $row) && $row['restock_urgent_threshold'] !== '' && $row['restock_urgent_threshold'] !== null) {
            $item->restock_urgent_threshold = $this->normalizeRestockUrgentThreshold($row['restock_urgent_threshold']);
        }

        if (array_key_exists('ongkir', $row) && $row['ongkir'] !== '' && $row['ongkir'] !== null) {
            $item->ongkir = max(0, (float) ($row['ongkir'] ?? 0));
        }

        if ($local !== []) {
            ItemCatalog::mirrorToItem($item, $local);
        }

        $item->save();
    }

    /**
     * Group name that is only the shared pcode (slash or hyphen form).
     */
    protected function isPcodeLikeProductName(string $name, string $pcode, ?Item $item): bool
    {
        $normalize = static fn (string $value): string => strtoupper(str_replace(['/', ' '], ['-', ''], trim($value)));
        $nameNorm = $normalize($name);
        $pcodeNorm = $normalize($pcode);

        foreach (array_filter([$pcode, (string) ($item?->pcode ?? '')]) as $candidate) {
            if ($nameNorm === $normalize((string) $candidate)) {
                return true;
            }
        }

        $master = $this->identityBuilder->canonicalManufacturedMaster($pcodeNorm);

        if ($master !== null && $nameNorm === $normalize($master)) {
            return true;
        }

        foreach (array_filter([$pcodeNorm, $normalize((string) ($item?->pcode ?? ''))]) as $candidate) {
            $candidateMaster = $this->identityBuilder->canonicalManufacturedMaster($candidate);

            if ($candidateMaster !== null && $nameNorm === $normalize($candidateMaster)) {
                return true;
            }
        }

        return $this->isPlaceholderProductName(
            $item?->type instanceof ItemType ? $item->type : ItemType::ITEM,
            $name,
            $pcodeNorm,
        );
    }

    protected function resolveBrand(string $pcode): ItemBrand
    {
        return ItemBrand::fromPcode($pcode);
    }

    protected function sortTags(array $tags, ItemType $type): array
    {
        $warna = $tags['warna'] ?? [];
        if (! is_array($warna)) {
            $warna = $warna !== null && $warna !== '' ? [$warna] : [];
        }

        $types = $tags['types'] ?? [];
        if (! is_array($types)) {
            $types = [$types];
        }

        $sizes = $tags['sizes'] ?? [];
        if (! is_array($sizes)) {
            $sizes = [$sizes];
        }

        if ($sizes === []) {
            $sizes = [0];
        }

        $jahit = $tags['jahit'] ?? [];
        if (! is_array($jahit)) {
            $jahit = $jahit ? [$jahit] : [];
        }

        return [
            'warna' => array_values(array_filter($warna)),
            'types' => array_values(array_filter($types)),
            'sizes' => array_values(array_filter($sizes)),
            'jahit' => array_values(array_filter($jahit)),
        ];
    }

    private function resolveItemType(mixed $value): ItemType
    {
        if ($value instanceof ItemType) {
            return $value;
        }

        return ItemType::tryFrom((int) $value) ?? ItemType::ITEM;
    }

    private function normalizeUrl(mixed $value): ?string
    {
        $url = trim((string) ($value ?? ''));

        return $url === '' ? null : $url;
    }

    private function normalizeRestockUrgentThreshold(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $threshold = (int) $value;

        return $threshold > 0 ? $threshold : null;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Item>  $siblingsById
     */
    protected function applyColorwayMatrixRow(
        Item $item,
        array $row,
        ItemType $itemType,
        string $pcode,
        ItemGroup $group,
        $siblingsById,
    ): void {
        if (array_key_exists('size_tag_id', $row)) {
            $this->reassignColorwayItemSizeTag(
                $item,
                (int) $row['size_tag_id'],
                $itemType,
                $pcode,
                $group,
                $siblingsById,
            );
        }

        if (array_key_exists('description', $row)) {
            $item->description = strtoupper(trim((string) ($row['description'] ?? '')));
        }

        if (array_key_exists('description2', $row)) {
            $item->description2 = strtoupper(trim((string) ($row['description2'] ?? '')));
        }

        if (array_key_exists('ongkir', $row)) {
            $item->ongkir = max(0, (float) ($row['ongkir'] ?? 0));
        }

        if (array_key_exists('restock_urgent_threshold', $row)) {
            $item->restock_urgent_threshold = $this->normalizeRestockUrgentThreshold(
                $row['restock_urgent_threshold']
            );
        }

        if (array_key_exists('price', $row)) {
            ItemPricing::apply($item, 'price', ItemPricing::SCOPE_SIZE, max(0, (float) ($row['price'] ?? 0)));
        }

        if (array_key_exists('cost', $row)) {
            ItemPricing::apply($item, 'cost', ItemPricing::SCOPE_SIZE, max(0, (float) ($row['cost'] ?? 0)));
        }

        if (array_key_exists('cost_cnh', $row)) {
            ItemPricing::apply($item, 'cost_cnh', ItemPricing::SCOPE_SIZE, max(0, (float) ($row['cost_cnh'] ?? 0)));
        }

        if (array_key_exists('reseller_price', $row)) {
            ItemPricing::apply($item, 'reseller_price', ItemPricing::SCOPE_SIZE, max(0, (float) ($row['reseller_price'] ?? 0)));
        }

        if (isset($row['pricing']) && is_array($row['pricing'])) {
            $pricingRows = [];
            foreach ($row['pricing'] as $field => $pricingRow) {
                if (! is_array($pricingRow)) {
                    continue;
                }

                $scope = (string) ($pricingRow['scope'] ?? ItemPricing::SCOPE_SIZE);
                $value = max(0, (float) ($pricingRow['value'] ?? 0));

                if ($scope !== ItemPricing::SCOPE_SIZE && $value <= 0) {
                    continue;
                }

                $pricingRows[$field] = [
                    'scope' => $scope,
                    'value' => $value,
                ];
            }

            if ($pricingRows !== []) {
                ItemPricing::applyFormRows($item, $pricingRows);
            }
        }

        $item->save();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Item>  $siblingsById
     */
    protected function createColorwayMatrixItem(
        ItemGroup $group,
        object $input,
        ItemType $itemType,
        string $pcode,
        string $groupName,
        array $row,
        $siblingsById,
    ): Item {
        $sizeTagId = (int) ($row['size_tag_id'] ?? 0);
        if ($sizeTagId <= 0) {
            throw new Exception('Each new size row requires a size tag.');
        }

        $sizeTag = Tag::find($sizeTagId);
        if (! $sizeTag || (int) $sizeTag->type !== Tag::TYPE_SIZE) {
            throw new Exception('Invalid size tag.');
        }

        $this->assertSizeTagAvailableInColorway($siblingsById, $sizeTagId);

        $sample = $siblingsById->first();
        if (! $sample) {
            throw new Exception('Colorway has no items.');
        }

        $tags = [
            'types' => $sample->tags->where('type', Tag::TYPE_TYPE)->pluck('id')->all(),
            'warna' => $sample->tags->where('type', Tag::TYPE_WARNA)->pluck('id')->all(),
            'jahit' => $sample->tags->where('type', Tag::TYPE_JAHIT)->pluck('id')->all(),
            'sizes' => [$sizeTagId],
        ];

        if (isset($input->tags) && is_array($input->tags)) {
            $tags = $this->sortTags($input->tags, $itemType);
            $tags['sizes'] = [$sizeTagId];
        }

        $typeId = (int) ($tags['types'][0] ?? 0);
        $warnaId = (int) ($tags['warna'][0] ?? 0);
        $typeTag = $typeId > 0 ? Tag::find($typeId) : null;
        $warnaTag = $warnaId > 0 ? Tag::find($warnaId) : null;

        $createInput = (object) [
            'pcode' => $pcode,
            'restock_urgent_threshold' => $row['restock_urgent_threshold'] ?? null,
        ];

        $item = $this->createSingleItem(
            $group,
            $createInput,
            $itemType,
            $typeTag,
            $warnaTag,
            $sizeTag,
            $tags,
            $typeId,
            $sizeTagId,
            $warnaId ?: null,
            $groupName,
        );

        $siblingsById->put($item->id, $item->load('tags'));

        $this->applyColorwayMatrixRow(
            $item,
            $row,
            $itemType,
            $pcode,
            $group,
            $siblingsById,
        );

        return $item;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Item>  $siblingsById
     * @param  list<array<string, mixed>>  $newItemRows
     */
    protected function assertUniqueColorwaySizeTags($siblingsById, array $newItemRows): void
    {
        $seen = [];
        foreach ($siblingsById as $item) {
            $sizeId = (int) ($item->tags->firstWhere('type', Tag::TYPE_SIZE)?->id ?? 0);
            if ($sizeId > 0) {
                $seen[$sizeId] = true;
            }
        }

        foreach ($newItemRows as $row) {
            $sizeTagId = (int) ($row['size_tag_id'] ?? 0);
            if ($sizeTagId <= 0) {
                throw new Exception('Each new size row requires a size tag.');
            }

            if (isset($seen[$sizeTagId])) {
                $tag = Tag::find($sizeTagId);
                $label = $tag?->code ?? (string) $sizeTagId;
                throw new Exception("Size {$label} is already used in this colorway.");
            }

            $seen[$sizeTagId] = true;
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Item>  $siblingsById
     */
    protected function assertSizeTagAvailableInColorway($siblingsById, int $sizeTagId): void
    {
        foreach ($siblingsById as $existing) {
            $existingSizeId = (int) ($existing->tags->firstWhere('type', Tag::TYPE_SIZE)?->id ?? 0);
            if ($existingSizeId === $sizeTagId) {
                $tag = Tag::find($sizeTagId);
                $label = $tag?->code ?? (string) $sizeTagId;
                throw new Exception("Size {$label} is already used in this colorway.");
            }
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Item>  $siblingsById
     */
    protected function reassignColorwayItemSizeTag(
        Item $item,
        int $sizeTagId,
        ItemType $itemType,
        string $pcode,
        ItemGroup $group,
        $siblingsById,
    ): void {
        if ($sizeTagId <= 0) {
            throw new Exception('Size is required for every SKU.');
        }

        $item->loadMissing('tags');
        $currentSizeId = (int) ($item->tags->firstWhere('type', Tag::TYPE_SIZE)?->id ?? 0);

        if ($currentSizeId === $sizeTagId) {
            return;
        }

        foreach ($siblingsById as $other) {
            if ((int) $other->id === (int) $item->id) {
                continue;
            }

            $otherSizeId = (int) ($other->tags->firstWhere('type', Tag::TYPE_SIZE)?->id ?? 0);
            if ($otherSizeId === $sizeTagId) {
                $tag = Tag::find($sizeTagId);
                $label = $tag?->code ?? (string) $sizeTagId;
                throw new Exception("Size {$label} is already used in this colorway.");
            }
        }

        $sizeTag = Tag::find($sizeTagId);
        if (! $sizeTag || (int) $sizeTag->type !== Tag::TYPE_SIZE) {
            throw new Exception('Invalid size tag.');
        }

        $typeTag = $item->tags->firstWhere('type', Tag::TYPE_TYPE);
        $warnaTag = $this->identityBuilder->warnaTagForItem($item);
        $typeId = (int) ($typeTag?->id ?? 0);
        $warnaId = (int) ($warnaTag?->id ?? 0);

        $tagIds = $this->collectTagIds(
            [
                'types' => $typeId > 0 ? [$typeId] : [],
                'warna' => $warnaId > 0 ? [$warnaId] : [],
                'jahit' => $item->tags->where('type', Tag::TYPE_JAHIT)->pluck('id')->all(),
                'sizes' => [$sizeTagId],
            ],
            $typeId,
            $sizeTagId,
            $warnaId ?: null,
        );

        $this->applyItemIdentity(
            $item,
            $itemType,
            $pcode,
            $group,
            $typeTag,
            $warnaTag,
            $sizeTag,
            (object) [],
            isUpdate: true,
        );

        $item->tag_ids = implode(',', $tagIds);
        $item->tags()->sync($tagIds);
        $item->load('tags');
    }
}
