<?php

namespace App\Services\Items;

use App\Enums\ItemType;
use App\Models\Item;
use App\Models\ItemGroup;
use App\Models\ItemParent;
use App\Models\ItemParentPrice;
use App\Models\Tag;
use App\Services\JubelioService;
use App\Support\ItemImageResolver;
use App\Support\ItemProductTitle;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ItemGroupHierarchyService
{
    private const SIZE_ORDER = ['S', 'M', 'L', 'XL', 'XXL'];

    /**
     * Stable HTML id for a color section on the parent group detail page.
     */
    public static function colorAnchorId(string $colorCode): string
    {
        $normalized = strtoupper(trim($colorCode));

        if ($normalized === '' || $normalized === '—') {
            return 'color-unknown';
        }

        $slug = strtolower(preg_replace('/[^A-Z0-9]+/', '-', $normalized));
        $slug = trim($slug, '-');

        return $slug !== '' ? 'color-'.$slug : 'color-unknown';
    }

    public function __construct(
        protected ItemIdentityBuilder $identityBuilder,
        protected JubelioService $jubelioService,
        protected ItemImageResolver $imageResolver,
    ) {}

    /**
     * @param  array{kode?: string, product_name?: string, desc?: string}  $filters
     */
    public function paginateParents(array $filters, int $perPage = 20): LengthAwarePaginator
    {
        $canonicalMasterSql = $this->canonicalParentMasterSql();

        $groupRowsQuery = ItemGroup::query()
            ->select([
                'item_group.id',
                'item_group.name',
                'item_group.description',
                DB::raw($canonicalMasterSql.' as canonical_master'),
            ])
            ->whereNotNull('item_group.master')
            ->where('item_group.master', '!=', '')
            ->when(! empty($filters['kode']), fn (Builder $q) => $q->where(
                'item_group.master',
                'like',
                '%'.$filters['kode'].'%'
            ))
            ->when(! empty($filters['product_name']), function (Builder $q) use ($filters) {
                $term = '%'.$filters['product_name'].'%';
                $groupIdsFromParentTitles = ItemParentPrice::query()
                    ->where('product_name', 'like', $term)
                    ->pluck('parent_key')
                    ->flatMap(fn (string $parentKey) => $this->groupIdsForParentKey($parentKey))
                    ->unique()
                    ->values()
                    ->all();

                $q->where(function (Builder $inner) use ($term, $groupIdsFromParentTitles) {
                    $inner->where('item_group.name', 'like', $term);

                    if ($groupIdsFromParentTitles !== []) {
                        $inner->orWhereIn('item_group.id', $groupIdsFromParentTitles);
                    }
                });
            })
            ->when(! empty($filters['desc']), function (Builder $q) use ($filters) {
                $term = '%'.$filters['desc'].'%';
                $groupIdsFromParentDescriptions = ItemParentPrice::query()
                    ->where(function (Builder $inner) use ($term) {
                        $inner->where('description', 'like', $term)
                            ->orWhere('description2', 'like', $term);
                    })
                    ->pluck('parent_key')
                    ->flatMap(fn (string $parentKey) => $this->groupIdsForParentKey($parentKey))
                    ->unique()
                    ->values()
                    ->all();

                $q->where(function (Builder $inner) use ($term, $groupIdsFromParentDescriptions) {
                    $inner->where('item_group.description', 'like', $term)
                        ->orWhere('item_group.description2', 'like', $term);

                    if ($groupIdsFromParentDescriptions !== []) {
                        $inner->orWhereIn('item_group.id', $groupIdsFromParentDescriptions);
                    }
                });
            });

        // Compute canonical_master per row first, then aggregate — MySQL ONLY_FULL_GROUP_BY
        // rejects GROUP BY on a CASE expression that references item_group.master when
        // Laravel wraps the grouped query for paginate count.
        $query = DB::query()
            ->fromSub($groupRowsQuery, 'grouped_item_group')
            ->leftJoin('items', function ($join) {
                $join->on('items.group_id', '=', 'grouped_item_group.id')
                    ->whereNull('items.deleted_at');
            })
            ->select([
                'grouped_item_group.canonical_master',
                DB::raw('MIN(grouped_item_group.name) as product_name'),
                DB::raw('MIN(grouped_item_group.description) as description'),
                DB::raw('MIN(grouped_item_group.id) as sample_group_id'),
                DB::raw('COUNT(DISTINCT grouped_item_group.id) as variant_count'),
                DB::raw('COUNT(DISTINCT items.id) as sku_count'),
            ])
            ->groupBy('grouped_item_group.canonical_master')
            ->orderByDesc(DB::raw('MAX(grouped_item_group.id)'));

        /** @var LengthAwarePaginator $paginator */
        $paginator = $query->paginate($perPage)->withQueryString();

        $sampleGroupIds = collect($paginator->items())->pluck('sample_group_id')->filter()->all();
        $samplesByGroupId = $this->sampleItemsByGroupId($sampleGroupIds);

        $rowsWithKeys = collect($paginator->items())->map(function ($row) use ($samplesByGroupId) {
            $master = (string) $row->canonical_master;
            $sample = $samplesByGroupId[$row->sample_group_id] ?? null;
            $isAsset = $this->isAssetMaster($master, $sample);
            $parentKey = $this->parentKeyForMaster($master, $sample, $isAsset);

            return [
                'row' => $row,
                'master' => $master,
                'sample' => $sample,
                'is_asset' => $isAsset,
                'parent_key' => $parentKey,
            ];
        });

        $parentCatalogTitles = ItemParentPrice::query()
            ->whereIn('parent_key', $rowsWithKeys->pluck('parent_key')->unique()->filter()->all())
            ->pluck('product_name', 'parent_key')
            ->map(fn (?string $name) => strtoupper(trim((string) $name)))
            ->all();

        $paginator->setCollection(
            $rowsWithKeys->map(function (array $wrapped) use ($parentCatalogTitles) {
                $row = $wrapped['row'];
                $master = $wrapped['master'];
                $sample = $wrapped['sample'];
                $isAsset = $wrapped['is_asset'];
                $parentKey = $wrapped['parent_key'];
                $label = $isAsset
                    ? $master
                    : trim(($sample ? $this->identityBuilder->manufacturedTypeCode($sample) : 'UNK').' '.$master);

                $parentId = $sample !== null
                    ? (int) ($sample->group?->parent_id ?? 0)
                    : 0;
                if ($parentId <= 0) {
                    $parentId = $this->parentIdForParentKey($parentKey) ?? 0;
                }

                return [
                    'parent_key' => $parentKey,
                    'parent_id' => $parentId,
                    'legacy_colorway_group_id' => (int) $row->sample_group_id,
                    'label' => $label,
                    'product_name' => $this->resolveListProductName(
                        (string) ($row->product_name ?? ''),
                        $master,
                        $isAsset,
                        (string) ($parentCatalogTitles[$parentKey] ?? ''),
                    ),
                    'description' => (string) ($row->description ?? ''),
                    'is_asset' => $isAsset,
                    'sku_count' => (int) $row->sku_count,
                    'variant_count' => (int) $row->variant_count,
                ];
            })
        );

        return $paginator;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function parentDetail(string $parentKey, bool $fetchJubelio = true): ?array
    {
        $groups = $this->groupsForParentKey($parentKey);
        if ($groups->isEmpty()) {
            return null;
        }

        $items = $groups->flatMap(fn (ItemGroup $group) => $group->items);
        if ($items->isEmpty()) {
            return null;
        }

        $sample = $items->first();
        $itemType = $sample->type;
        $label = $this->identityBuilder->itemParentLabel($sample);
        $parentRecord = ItemParent::query()->where('parent_key', $parentKey)->first();
        $productName = trim((string) ($parentRecord?->product_name ?? ''));
        if ($productName === '') {
            $productName = $this->resolveProductName($groups, $parentKey, $itemType);
        }
        $usesPlaceholder = $itemType === ItemType::ITEM
            && $productName !== ''
            && strtoupper($productName) === strtoupper($this->identityBuilder->manufacturedParentMaster($sample));

        $jubelioStocks = $fetchJubelio
            ? $this->jubelioService->fetchItemStocks(
                $items->pluck('jubelio_item_id')->filter(fn ($id) => (int) $id > 0)->unique()->values()->all()
            )
            : [];

        $colors = $this->buildColorSectionsFromGroups($groups, $jubelioStocks, $items);
        $warehouseBreakdown = $this->aggregateWarehouseBreakdown($items);

        $warehouseNames = array_column($warehouseBreakdown, 'name');

        $legacyParentId = $this->parentIdForParentKey($parentKey) ?? 0;

        return [
            'parent_id' => $legacyParentId,
            'parent_key' => $parentKey,
            'anchor_group_id' => (int) ($groups->min('id') ?? 0),
            'label' => $label,
            'item_type' => $itemType,
            'is_asset' => $itemType === ItemType::ASSET_LANCAR,
            'product_name' => $productName,
            'description' => trim((string) ($parentRecord?->description ?? '')) !== ''
                ? trim((string) $parentRecord->description)
                : \App\Support\ItemCatalog::parentDescriptionForKey($parentKey),
            'description2' => trim((string) ($parentRecord?->description2 ?? '')) !== ''
                ? trim((string) $parentRecord->description2)
                : \App\Support\ItemCatalog::parentDescription2ForKey($parentKey),
            'uses_placeholder' => $usesPlaceholder,
            'image_url' => $this->imageResolver->resolveUrlForGroups($groups),
            'group_ids' => $groups->pluck('id')->all(),
            'colors' => $colors,
            'total_warehouse_qty' => $this->sumWarehouseBreakdown($warehouseBreakdown),
            'warehouse_breakdown' => $warehouseBreakdown,
            'warehouse_names' => $warehouseNames,
        ];
    }

    /**
     * @return list<int>
     */
    public function groupIdsForParentKey(string $parentKey): array
    {
        return $this->groupsForParentKey($parentKey)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function parentIdForItem(Item $item): ?int
    {
        $item->loadMissing('group');

        $parentId = (int) ($item->group?->parent_id ?? 0);
        if ($parentId > 0) {
            return $parentId;
        }

        $resolved = $this->parentIdForParentKey($this->identityBuilder->itemParentKey($item));

        return $resolved !== null && $resolved > 0 ? $resolved : null;
    }

    /**
     * @deprecated Prefer {@see parentIdForItem()} — parent detail routes use item_parents.id.
     */
    public function anchorGroupIdForParentKey(string $parentKey): ?int
    {
        $parentId = $this->parentIdForParentKey($parentKey);

        return $parentId !== null && $parentId > 0 ? $parentId : null;
    }

    public function parentIdForParentKey(string $parentKey): ?int
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('item_parents')) {
            return null;
        }

        $parent = ItemParent::query()->where('parent_key', $parentKey)->orderBy('id')->first();

        if ($parent !== null) {
            return (int) $parent->id;
        }

        $group = $this->groupsForParentKey($parentKey)->first();

        return $group !== null && (int) $group->parent_id > 0
            ? (int) $group->parent_id
            : null;
    }

    public function groupBelongsToParentKey(ItemGroup $group, string $parentKey): bool
    {
        $parentKey = trim($parentKey);
        if ($parentKey === '') {
            return true;
        }

        $sample = $group->relationLoaded('items')
            ? $group->items->first(fn (Item $item) => $item->deleted_at === null)
            : null;

        if ($sample === null) {
            $sample = $group->items()
                ->whereNull('deleted_at')
                ->with(['tags' => fn ($q) => $q->where('type', Tag::TYPE_TYPE), 'group'])
                ->orderBy('id')
                ->first();
        } else {
            $sample->loadMissing(['tags' => fn ($q) => $q->where('type', Tag::TYPE_TYPE), 'group']);
        }

        if ($sample === null) {
            return false;
        }

        return $this->identityBuilder->itemParentKey($sample) === $parentKey;
    }

    /**
     * @param  list<int>  $groupIds
     * @return list<int>
     */
    public function filterGroupIdsBelongingToParent(int $parentId, array $groupIds): array
    {
        $parent = ItemParent::query()->find($parentId);
        $parentKey = trim((string) ($parent?->parent_key ?? ''));
        if ($parentKey === '' || $groupIds === []) {
            return $groupIds;
        }

        return array_values(array_filter(
            $groupIds,
            function (int $groupId) use ($parentKey) {
                $group = ItemGroup::query()
                    ->with([
                        'items' => fn ($q) => $q
                            ->whereNull('deleted_at')
                            ->with(['tags' => fn ($t) => $t->where('type', Tag::TYPE_TYPE)]),
                    ])
                    ->find($groupId);

                return $group !== null && $this->groupBelongsToParentKey($group, $parentKey);
            },
        ));
    }

    /**
     * @return \Illuminate\Support\Collection<int, ItemGroup>
     */
    public function groupsForParentId(int $parentId): Collection
    {
        if ($parentId <= 0) {
            return collect();
        }

        $parent = ItemParent::query()->find($parentId);
        $parentKey = trim((string) ($parent?->parent_key ?? ''));

        $byParentId = $this->colorwayGroupsQuery()
            ->where('parent_id', $parentId)
            ->orderBy('variant')
            ->get();

        if ($parentKey !== '') {
            $byParentId = $byParentId
                ->filter(fn (ItemGroup $group) => $this->groupBelongsToParentKey($group, $parentKey))
                ->values();
        }

        if ($parentKey === '') {
            return $byParentId;
        }

        $byKey = $this->groupsForParentKey($parentKey);
        if ($byKey->isEmpty()) {
            return $byParentId;
        }

        return $byParentId
            ->concat($byKey)
            ->unique('id')
            ->sortBy('variant')
            ->values();
    }

    /**
     * @return Builder<ItemGroup>
     */
    protected function colorwayGroupsQuery(): Builder
    {
        return ItemGroup::query()
            ->with([
                'items' => fn ($q) => $q
                    ->whereNull('deleted_at')
                    ->with([
                        'tags',
                        'warehouseItems' => fn ($wq) => $wq
                            ->forAvailableStock()
                            ->with('warehouse'),
                    ]),
            ]);
    }

    /**
     * @return list<int>
     */
    public function groupIdsForParentId(int $parentId): array
    {
        return $this->groupsForParentId($parentId)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function parentDetailForParent(ItemParent $parent, bool $fetchJubelio = true): ?array
    {
        $groups = $this->groupsForParentId((int) $parent->id);
        if ($groups->isEmpty()) {
            return null;
        }

        $parentKey = trim((string) ($parent->parent_key ?? ''));
        if ($parentKey !== '') {
            $groups = $groups
                ->map(function (ItemGroup $group) use ($parentKey) {
                    $filtered = $group->items->filter(
                        fn (Item $item) => $this->identityBuilder->itemParentKey($item) === $parentKey
                    )->values();
                    $group->setRelation('items', $filtered);

                    return $group;
                })
                ->filter(fn (ItemGroup $group) => $group->items->isNotEmpty())
                ->values();
        }

        $items = $groups->flatMap(fn (ItemGroup $group) => $group->items);
        if ($items->isEmpty()) {
            return null;
        }

        $sample = $items->first();
        $itemType = $sample->type;
        $label = $this->identityBuilder->itemParentLabel($sample);
        $productName = trim((string) ($parent->product_name ?? ''));
        if ($productName === '') {
            $productName = $this->resolveProductName($groups, (string) ($parent->parent_key ?? ''), $itemType);
        }
        $usesPlaceholder = $itemType === ItemType::ITEM
            && $productName !== ''
            && strtoupper($productName) === strtoupper($this->identityBuilder->manufacturedParentMaster($sample));

        $jubelioStocks = $fetchJubelio
            ? $this->jubelioService->fetchItemStocks(
                $items->pluck('jubelio_item_id')->filter(fn ($id) => (int) $id > 0)->unique()->values()->all()
            )
            : [];

        $colors = $this->buildColorSectionsFromGroups($groups, $jubelioStocks, $items);
        $warehouseBreakdown = $this->aggregateWarehouseBreakdown($items);
        $warehouseNames = array_column($warehouseBreakdown, 'name');

        return [
            'parent_id' => (int) $parent->id,
            'parent_key' => (string) ($parent->parent_key ?? ''),
            'anchor_group_id' => (int) ($groups->min('id') ?? 0),
            'label' => $label,
            'item_type' => $itemType,
            'is_asset' => $itemType === ItemType::ASSET_LANCAR,
            'product_name' => $productName,
            'description' => trim((string) ($parent->description ?? '')),
            'description2' => trim((string) ($parent->description2 ?? '')),
            'uses_placeholder' => $usesPlaceholder,
            'image_url' => $this->imageResolver->resolveUrlForGroups($groups),
            'group_ids' => $groups->pluck('id')->all(),
            'colors' => $colors,
            'total_warehouse_qty' => $this->sumWarehouseBreakdown($warehouseBreakdown),
            'warehouse_breakdown' => $warehouseBreakdown,
            'warehouse_names' => $warehouseNames,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function parentDetailForAnchorGroup(ItemGroup $anchorGroup, bool $fetchJubelio = true): ?array
    {
        $parentId = (int) $anchorGroup->parent_id;
        if ($parentId > 0) {
            $parent = ItemParent::query()->find($parentId);

            return $parent !== null
                ? $this->parentDetailForParent($parent, $fetchJubelio)
                : null;
        }

        $sample = $anchorGroup->items()
            ->whereNull('deleted_at')
            ->with(['tags', 'group'])
            ->orderBy('id')
            ->first();

        if ($sample === null) {
            return null;
        }

        $detail = $this->parentDetail($this->identityBuilder->itemParentKey($sample), $fetchJubelio);

        if ($detail !== null) {
            $detail['anchor_group_id'] = (int) $anchorGroup->id;
        }

        return $detail;
    }

    /**
     * @return array{label: string, warehouse_names: list<string>, rows: list<array<string, mixed>>}|null
     */
    public function exportPayload(string $parentKey): ?array
    {
        $detail = $this->parentDetail($parentKey);
        if ($detail === null) {
            return null;
        }

        $warehouseNames = $detail['warehouse_names'];
        $rows = [];

        foreach ($detail['colors'] as $color) {
            $itemRows = $color['has_sizes'] ? $color['size_rows'] : $color['no_size_items'];

            foreach ($itemRows as $row) {
                $warehouseQtys = array_fill_keys($warehouseNames, 0.0);

                foreach ($row['warehouses'] as $warehouse) {
                    $warehouseQtys[$warehouse['name']] = (float) $warehouse['quantity'];
                }

                $rows[] = [
                    'item_id' => $row['item_id'],
                    'item_name' => $row['name'],
                    'item_code' => $row['code'],
                    'color_code' => $color['code'],
                    'color_name' => $color['name'],
                    'color_pcode' => $color['pcode'] ?? '',
                    'size' => $row['size'],
                    'warehouse_qtys' => $warehouseQtys,
                    'aria_total' => (float) $row['warehouse_qty'],
                    'jubelio_on_hand' => $row['jubelio']['linked'] ? (float) $row['jubelio']['on_hand'] : null,
                    'jubelio_available' => $row['jubelio']['linked'] ? (float) $row['jubelio']['available'] : null,
                ];
            }
        }

        return [
            'label' => $detail['label'],
            'warehouse_names' => $warehouseNames,
            'rows' => $rows,
        ];
    }

    /**
     * @param  Collection<int, Item>  $items
     * @return list<array{name: string, quantity: float}>
     */
    protected function aggregateWarehouseBreakdown(Collection $items): array
    {
        $totals = [];

        foreach ($items as $item) {
            foreach ($item->warehouseItems as $warehouseItem) {
                $name = $warehouseItem->warehouse?->name ?? 'Warehouse #'.$warehouseItem->warehouse_id;
                $totals[$name] = ($totals[$name] ?? 0) + (float) $warehouseItem->quantity;
            }
        }

        ksort($totals);

        return collect($totals)
            ->map(fn (float $quantity, string $name) => [
                'name' => $name,
                'quantity' => $quantity,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  list<array{name: string, quantity: float}>  $breakdown
     */
    protected function sumWarehouseBreakdown(array $breakdown): float
    {
        return array_sum(array_column($breakdown, 'quantity'));
    }

    /**
     * Colorway groups that belong to this parent key (active SKUs only).
     *
     * @return Collection<int, ItemGroup>
     */
    public function groupsForParentKey(string $parentKey): Collection
    {
        $parts = explode(':', $parentKey);
        $itemType = ItemType::from((int) ($parts[0] ?? ItemType::ITEM->value));

        $query = ItemGroup::query()
            ->with([
                'items' => fn ($q) => $q
                    ->where('type', $itemType)
                    ->whereNull('deleted_at')
                    ->with([
                        'tags',
                        'warehouseItems' => fn ($wq) => $wq
                            ->forAvailableStock()
                            ->with('warehouse'),
                    ]),
            ])
            ->whereHas('items', fn (Builder $q) => $q->where('type', $itemType)->whereNull('deleted_at'));

        if ($itemType === ItemType::ASSET_LANCAR) {
            $master = strtoupper($parts[1] ?? '');
            $groupIdsFromItems = Item::query()
                ->where('type', ItemType::ASSET_LANCAR)
                ->whereNull('deleted_at')
                ->where(function (Builder $itemQuery) use ($master) {
                    $itemQuery->whereRaw('UPPER(TRIM(items.pcode)) = ?', [$master])
                        ->orWhereRaw('UPPER(items.code) LIKE ?', [$master.'-%']);
                })
                ->pluck('group_id')
                ->map(fn ($id) => (int) $id)
                ->filter(fn (int $id) => $id > 0)
                ->unique()
                ->values()
                ->all();

            $query->where(function (Builder $masterQuery) use ($master, $groupIdsFromItems) {
                $masterQuery->whereRaw('UPPER(TRIM(item_group.master)) = ?', [$master]);

                if ($groupIdsFromItems !== []) {
                    $masterQuery->orWhereIn('item_group.id', $groupIdsFromItems);
                }
            });
        } else {
            $typeCode = strtoupper($parts[1] ?? '');
            $master = $this->identityBuilder->canonicalManufacturedMaster((string) ($parts[2] ?? ''))
                ?? strtoupper((string) ($parts[2] ?? ''));
            $query->where(function (Builder $masterQuery) use ($master) {
                $masterQuery->whereRaw('UPPER(TRIM(item_group.master)) = ?', [$master])
                    ->orWhereRaw("UPPER(REPLACE(TRIM(item_group.master), '/', '-')) = ?", [$master])
                    ->orWhereRaw("UPPER(REPLACE(TRIM(item_group.master), '/', '-')) LIKE ?", [$master.'-%']);
            })
                ->whereHas('items', function (Builder $q) use ($typeCode) {
                    $q->where(function (Builder $inner) use ($typeCode) {
                        $inner->whereHas('tags', fn (Builder $t) => $t
                            ->where('tags.type', Tag::TYPE_TYPE)
                            ->whereRaw('UPPER(tags.code) = ?', [$typeCode]))
                            ->orWhereRaw('UPPER(items.code) LIKE ?', [$typeCode.'-%']);
                    });
                });
        }

        return $query->orderBy('variant')->get();
    }

    /**
     * @param  list<int>  $groupIds
     * @return array<int, Item>
     */
    protected function sampleItemsByGroupId(array $groupIds): array
    {
        if ($groupIds === []) {
            return [];
        }

        return Item::query()
            ->whereIn('group_id', $groupIds)
            ->whereNull('deleted_at')
            ->with([
                'tags' => fn ($q) => $q->where('type', Tag::TYPE_TYPE),
                'group',
            ])
            ->orderBy('id')
            ->get()
            ->unique('group_id')
            ->keyBy('group_id')
            ->all();
    }

    protected function isAssetMaster(string $master, ?Item $sample): bool
    {
        if ($sample) {
            return $sample->type === ItemType::ASSET_LANCAR;
        }

        return (bool) preg_match('/^[A-Za-z0-9]+-[A-Za-z0-9]+$/', $master)
            && ! preg_match('/^[A-Z]{2,3}[0-9]{5}$/i', $master);
    }

    protected function parentKeyForMaster(string $master, ?Item $sample, bool $isAsset): string
    {
        if ($isAsset) {
            return ItemType::ASSET_LANCAR->value.':'.strtoupper($master);
        }

        $typeCode = $sample
            ? $this->identityBuilder->manufacturedTypeCode($sample)
            : 'UNK';

        return ItemType::ITEM->value.':'.strtoupper($typeCode).':'.strtoupper($master);
    }

    protected function resolveListProductName(
        string $name,
        string $master,
        bool $isAsset,
        string $parentCatalogTitle = '',
    ): string {
        $parentCatalogTitle = strtoupper(trim($parentCatalogTitle));
        if ($parentCatalogTitle !== '') {
            return $parentCatalogTitle;
        }

        $name = trim($name);
        $masterUpper = strtoupper($master);

        if ($name === '' || strtoupper($name) === $masterUpper) {
            return $isAsset ? $master : '';
        }

        return $this->identityBuilder->productDisplayName(
            $isAsset ? ItemType::ASSET_LANCAR : ItemType::ITEM,
            $name,
            '',
            $master,
        );
    }

    /**
     * @param  Collection<int, ItemGroup>  $groups
     * @param  array<int, array<string, mixed>>  $jubelioStocks
     * @return list<array<string, mixed>>
     */
    protected function buildColorSectionsFromGroups(
        Collection $groups,
        array $jubelioStocks,
        Collection $allItems,
    ): array {
        $allSizeCodes = $this->orderedSizeCodes($allItems);
        $hasSizes = $allSizeCodes !== ['—'];

        $sections = $groups
            ->map(function (ItemGroup $group) use ($allSizeCodes, $hasSizes, $jubelioStocks) {
                $colorItems = $group->items;
                $sample = $colorItems->first();

                if (! $sample) {
                    return null;
                }

                $color = $this->identityBuilder->itemColorInfo($sample);

                $section = [
                    'code' => $color['code'],
                    'name' => $color['name'],
                    'anchor_id' => self::colorAnchorId($color['code']),
                    'pcode' => $sample->pcode,
                    'group_id' => $group->id,
                    'image_url' => $this->imageResolver->resolveUrlForGroup($group, $colorItems),
                    'has_sizes' => $hasSizes,
                    'warehouse_breakdown' => $this->aggregateWarehouseBreakdown($colorItems),
                    'in_warehouse_qty' => $colorItems->sum(fn (Item $item) => $item->warehouseItems->sum('quantity')),
                    'size_rows' => [],
                    'no_size_items' => [],
                ];

                if ($hasSizes) {
                    foreach ($allSizeCodes as $sizeCode) {
                        $item = $colorItems->first(
                            fn (Item $i) => ($this->identityBuilder->itemSizeCode($i) ?? '—') === $sizeCode
                        );

                        if (! $item) {
                            continue;
                        }

                        $item->setRelation('group', $group);
                        $section['size_rows'][] = $this->buildSizeRow($item, $sizeCode, $jubelioStocks);
                    }

                    $includedItemIds = collect($section['size_rows'])
                        ->pluck('item_id')
                        ->map(fn ($id) => (int) $id);

                    foreach ($colorItems as $item) {
                        if ($includedItemIds->contains((int) $item->id)) {
                            continue;
                        }

                        $sizeCode = $this->identityBuilder->itemSizeCode($item) ?? '—';
                        $item->setRelation('group', $group);
                        $section['size_rows'][] = $this->buildSizeRow($item, $sizeCode, $jubelioStocks);
                    }
                } else {
                    foreach ($colorItems as $item) {
                        $item->setRelation('group', $group);
                        $section['no_size_items'][] = $this->buildSizeRow($item, '—', $jubelioStocks);
                    }
                }

                return $section;
            })
            ->filter()
            ->values()
            ->all();

        return $this->mergeColorSectionsByCode($sections);
    }

    /**
     * @param  list<array<string, mixed>>  $sections
     * @return list<array<string, mixed>>
     */
    protected function mergeColorSectionsByCode(array $sections): array
    {
        $merged = [];

        foreach ($sections as $section) {
            $key = strtoupper((string) $section['code']).'|'.strtoupper((string) ($section['pcode'] ?? ''));

            if (! isset($merged[$key])) {
                $merged[$key] = $section;

                continue;
            }

            $existing = $merged[$key];
            $existing['size_rows'] = array_merge($existing['size_rows'], $section['size_rows']);
            $existing['no_size_items'] = array_merge($existing['no_size_items'], $section['no_size_items']);
            $existing['in_warehouse_qty'] = (float) $existing['in_warehouse_qty'] + (float) $section['in_warehouse_qty'];

            $breakdown = collect($existing['warehouse_breakdown'] ?? [])->keyBy('name');
            foreach ($section['warehouse_breakdown'] ?? [] as $row) {
                $name = $row['name'];
                $breakdown[$name] = [
                    'name' => $name,
                    'quantity' => (float) (($breakdown[$name]['quantity'] ?? 0) + $row['quantity']),
                ];
            }
            $existing['warehouse_breakdown'] = $breakdown->values()->all();

            if (($existing['image_url'] ?? '') === '' && ($section['image_url'] ?? '') !== '') {
                $existing['image_url'] = $section['image_url'];
            }

            $merged[$key] = $existing;
        }

        return collect($merged)->sortBy('code')->values()->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $jubelioStocks
     * @return array<string, mixed>
     */
    protected function buildSizeRow(Item $item, string $sizeCode, array $jubelioStocks): array
    {
        $base = $item->type === ItemType::ASSET_LANCAR ? '/assetlancar' : '/items';
        $jubelioId = (int) ($item->jubelio_item_id ?? 0);
        $jubelio = $jubelioId > 0 ? ($jubelioStocks[$jubelioId] ?? null) : null;

        return [
            'item_id' => $item->id,
            'code' => $item->code,
            'name' => $item->name,
            'size' => $sizeCode,
            'price' => $item->effectivePrice(),
            'show_url' => $base.'/'.$item->id,
            'warehouse_qty' => $item->warehouseItems->sum('quantity'),
            'warehouses' => $item->warehouseItems->map(fn ($wh) => [
                'name' => $wh->warehouse?->name ?? 'Warehouse #'.$wh->warehouse_id,
                'quantity' => (float) $wh->quantity,
            ])->values()->all(),
            'jubelio' => $jubelio ? [
                'linked' => true,
                'on_hand' => (float) ($jubelio['total_stocks']['on_hand'] ?? 0),
                'on_order' => (float) ($jubelio['total_stocks']['on_order'] ?? 0),
                'reserved' => (float) ($jubelio['total_stocks']['reserved'] ?? 0),
                'available' => (float) ($jubelio['total_stocks']['available'] ?? 0),
            ] : [
                'linked' => false,
                'on_hand' => null,
                'on_order' => null,
                'reserved' => null,
                'available' => null,
            ],
        ];
    }

    /**
     * @param  Collection<int, ItemGroup>  $groups
     */
    public function legacyParentProductName(Collection $groups, string $parentKey, ItemType $itemType): string
    {
        return $this->resolveProductName($groups, $parentKey, $itemType);
    }

    /**
     * @param  Collection<int, ItemGroup>  $groups
     */
    protected function resolveProductName(Collection $groups, string $parentKey, ItemType $itemType): string
    {
        $parentTitle = ItemProductTitle::parentProductNameForKey($parentKey);
        if ($parentTitle !== '') {
            return $parentTitle;
        }

        $realTitles = $groups
            ->map(function (ItemGroup $group) use ($itemType) {
                $storedName = trim((string) $group->name);
                if ($storedName === '') {
                    return null;
                }

                $sample = $group->items->first();
                if ($sample !== null) {
                    $pcode = (string) $sample->pcode;
                    if (ItemProductTitle::isPcodePlaceholderName($itemType, $storedName, $pcode)) {
                        return null;
                    }
                }

                return strtoupper(
                    $this->identityBuilder->productDisplayName(
                        $itemType,
                        $storedName,
                        (string) ($group->variant ?? ''),
                        (string) ($group->master ?? ''),
                    )
                );
            })
            ->filter()
            ->unique()
            ->values();

        if ($realTitles->count() === 1) {
            return (string) $realTitles->first();
        }

        if ($realTitles->isNotEmpty()) {
            return (string) $realTitles->first();
        }

        if ($itemType === ItemType::ITEM) {
            $parts = explode(':', $parentKey);

            return strtoupper($parts[2] ?? '');
        }

        $parentLabel = explode(':', $parentKey, 2)[1] ?? '';

        return strtoupper($parentLabel);
    }

    /**
     * @param  array<int, string>  $groupNames
     */
    protected function resolveProductNameFromNames(array $groupNames, string $parentKey, ItemType $itemType): string
    {
        $names = collect($groupNames)->filter()->unique()->values();

        if ($itemType === ItemType::ITEM) {
            $parts = explode(':', $parentKey);
            $master = strtoupper($parts[2] ?? '');

            $preferred = $names->first(
                fn (?string $name) => $name && strtoupper(trim($name)) !== $master
            );

            return $preferred ?? $names->first() ?? $master;
        }

        $parentLabel = explode(':', $parentKey, 2)[1] ?? '';

        $preferred = $names->first(
            fn (?string $name) => $name && strtoupper(trim($name)) !== strtoupper($parentLabel)
        );

        $raw = $preferred ?? $names->first() ?? $parentLabel;

        return $this->identityBuilder->productDisplayName(
            ItemType::ASSET_LANCAR,
            (string) $raw,
            '',
            $parentLabel,
        );
    }

    /**
     * @param  Collection<int, ItemGroup>  $groups
     */
    /**
     * @param  Collection<int, Item>  $items
     * @return list<string>
     */
    protected function orderedSizeCodes(Collection $items): array
    {
        $codes = $items
            ->map(fn (Item $item) => $this->identityBuilder->itemSizeCode($item))
            ->filter()
            ->unique()
            ->values();

        if ($codes->isEmpty()) {
            return ['—'];
        }

        return $codes
            ->sortBy(fn (string $code) => $this->sizeSortKey($code))
            ->values()
            ->all();
    }

    protected function sizeSortKey(string $code): string
    {
        $upper = strtoupper($code);
        $index = array_search($upper, self::SIZE_ORDER, true);

        if ($index !== false) {
            return '0_'.str_pad((string) $index, 2, '0', STR_PAD_LEFT).'_'.$upper;
        }

        return '1_'.$upper;
    }

    private function canonicalParentMasterSql(): string
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            return <<<'SQL'
CASE
  WHEN UPPER(TRIM(item_group.master)) REGEXP '^[A-Z]{2,3}[0-9]{5}(/|-)[0-9]{2,3}$'
    THEN SUBSTRING_INDEX(REPLACE(UPPER(TRIM(item_group.master)), '/', '-'), '-', 1)
  WHEN UPPER(TRIM(item_group.master)) REGEXP '^[A-Z]{2,3}[0-9]{5}$'
    THEN UPPER(TRIM(item_group.master))
  WHEN INSTR(item_group.master, '/') > 0
    THEN SUBSTR(item_group.master, 1, INSTR(item_group.master, '/') - 1)
  ELSE UPPER(TRIM(item_group.master))
END
SQL;
        }

        return <<<'SQL'
CASE
  WHEN instr(item_group.master, '-') > 0
    AND length(substr(item_group.master, 1, instr(item_group.master, '-') - 1)) BETWEEN 7 AND 8
    AND substr(item_group.master, instr(item_group.master, '-') + 1) GLOB '[0-9]*'
    AND substr(item_group.master, 1, 3) GLOB '[A-Z]*'
    THEN substr(item_group.master, 1, instr(item_group.master, '-') - 1)
  WHEN instr(item_group.master, '/') > 0
    THEN substr(item_group.master, 1, instr(item_group.master, '/') - 1)
  ELSE item_group.master
END
SQL;
    }
}
