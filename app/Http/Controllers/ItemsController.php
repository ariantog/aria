<?php

namespace App\Http\Controllers;

use App\Enums\ItemBrand;
use App\Enums\ItemType;
use App\Http\Requests\StoreItemRequest;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\ItemGroup;
use App\Models\Report;
use App\Models\ShopeeStock;
use App\Models\Tag;
use App\Models\TikTokShop;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Services\ItemAvailabilityService;
use App\Services\ItemListFilter;
use App\Services\Items\ItemGroupHierarchyService;
use App\Services\Items\ItemGroupParentExportService;
use App\Services\Items\ItemIdentityBuilder;
use App\Services\Items\ItemJubelioStockService;
use App\Services\Items\LegacyItemConverterService;
use App\Services\ItemService;
use App\Services\ItemStatsService;
use App\Services\ItemTransactionQueryService;
use App\Services\JubelioService;
use App\Services\Restock\RestockSheetService;
use App\Services\Shopee\WarehouseShopeeStockService;
use App\Support\ItemInventorySettings;
use App\Support\ItemPricing;
use App\Support\LikeSearch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ItemsController extends Controller
{
    public function __construct(
        protected ItemService $itemService,
        protected ItemStatsService $itemStats,
        protected ItemGroupHierarchyService $groupHierarchy,
        protected ItemIdentityBuilder $identityBuilder,
        protected LegacyItemConverterService $legacyConverter,
        protected ItemListFilter $itemListFilter,
        protected ItemAvailabilityService $itemAvailability,
    ) {}

    public function index(Request $request, ?ItemType $type = null)
    {
        $type = $type ?? ItemType::ITEM;
        $p = Item::getPermissions();
        $permission = $type === ItemType::ASSET_LANCAR ? $p['asset-lancar-view'] : $p['view'];
        $canViewItems = Gate::check($permission);
        $canViewServices = $this->isJson($request) && Gate::check(Item::getPermissions()['services-view']);
        $canExportSellLookup = $this->isJson($request) && Gate::check(Report::getPermissions()['view-export-sell']);

        if (! $canViewItems && ! $canViewServices && ! $canExportSellLookup) {
            Gate::authorize($permission);
        }

        $searchCatalog = strtolower(trim((string) $request->query('search_catalog', '')));
        $crossManufacturedAndAssetLancar = $searchCatalog === 'items_and_asset_lancar';

        if ($crossManufacturedAndAssetLancar && ! $canViewItems && ! Gate::check($p['asset-lancar-view'])) {
            Gate::authorize($permission);
        }

        $q = Item::with('group');
        if ($this->isJson($request)) {
            if ($request->filled('type')) {
                $q->whereIn('type', array_map('intval', explode(',', $request->input('type'))));
            }
        } elseif ($crossManufacturedAndAssetLancar) {
            $q->whereIn('type', [ItemType::ITEM->value, ItemType::ASSET_LANCAR->value]);
        } else {
            $q->where('type', $type);
        }

        $q->when($request->filled('search'), fn ($q) => $q->search($request->search))
            ->when($request->filled('id'), fn ($q) => $q->where('id', $request->id))
            ->when($request->filled('brand'), fn ($q) => $q->filterBrand((int) $request->brand));

        if (! $this->isJson($request)) {
            $this->itemListFilter->apply($q, $request);
        }

        // Combobox / autocomplete JSON (unpaginated, limited) — used by asyncCombobox.
        if ($this->isJson($request) && ! $request->boolean('table')) {
            if ($request->filled('id') || $request->filled('code')) {
                return $q->with(['warehouseItems', 'group', 'tags'])->limit(8)->get()->map(
                    fn ($item) => $item->toItemSearchJson()
                )->values();
            }

            $search = trim((string) $request->input('search', ''));
            if (strlen($search) <= 2) {
                return response()->json([]);
            }

            return $q->with(['warehouseItems', 'group', 'tags'])->limit(8)->get()->map(
                fn ($item) => $item->toItemSearchJson()
            )->values();
        }

        // Tabulator remote pagination JSON.
        if ($request->expectsJson() || $request->ajax()) {
            $sortField = $request->input('sort.0.field', 'id');
            $sortDir = $request->input('sort.0.dir', 'desc');
            $allowedSorts = ['id', 'code', 'pcode', 'name', 'price', 'qty'];
            if (! in_array($sortField, $allowedSorts, true)) {
                $sortField = 'id';
            }

            $perPage = (int) $request->input('size', 50);
            $paginator = $q->with('group')
                ->orderBy($sortField, $sortDir === 'asc' ? 'asc' : 'desc')
                ->paginate($perPage);

            return response()->json([
                'data' => collect($paginator->items())->map(fn ($item) => [
                    'id' => $item->id,
                    'code' => $item->code,
                    'pcode' => $item->pcode,
                    'name' => $item->name,
                    'price' => $item->effectivePrice(),
                    'qty' => $item->qty,
                    'image_url' => $item->image_url,
                    'jubelio_item_id' => $item->jubelio_item_id,
                    'product_name' => $item->group?->name ?? $item->name,
                    'description' => $item->catalogDescription(),
                    'description2' => $item->catalogDescription2(),
                ])->all(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
            ]);
        }

        $items = $q->with(['group', 'tags'])
            ->withSum(['warehouseItems as active_qty' => fn ($query) => $query->forAvailableStock()], 'quantity')
            ->withSum(
                ['warehouseItems as active_on_order' => fn ($query) => $query->forAvailableStock()],
                'on_order'
            )
            ->orderBy('id', 'desc')
            ->paginate(50)
            ->withQueryString();

        return view('items.index', [
            'items' => $items,
            'filters' => $request->only(array_merge($this->itemListFilter->filterKeys(), ['search', 'brand', 'type', 'search_catalog'])),
            'brands' => $this->brandOptions(),
            'types' => $this->typeOptions(),
            'tags' => $this->tagGroupsForList($type),
            'can' => $this->itemPermissions($type),
            'isAsset' => $type === ItemType::ASSET_LANCAR,
            'baseUrl' => $type === ItemType::ASSET_LANCAR ? '/assetlancar' : '/items',
            'showTikTokShopColumn' => Gate::any([
                TikTokShop::getPermissions()['item_link'],
                TikTokShop::getPermissions()['view'],
            ]),
            'flash' => ['success' => session('success'), 'error' => session('error')],
        ]);
    }

    public function indexAsset(Request $request)
    {
        return $this->index($request, ItemType::ASSET_LANCAR);
    }

    public function create()
    {
        Gate::authorize(Item::getPermissions()['create']);

        return view('items.create', $this->formProps(ItemType::ITEM));
    }

    public function createAsset()
    {
        Gate::authorize(Item::getPermissions()['asset-lancar-create']);

        return view('items.create', $this->formProps(ItemType::ASSET_LANCAR));
    }

    public function duplicate(Item $item)
    {
        abort_unless($item->type === ItemType::ITEM, 404);

        return $this->duplicateCreateView($item);
    }

    public function duplicateAsset(Item $item)
    {
        abort_unless($item->type === ItemType::ASSET_LANCAR, 404);

        return $this->duplicateCreateView($item);
    }

    public function store(StoreItemRequest $request)
    {
        $type = ItemType::from((int) $request->input('type'));
        Gate::authorize($type === ItemType::ASSET_LANCAR
            ? Item::getPermissions()['asset-lancar-create']
            : Item::getPermissions()['create']
        );

        try {
            $this->itemService->create(
                (object) $request->except(['image', 'tags']),
                $request->input('tags', []),
                $request->file('image')
            );

            $route = $type === ItemType::ASSET_LANCAR ? 'assetlancar.index' : 'items.index';

            return redirect()->route($route)->with('success', 'Item created.');
        } catch (\Exception $e) {
            return back()->withErrors(['message' => $e->getMessage()])->withInput();
        }
    }

    public function show(
        Item $item,
        ItemJubelioStockService $jubelioStockService,
        \App\Services\Marketplace\ItemMarketplaceLinkListingEnricher $linkListingEnricher,
    ) {
        $item->load([
            'group',
            'tags',
            'marketplaceLinks' => fn ($q) => $q->orderBy('id'),
            'warehouseItems' => fn ($q) => $q
                ->forWarehouseAddrbooks(withTrashed: true)
                ->with('warehouse')
                ->orderBy('warehouse_id'),
        ]);

        $stock = $this->itemAvailability->partitionWarehouseItems($item->warehouseItems);
        $jubelioDetail = $jubelioStockService->detailStockForItem($item, $stock['physical']);
        $jubelioTotal = $jubelioDetail['total'];
        $jubelioByWarehouse = $jubelioDetail['by_warehouse'];

        $hasShopeeStock = (int) $item->shopee_item_id > 0
            && Gate::check(ShopeeStock::getPermissions()['view']);
        $shopeeWarehouseStockUrl = $hasShopeeStock
            ? ($item->type === ItemType::ASSET_LANCAR
                ? route('assetlancar.shopee-warehouse-stock', $item)
                : route('items.shopee-warehouse-stock', $item))
            : null;

        $canViewGroup = Gate::check(ItemGroup::getPermissions()['view']);
        $canEditColorway = Gate::check(ItemGroup::getPermissions()['edit']);
        $parentGroupUrl = (int) $item->group_id > 0 && $canViewGroup
            ? $item->groupParentUrl()
            : null;
        $colorwayEditUrl = (int) $item->group_id > 0 && $canEditColorway
            ? route('items.colorway-edit', $item->group_id)
            : null;

        return view('items.show', [
            'item' => $item,
            'activeWarehouseItems' => $stock['physical'],
            'virtualWarehouseItems' => $stock['virtual'],
            'deletedWarehouseItems' => $stock['deleted'],
            'activeStock' => $stock['available'],
            'virtualStock' => $stock['virtual_stock'],
            'deletedStock' => $stock['deleted_stock'],
            'jubelioTotal' => $jubelioTotal,
            'jubelioByWarehouse' => $jubelioByWarehouse,
            'canRecalculateQty' => $this->canRecalculateQty($item),
            'isAsset' => $item->type === ItemType::ASSET_LANCAR,
            'parentGroupUrl' => $parentGroupUrl,
            'groupUrl' => $parentGroupUrl,
            'colorwayEditUrl' => $colorwayEditUrl,
            'identityConvert' => $this->detailIdentityConvertContext($item),
            'canEditLegacyCode' => $this->canEditLegacyCode($item),
            'canDelete' => Gate::check(
                $item->type === ItemType::ASSET_LANCAR
                    ? Item::getPermissions()['asset-lancar-delete']
                    : Item::getPermissions()['delete']
            ),
            'hasShopeeStock' => $hasShopeeStock,
            'shopeeWarehouseStockUrl' => $shopeeWarehouseStockUrl,
            'linkListingLabels' => $linkListingEnricher->labelsForItem($item),
            'canViewCost' => Gate::check(Item::getPermissions()['cost-view']),
            // Null until the history table is installed (the card is then left out).
            'onOrderHistory' => app(\App\Services\Marketplace\MarketplaceOnOrderMoveHistory::class)->pageForItem(
                (int) $item->id,
                \App\Models\Omnichannel::userCanOrders(auth()->user()),
            ),
        ]);
    }

    public function itemShopeeWarehouseStock(Item $item, WarehouseShopeeStockService $shopeeStockService)
    {
        $permissions = Item::getPermissions();
        Gate::authorize($item->type === ItemType::ASSET_LANCAR ? $permissions['asset-lancar-view'] : $permissions['view']);
        Gate::authorize(ShopeeStock::getPermissions()['view']);

        if ((int) $item->shopee_item_id <= 0) {
            return response()->json([
                'by_warehouse' => [],
                'fetch_failed' => false,
            ]);
        }

        $item->load([
            'warehouseItems' => fn ($q) => $q
                ->forWarehouseAddrbooks(withTrashed: true)
                ->orderBy('warehouse_id'),
        ]);

        $stock = $this->itemAvailability->partitionWarehouseItems($item->warehouseItems);

        return response()->json(
            $shopeeStockService->stockDataForItemByWarehouses($item, $stock['physical'])
        );
    }

    public function updateLegacyCode(Request $request, Item $item)
    {
        Gate::authorize($item->type === ItemType::ASSET_LANCAR
            ? Item::getPermissions()['asset-lancar-edit']
            : Item::getPermissions()['edit']
        );

        $validated = $request->validate([
            'legacy_code' => ['nullable', 'string', 'max:255'],
        ]);

        $legacyCode = trim((string) ($validated['legacy_code'] ?? ''));
        if ($legacyCode === '' || strcasecmp($legacyCode, (string) $item->code) === 0) {
            $legacyCode = null;
        }

        $item->update(['legacy_code' => $legacyCode]);

        if ($request->expectsJson()) {
            return response()->json([
                'legacy_code' => $item->distinctLegacyCode(),
            ]);
        }

        return redirect($item->showUrl())->with('success', 'Legacy code updated.');
    }

    public function recalculateQuantity(Item $item)
    {
        Gate::authorize($item->type === ItemType::ASSET_LANCAR
            ? Item::getPermissions()['asset-lancar-edit']
            : Item::getPermissions()['edit']
        );

        $result = $this->itemAvailability->recalculate($item);
        $available = format_amount($result['available'], 0);

        return redirect($item->showUrl())->with(
            'success',
            "Quantity recalculated. Available stock is {$available} units (non-deleted warehouses, virtual excluded).",
        );
    }

    protected function canRecalculateQty(Item $item): bool
    {
        return $this->canEditLegacyCode($item);
    }

    protected function canEditLegacyCode(Item $item): bool
    {
        $permission = $item->type === ItemType::ASSET_LANCAR
            ? Item::getPermissions()['asset-lancar-edit']
            : Item::getPermissions()['edit'];

        return Gate::check($permission);
    }

    protected function detailIdentityConvertContext(Item $item): ?array
    {
        $user = auth()->user();
        $permissions = Item::getPermissions();
        $viewPermission = $item->type === ItemType::ASSET_LANCAR
            ? $permissions['asset-lancar-view']
            : $permissions['view'];

        if (! $user?->is_superadmin && ! Gate::check($viewPermission)) {
            return null;
        }

        $context = $this->legacyConverter->detailConvertContext($item);

        if (! $context['visible']) {
            return null;
        }

        $canConvert = $user?->is_superadmin || Gate::check($permissions['convert-legacy']);
        $context['can_convert'] = $canConvert;

        if (! $canConvert) {
            $context['convertible'] = false;
            $context['message'] = trim(($context['message'] ?? '').' Legacy Converter permission is required to run conversion.');
        }

        return $context;
    }

    public function edit(Item $item)
    {
        $p = Item::getPermissions();
        Gate::authorize($item->type === ItemType::ASSET_LANCAR ? $p['asset-lancar-edit'] : $p['edit']);

        $item->load(['group', 'tags']);
        $titleForm = \App\Support\ItemCatalogTitleForm::forItem($item, $this->identityBuilder);

        $parentKey = $this->identityBuilder->itemParentKey($item);
        $parentRecord = \App\Models\ItemParentPrice::query()->where('parent_key', $parentKey)->first();

        return view('items.edit', array_merge($this->formProps($item->type), [
            'item' => $item,
            'types' => $this->typeOptions(),
            'productTitle' => $titleForm['stored_title'],
            'titleForm' => $titleForm,
            'pricingState' => ItemPricing::formStateForSkuEdit($item),
            'parentProductName' => $titleForm['parent_title'] !== ''
                ? $titleForm['parent_title']
                : trim((string) ($parentRecord?->product_name ?? '')),
            'parentGroupUrl' => $item->group_id > 0 ? $item->groupParentUrl() : null,
            'colorwayEditUrl' => $item->group_id > 0
                ? route('items.colorway-edit', $item->group_id)
                : null,
        ]));
    }

    public function update(Request $request, Item $item)
    {
        $p = Item::getPermissions();
        Gate::authorize($item->type === ItemType::ASSET_LANCAR ? $p['asset-lancar-edit'] : $p['edit']);

        $isAsset = $item->type === ItemType::ASSET_LANCAR;

        $request->validate(array_merge([
            'pcode' => ['required', 'string'],
            'product_name' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'description2' => ['nullable', 'string'],
            'item_description' => $isAsset ? ['nullable', 'string'] : ['nullable'],
            'item_description2' => $isAsset ? ['nullable', 'string'] : ['nullable'],
            'url' => ['nullable', 'string', 'max:255'],
            'restock_urgent_threshold' => ['nullable', 'integer', 'min:1'],
            'ongkir' => ['nullable', 'numeric', 'min:0'],
            'tags.sizes' => ['required'],
        ], $this->pricingValidationRules()), [
            'product_name.required' => 'Product name is required.',
        ]);

        try {
            $this->itemService->update(
                $item->id,
                (object) $request->except(['image', 'tags']),
                $request->input('tags', []),
                $request->file('image')
            );

            return redirect($item->fresh()->showUrl())->with('success', 'Item updated.');
        } catch (\Exception $e) {
            return back()->withErrors(['message' => $e->getMessage()])->withInput();
        }
    }

    public function destroy(Item $item)
    {
        $p = Item::getPermissions();
        Gate::authorize($item->type === ItemType::ASSET_LANCAR ? $p['asset-lancar-delete'] : $p['delete']);

        $restockCellsRemoved = 0;
        if (ItemType::coerce($item->type) === ItemType::ASSET_LANCAR) {
            $restockCellsRemoved = app(RestockSheetService::class)->removeCellsForArchivedItem(
                (int) $item->id,
                auth()->user(),
            );
        }

        $item->delete();

        $route = $item->type === ItemType::ASSET_LANCAR ? 'assetlancar.index' : 'items.index';

        $message = 'Item archived (hidden from lists; historical transactions and reports are unchanged).';
        if ($restockCellsRemoved > 0) {
            $message .= ' Removed '.$restockCellsRemoved.' restock sheet row(s).';
        }

        return redirect()->route($route)->with('success', $message);
    }

    public function jubelio(Item $item, JubelioService $s)
    {
        Gate::authorize(Item::getPermissions()['view']);
        $item->load(['group', 'tags']);
        [$msg, $data] = $this->fetchJubelio($item, $s);

        return view('items.jubelio', [
            'item' => $item,
            'dataJubelio' => $data,
            'message' => $msg,
            'flash' => ['success' => session('success'), 'error' => session('error')],
        ]);
    }

    public function getJubelioItems(Item $item, JubelioService $jubelioService, Request $request)
    {
        Gate::authorize(Item::getPermissions()['edit']);

        try {
            $response = $jubelioService->get('https://api2.jubelio.com/inventory/items/to-stock/', [
                'q' => $request->input('q', $item->code),
            ]);

            if (! $response) {
                return back()->withErrors(['message' => 'Gagal otentikasi Jubelio']);
            }

            if ($response->successful()) {
                return view('items.jubelio-search', [
                    'item' => $item,
                    'jubelioItems' => $response->json()['data'] ?? [],
                    'query' => $request->input('q', $item->code),
                ]);
            }

            return back()->withErrors(['message' => 'Gagal mengambil daftar item dari Jubelio']);
        } catch (\Exception $e) {
            return back()->withErrors(['message' => 'Error: '.$e->getMessage()]);
        }
    }

    public function updateJubelioId(Item $item, Request $r)
    {
        Gate::authorize(Item::getPermissions()['edit']);
        $r->validate(['jubelio_item_id' => 'nullable|integer']);
        $item->update(['jubelio_item_id' => $r->jubelio_item_id]);

        return redirect()->route('items.jubelio', $item->id)->with('success', 'Koneksi Jubelio diperbarui');
    }

    public function marketplaceSync(
        Item $item,
        \App\Services\Marketplace\ItemMarketplaceSyncPresenter $presenter,
    ) {
        $this->authorizeItemMarketplaceSyncView($item);
        $item->load(['group', 'tags']);

        $presented = $presenter->present($item);
        $pushRoute = $item->isAssetLancar()
            ? route('assetlancar.marketplace-sync.push', $item)
            : route('items.marketplace-sync.push', $item);

        return view('items.marketplace-sync', [
            'item' => $item,
            'rows' => $presented['rows'],
            'safetyBuffer' => $presented['safety_buffer'],
            'shopeeApiReady' => $presented['shopee_api_ready'],
            'hasAnyMapping' => $presented['has_any_mapping'],
            'hasAnyPushable' => $presented['has_any_pushable'],
            'pushRoute' => $pushRoute,
            'canPush' => \App\Models\ItemMarketplaceStockSync::userCanPush(auth()->user()),
            'flash' => ['success' => session('success'), 'error' => session('error')],
        ]);
    }

    public function pushMarketplaceSync(
        Item $item,
        Request $request,
        \App\Services\Marketplace\MarketplaceListingSellableCalculator $sellable,
        \App\Services\Marketplace\MarketplaceListingStockPusher $pusher,
        \App\Services\Marketplace\TransactionMarketplaceListingItemChannels $itemChannels,
        \App\Services\Marketplace\MarketplaceListingPushTargetResolver $targets,
    ) {
        $this->authorizeItemMarketplaceSyncView($item);
        Gate::authorize(\App\Models\ItemMarketplaceStockSync::getPermissions()['push']);

        $validated = $request->validate([
            'warehouse_id' => ['nullable', 'integer', 'min:0'],
        ]);

        $warehouseId = (int) ($validated['warehouse_id'] ?? 0);
        $redirectRoute = $item->isAssetLancar()
            ? route('assetlancar.marketplace-sync', $item)
            : route('items.marketplace-sync', $item);

        $warehouseIds = $this->resolveMarketplaceSyncPushWarehouses(
            $item,
            $warehouseId,
            $itemChannels,
            $targets,
        );

        if ($warehouseIds === []) {
            return redirect()
                ->to($redirectRoute)
                ->with('error', 'Tidak ada gudang terpetakan dengan link marketplace untuk SKU ini.');
        }

        $totalPushed = 0;
        $totalSkipped = 0;
        $errors = [];

        foreach ($warehouseIds as $whId) {
            $sellableQty = $sellable->listingQtyForWarehouseItem((int) $item->id, $whId);
            $result = $pusher->pushPilotQtyAtWarehouse(
                $item,
                $whId,
                $sellableQty,
                null,
                \App\Services\Marketplace\MarketplaceListingStockPusher::TRIGGER_ITEM_MANUAL,
            );
            $totalPushed += (int) ($result['pushed'] ?? 0);
            $totalSkipped += (int) ($result['skipped'] ?? 0);
            $errors = array_merge($errors, $result['errors'] ?? []);
        }

        if ($totalPushed > 0) {
            $message = 'Push listing: '.$totalPushed.' lokasi ter-update ke qty sellable Aria.';
            if ($totalSkipped > 0) {
                $message .= ' '.$totalSkipped.' dilewati.';
            }

            return redirect()->to($redirectRoute)->with('success', $message);
        }

        $errorText = $errors !== []
            ? implode(' ', array_slice($errors, 0, 5))
            : 'Push gagal — tidak ada lokasi terkirim.';

        return redirect()->to($redirectRoute)->with('error', $errorText);
    }

    public function shopee(
        Item $item,
        \App\Services\Shopee\ShopeeStockApiService $stockApi,
        \App\Services\Marketplace\ItemMarketplaceLinkListingEnricher $linkListingEnricher,
    ) {
        Gate::authorize(\App\Models\ShopeeStock::getPermissions()['view']);
        $item->load([
            'group',
            'tags',
            'marketplaceLinks' => fn ($q) => $q->orderBy('id'),
        ]);
        [$msg, $data] = $this->fetchShopeeStock($item, $stockApi);

        $openApi = $stockApi->openApiClient();

        $linkListingLabels = $linkListingEnricher->labelsForItem($item, enrichShopeeFromApi: true);

        return view('items.shopee', [
            'item' => $item,
            'dataShopee' => $data,
            'message' => $msg,
            'connectionReady' => $stockApi->isReady(),
            'connection' => $openApi->getConnectionStatus(),
            'oauthErrorHint' => $openApi->formatOAuthErrorForUser($openApi->getLastOAuthError()),
            'flash' => ['success' => session('success'), 'error' => session('error')],
            'linkListingLabels' => $linkListingLabels,
            'primaryShopeeListing' => $this->primaryShopeeListingLabels($item, $linkListingLabels, $stockApi),
        ]);
    }

    public function getShopeeItems(
        Item $item,
        \App\Services\Shopee\ShopeeItemSearchService $searchService,
        Request $request,
    ) {
        Gate::authorize(Item::getPermissions()['edit']);

        if (! $searchService->isReady()) {
            return back()->withErrors(['message' => 'Shopee STOCK CHECKER belum ter-authorize. Buka Shopee → Warehouse mapping → Authorize.']);
        }

        $query = (string) $request->input('q', $item->code);
        $results = $searchService->searchForItem($item, $query);

        return view('items.shopee-search', [
            'item' => $item,
            'query' => $query,
            'ariaSku' => (string) $item->code,
            'searchResults' => $results,
            'searchErrorHint' => $results === []
                ? $searchService->formatLastErrorForUser()
                : null,
        ]);
    }

    public function updateShopeeLink(Item $item, Request $request, \App\Services\Shopee\ShopeeItemLinkApplier $linkApplier)
    {
        Gate::authorize(Item::getPermissions()['edit']);

        $validated = $request->validate([
            'shopee_item_id' => 'required|integer|min:1',
            'shopee_model_id' => 'nullable|integer|min:0',
        ]);

        $modelId = (int) ($validated['shopee_model_id'] ?? 0);
        $result = $linkApplier->apply(
            $item,
            (int) $validated['shopee_item_id'],
            $modelId > 0 ? $modelId : null,
        );

        if (! ($result['ok'] ?? false)) {
            $field = str_contains((string) ($result['message'] ?? ''), 'Variasi') ? 'shopee_model_id' : 'shopee_item_id';

            return back()->withErrors([$field => (string) ($result['message'] ?? 'Gagal link.')]);
        }

        return redirect()->route('items.shopee', $item->id)->with('success', 'Koneksi Shopee diperbarui');
    }

    public function tiktokShop(
        Item $item,
        \App\Services\TikTokShop\TikTokShopItemSearchService $searchService,
        \App\Services\Marketplace\ItemMarketplaceLinkListingEnricher $linkListingEnricher,
    ) {
        if (! Gate::any([
            TikTokShop::getPermissions()['item_link'],
            TikTokShop::getPermissions()['view'],
        ])) {
            abort(403);
        }

        $item->load([
            'group',
            'tags',
            'marketplaceLinks' => fn ($q) => $q->orderBy('id'),
        ]);

        $linkListingLabels = $linkListingEnricher->labelsForItem($item, enrichTikTokFromApi: true);

        return view('items.tiktok-shop', [
            'item' => $item,
            'connectionReady' => $searchService->isReady(),
            'shopCipher' => $searchService->resolveShopCipher(request()->query('shop_cipher')),
            'searchErrorHint' => $searchService->formatLastErrorForUser(),
            'linkListingLabels' => $linkListingLabels,
            'primaryTikTokListing' => $this->primaryTikTokListingLabels($item, $linkListingLabels),
            'flash' => ['success' => session('success'), 'error' => session('error')],
        ]);
    }

    public function getTikTokShopItems(
        Item $item,
        \App\Services\TikTokShop\TikTokShopItemSearchService $searchService,
        Request $request,
    ) {
        Gate::authorize(Item::getPermissions()['edit']);

        if (! Gate::any([
            TikTokShop::getPermissions()['item_link'],
            TikTokShop::getPermissions()['view'],
        ])) {
            abort(403);
        }

        if (! $searchService->isReady()) {
            return back()->withErrors(['message' => 'TikTok Shop belum ter-authorize. Buka Omnichannel → Settings → Connections → Authorize TikTok Shop.']);
        }

        $query = (string) $request->input('q', $item->code);
        $shopCipher = $searchService->resolveShopCipher($request->query('shop_cipher'));
        $results = $searchService->searchForItem($item, $query, $shopCipher);

        return view('items.tiktok-shop-search', [
            'item' => $item,
            'query' => $query,
            'ariaSku' => (string) $item->code,
            'shopCipher' => $shopCipher,
            'searchResults' => $results,
            'searchErrorHint' => $results === []
                ? $searchService->formatLastErrorForUser()
                : null,
        ]);
    }

    public function updateTikTokShopLink(
        Item $item,
        Request $request,
        \App\Services\TikTokShop\TikTokShopItemLinkApplier $linkApplier,
        \App\Services\TikTokShop\TikTokShopItemSearchService $searchService,
    ) {
        Gate::authorize(Item::getPermissions()['edit']);

        if (! Gate::any([
            TikTokShop::getPermissions()['item_link'],
            TikTokShop::getPermissions()['view'],
        ])) {
            abort(403);
        }

        $validated = $request->validate([
            'tiktok_shop_product_id' => 'required|string|max:64',
            'tiktok_shop_sku_id' => 'required|string|max:64',
            'shop_cipher' => 'nullable|string|max:128',
        ]);

        $prefetched = null;
        $productId = (string) $validated['tiktok_shop_product_id'];
        $skuId = (string) $validated['tiktok_shop_sku_id'];
        if ($searchService->isReady()) {
            $shopCipher = $searchService->resolveShopCipher($validated['shop_cipher'] ?? null);
            $candidates = $searchService->searchForItem($item, (string) $item->code, $shopCipher);
            $hasMatch = collect($candidates)->contains(
                fn (array $row) => ($row['product_id'] ?? '') === $productId && ($row['sku_id'] ?? '') === $skuId
            );
            if ($hasMatch) {
                $prefetched = $candidates;
            }
        }

        $result = $linkApplier->apply(
            $item,
            $productId,
            $skuId,
            $prefetched,
        );

        if (! ($result['ok'] ?? false)) {
            $field = str_contains((string) ($result['message'] ?? ''), 'SKU') ? 'tiktok_shop_sku_id' : 'tiktok_shop_product_id';

            return back()->withErrors([$field => (string) ($result['message'] ?? 'Gagal link.')]);
        }

        return redirect()->route('items.tiktok-shop', $item->id)->with('success', 'Koneksi TikTok Shop diperbarui');
    }

    public function clearMarketplaceLink(
        Item $item,
        Request $request,
        \App\Services\Marketplace\MarketplaceItemLinkClearService $clearer,
    ) {
        Gate::authorize(Item::getPermissions()['edit']);

        abort_unless(Gate::any([
            \App\Models\Omnichannel::getPermissions()['view'],
            ShopeeStock::getPermissions()['sync'],
            TikTokShop::getPermissions()['item_link'],
        ]), 403);

        $validated = $request->validate([
            'channel' => 'required|string|in:shopee,tiktok,jubelio',
        ]);

        $channel = (string) $validated['channel'];
        $result = $clearer->clear($item, $channel);

        if (! ($result['ok'] ?? false)) {
            return back()->with('error', (string) ($result['message'] ?? 'Gagal menghapus link.'));
        }

        $label = \App\Services\Marketplace\MarketplaceItemLinkClearService::channelLabel($channel);
        $code = (string) ($result['code'] ?? $item->code);

        if ($result['unchanged'] ?? false) {
            return back()->with('success', 'SKU '.$code.' sudah tidak punya link '.$label.'.');
        }

        return back()->with('success', 'Link '.$label.' dihapus untuk SKU '.$code.'.');
    }

    public function storeMarketplaceLink(
        Item $item,
        Request $request,
        \App\Services\Marketplace\ItemMarketplaceLinkManageService $linkManage,
    ) {
        Gate::authorize(Item::getPermissions()['edit']);

        abort_unless(Gate::any([
            \App\Models\Omnichannel::getPermissions()['view'],
            ShopeeStock::getPermissions()['sync'],
            ShopeeStock::getPermissions()['view'],
            TikTokShop::getPermissions()['item_link'],
            TikTokShop::getPermissions()['view'],
        ]), 403);

        $validated = $request->validate([
            'channel' => 'required|string|in:shopee,tiktok',
            'label' => 'nullable|string|max:128',
            'shop_ref' => 'nullable|string|max:64',
            'shopee_item_id' => 'required_if:channel,shopee|nullable|integer|min:1',
            'shopee_model_id' => 'required_if:channel,shopee|nullable|integer|min:1',
            'tiktok_shop_product_id' => 'required_if:channel,tiktok|nullable|string|max:64',
            'tiktok_shop_sku_id' => 'required_if:channel,tiktok|nullable|string|max:64',
        ]);

        $channel = (string) $validated['channel'];
        $label = array_key_exists('label', $validated) ? $validated['label'] : null;
        $shopRef = array_key_exists('shop_ref', $validated) ? $validated['shop_ref'] : null;

        if ($channel === 'shopee') {
            $result = $linkManage->createShopeeLink(
                $item,
                (int) $validated['shopee_item_id'],
                (int) $validated['shopee_model_id'],
                $label,
                $shopRef,
            );
        } else {
            $result = $linkManage->createTikTokLink(
                $item,
                (string) $validated['tiktok_shop_product_id'],
                (string) $validated['tiktok_shop_sku_id'],
                $label,
                $shopRef,
            );
        }

        if (! ($result['ok'] ?? false)) {
            return back()->withErrors(['marketplace_link' => (string) ($result['message'] ?? 'Gagal menambah link.')]);
        }

        return back()->with('success', 'Link marketplace ditambahkan untuk SKU '.$item->code.'.');
    }

    public function storeShopeeLinksBulk(
        Item $item,
        Request $request,
        \App\Services\Marketplace\ItemMarketplaceLinkManageService $linkManage,
    ) {
        Gate::authorize(Item::getPermissions()['edit']);

        abort_unless(Gate::any([
            \App\Models\Omnichannel::getPermissions()['view'],
            ShopeeStock::getPermissions()['sync'],
            ShopeeStock::getPermissions()['view'],
        ]), 403);

        $validated = $request->validate([
            'links' => 'required|array|min:1|max:50',
            'links.*' => 'required|string|max:512',
        ]);

        return $this->finishBulkMarketplaceLink(
            $item,
            (array) $validated['links'],
            function (array $payload) use ($linkManage, $item): array {
                $itemId = (int) ($payload['shopee_item_id'] ?? 0);
                $modelId = (int) ($payload['shopee_model_id'] ?? 0);
                if ($itemId <= 0 || $modelId <= 0) {
                    return ['ok' => false, 'message' => 'Shopee item_id/model_id tidak valid.'];
                }

                return $linkManage->createShopeeLink($item, $itemId, $modelId, null, null, false);
            },
            route('items.shopee-search', $item->id).'?q='.urlencode((string) $request->input('q', $item->code)),
            function () use ($linkManage, $item): void {
                $linkManage->refreshShopeePostSellFlags($item);
            },
        );
    }

    public function storeTikTokShopLinksBulk(
        Item $item,
        Request $request,
        \App\Services\Marketplace\ItemMarketplaceLinkManageService $linkManage,
    ) {
        Gate::authorize(Item::getPermissions()['edit']);

        abort_unless(Gate::any([
            \App\Models\Omnichannel::getPermissions()['view'],
            TikTokShop::getPermissions()['item_link'],
            TikTokShop::getPermissions()['view'],
        ]), 403);

        $validated = $request->validate([
            'links' => 'required|array|min:1|max:50',
            'links.*' => 'required|string|max:512',
            'shop_cipher' => 'nullable|string|max:128',
        ]);

        $shopCipher = (string) ($validated['shop_cipher'] ?? '');
        $redirect = route('items.tiktok-shop-search', $item->id).'?q='.urlencode((string) $request->input('q', $item->code));
        if ($shopCipher !== '') {
            $redirect .= '&shop_cipher='.urlencode($shopCipher);
        }

        return $this->finishBulkMarketplaceLink(
            $item,
            (array) $validated['links'],
            function (array $payload) use ($linkManage, $item, $shopCipher): array {
                $productId = trim((string) ($payload['tiktok_shop_product_id'] ?? ''));
                $skuId = trim((string) ($payload['tiktok_shop_sku_id'] ?? ''));
                if ($productId === '' || $skuId === '') {
                    return ['ok' => false, 'message' => 'TikTok product_id/sku_id tidak valid.'];
                }

                $shopRef = trim((string) ($payload['shop_ref'] ?? $shopCipher));

                return $linkManage->createTikTokLink(
                    $item,
                    $productId,
                    $skuId,
                    null,
                    $shopRef !== '' ? $shopRef : null,
                    false,
                );
            },
            $redirect,
            function () use ($linkManage, $item): void {
                $linkManage->refreshTikTokPostSellFlags($item);
            },
        );
    }

    /**
     * @param  list<string>  $encodedLinks
     * @param  callable(array<string, mixed>): array{ok: bool, message?: string}  $create
     * @param  (callable(): void)|null  $afterAnyLinked
     */
    private function finishBulkMarketplaceLink(Item $item, array $encodedLinks, callable $create, string $redirectTo, ?callable $afterAnyLinked = null): \Illuminate\Http\RedirectResponse
    {
        $linked = 0;
        $failures = [];

        foreach ($encodedLinks as $encoded) {
            $payload = json_decode($encoded, true);
            if (! is_array($payload)) {
                $failures[] = 'Baris tidak valid (JSON).';

                continue;
            }

            $result = $create($payload);
            if ($result['ok'] ?? false) {
                $linked++;
            } else {
                $label = $this->bulkLinkRowLabel($payload);
                $message = trim((string) ($result['message'] ?? 'Gagal link.'));
                $failures[] = $label !== '' ? $label.': '.$message : $message;
            }
        }

        if ($linked === 0 && $failures !== []) {
            return redirect($redirectTo)->withErrors(['marketplace_link' => implode(' ', array_slice($failures, 0, 5))]);
        }

        if ($linked > 0 && $afterAnyLinked !== null) {
            $afterAnyLinked();
        }

        $summary = $linked.' link ditambahkan untuk SKU '.$item->code.'.';
        if ($failures !== []) {
            $summary .= ' Gagal: '.count($failures).' ('.implode('; ', array_slice($failures, 0, 3)).')';
        }

        return redirect($redirectTo)->with('success', $summary);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function bulkLinkRowLabel(array $payload): string
    {
        if (isset($payload['shopee_item_id'])) {
            return 'Shopee '.($payload['shopee_item_id'] ?? '').'/'.($payload['shopee_model_id'] ?? '');
        }

        if (isset($payload['tiktok_shop_product_id'])) {
            return 'TikTok '.($payload['tiktok_shop_product_id'] ?? '').'/'.($payload['tiktok_shop_sku_id'] ?? '');
        }

        return '';
    }

    public function destroyMarketplaceLink(
        Item $item,
        int $link,
        \App\Services\Marketplace\ItemMarketplaceLinkManageService $linkManage,
    ) {
        Gate::authorize(Item::getPermissions()['edit']);

        abort_unless(Gate::any([
            \App\Models\Omnichannel::getPermissions()['view'],
            ShopeeStock::getPermissions()['sync'],
            ShopeeStock::getPermissions()['view'],
            TikTokShop::getPermissions()['item_link'],
            TikTokShop::getPermissions()['view'],
        ]), 403);

        $result = $linkManage->deleteLink($item, $link);

        if (! ($result['ok'] ?? false)) {
            return back()->with('error', (string) ($result['message'] ?? 'Gagal menghapus baris link.'));
        }

        return back()->with('success', 'Baris link dihapus untuk SKU '.$item->code.'.');
    }

    public function group(Request $request)
    {
        Gate::authorize(ItemGroup::getPermissions()['view']);

        $filters = $request->only(['kode', 'product_name', 'desc']);

        return view('items.group', [
            'parents' => $this->groupHierarchy->paginateParents($filters, 20),
            'filters' => $filters,
            'flash' => ['success' => session('success'), 'error' => session('error')],
        ]);
    }

    public function groupParentDetail(\App\Models\ItemParent $parent)
    {
        Gate::authorize(ItemGroup::getPermissions()['view']);

        $detail = $this->groupHierarchy->parentDetailForParent($parent);

        abort_if($detail === null, 404);

        return view('items.group-parent-detail', [
            'detail' => $detail,
            'canEditGroup' => auth()->user()->can(ItemGroup::getPermissions()['edit']),
            'parentPricingState' => ItemPricing::formStateForParent(
                (int) $parent->id,
                Item::query()->whereIn('group_id', $detail['group_ids'])->with('group.parent')->first(),
            ),
            'flash' => ['success' => session('success'), 'error' => session('error')],
        ]);
    }

    public function redirectGroupParentFromColorway(ItemGroup $group)
    {
        $parentId = (int) $group->parent_id;

        if ($parentId <= 0) {
            $sample = $group->items()->whereNull('deleted_at')->with(['tags', 'group'])->orderBy('id')->first();
            abort_if($sample === null, 404);
            ItemPricing::ensureParentForItem($sample);
            $parentId = (int) $group->fresh()->parent_id;
        }

        abort_if($parentId <= 0, 404);

        return redirect()->route('items.group-parent-detail', $parentId, 301);
    }

    public function redirectLegacyGroupParent(string $parentSlug)
    {
        $parentKey = $this->identityBuilder->parentKeyFromSlug($parentSlug);
        $parentId = $this->groupHierarchy->parentIdForParentKey($parentKey);

        abort_if($parentId === null, 404);

        return redirect()->route('items.group-parent-detail', $parentId, 301);
    }

    public function exportGroupParent(\App\Models\ItemParent $parent, ItemGroupParentExportService $exportService)
    {
        Gate::authorize(ItemGroup::getPermissions()['view']);

        $detail = $this->groupHierarchy->parentDetailForParent($parent, fetchJubelio: false);

        abort_if($detail === null, 404);

        $parentKey = (string) ($detail['parent_key'] ?? '');

        return $exportService->download($parentKey !== '' ? $parentKey : (string) $parent->id);
    }

    public function updateGroupParentName(Request $request, \App\Models\ItemParent $parent)
    {
        Gate::authorize(ItemGroup::getPermissions()['edit']);

        $detail = $this->groupHierarchy->parentDetailForParent($parent, fetchJubelio: false);

        abort_if($detail === null, 404);

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'reset_colorway_titles' => ['nullable', 'boolean'],
        ], [
            'name.required' => 'Product name is required.',
        ]);

        try {
            $groupIds = $this->groupHierarchy->filterGroupIdsBelongingToParent(
                (int) $parent->id,
                $detail['group_ids'],
            );

            $this->itemService->applyParentGroupProductName(
                (int) $parent->id,
                (string) $request->input('name'),
                $groupIds,
                $request->boolean('reset_colorway_titles'),
            );

            return redirect()
                ->route('items.group-parent-detail', $parent->id)
                ->with('success', 'Parent product name updated.');
        } catch (\Exception $e) {
            return back()->withErrors(['message' => $e->getMessage()])->withInput();
        }
    }

    public function updateGroupParentPricing(Request $request, \App\Models\ItemParent $parent)
    {
        Gate::authorize(ItemGroup::getPermissions()['edit']);

        $request->validate(array_merge([
            'cascade_pricing' => ['nullable', 'boolean'],
        ], $this->pricingValidationRules()));

        $detail = $this->groupHierarchy->parentDetailForParent($parent, fetchJubelio: false);

        abort_if($detail === null, 404);

        $this->itemService->applyParentGroupPricing(
            (int) $parent->id,
            $request->input('pricing', []),
            $request->boolean('cascade_pricing'),
        );

        return redirect()
            ->route('items.group-parent-detail', $parent->id)
            ->with('success', 'Parent group pricing updated.');
    }

    public function updateGroupParentDescriptions(Request $request, \App\Models\ItemParent $parent)
    {
        Gate::authorize(ItemGroup::getPermissions()['edit']);

        $detail = $this->groupHierarchy->parentDetailForParent($parent, fetchJubelio: false);

        abort_if($detail === null, 404);

        $request->validate([
            'description' => ['nullable', 'string', 'max:200'],
            'description2' => ['nullable', 'string', 'max:250'],
            'reset_colorway_descriptions' => ['nullable', 'boolean'],
        ]);

        $groupIds = $this->groupHierarchy->filterGroupIdsBelongingToParent(
            (int) $parent->id,
            $detail['group_ids'],
        );

        $this->itemService->applyParentGroupDescriptions(
            (int) $parent->id,
            (string) $request->input('description', ''),
            (string) $request->input('description2', ''),
            $groupIds,
            $request->boolean('reset_colorway_descriptions'),
        );

        return redirect()
            ->route('items.group-parent-detail', $parent->id)
            ->with('success', 'Parent group descriptions updated.');
    }

    public function groupDetail(ItemGroup $group)
    {
        Gate::authorize(ItemGroup::getPermissions()['view']);

        $group->load(['items.tags']);
        $sample = $group->items->first();

        abort_if($sample === null, 404);

        $parentId = (int) ($group->parent_id ?? 0);
        if ($parentId <= 0) {
            ItemPricing::ensureParentForItem($sample);
            $parentId = (int) $group->fresh()->parent_id;
        }

        if ($parentId > 0) {
            return redirect()->route('items.group-parent-detail', $parentId);
        }

        return redirect()->route('items.group-parent-detail-legacy', $group->id);
    }

    public function colorwayEdit(ItemGroup $group)
    {
        Gate::authorize(ItemGroup::getPermissions()['edit']);

        $group->load(['items.tags']);
        $items = $group->items->sortBy(fn (Item $item) => $this->identityBuilder->itemSizeCode($item) ?? '')->values();
        $sample = $items->first();

        if ($sample === null) {
            $redirectGroup = $this->resolveColorwayEditGroupFallback($group);

            if ($redirectGroup) {
                return redirect()->route('items.colorway-edit', $redirectGroup);
            }

            abort(404);
        }

        $itemType = $sample->type;
        $titleForm = \App\Support\ItemCatalogTitleForm::forItem($sample, $this->identityBuilder);
        $usesPlaceholder = $titleForm['uses_placeholder'];
        $color = $this->identityBuilder->itemColorInfo($sample);
        $typeTag = $sample->tags->firstWhere('type', Tag::TYPE_TYPE);
        $resolvedSampleWarna = $this->identityBuilder->warnaTagForItem($sample);
        $parentId = (int) ($group->parent_id ?? 0);
        if ($parentId <= 0) {
            ItemPricing::ensureParentForItem($sample);
            $parentId = (int) $group->fresh()->parent_id;
        }

        $identityBuilder = $this->identityBuilder;
        $items->each(fn (Item $item) => $item->setRelation('group', $group));
        $sizeRows = $items->map(function (Item $item) use ($itemType, $typeTag, $identityBuilder) {
            $sizeTag = $item->tags->firstWhere('type', Tag::TYPE_SIZE);
            $warnaTag = $identityBuilder->warnaTagForItem($item);
            $pricing = ItemPricing::formState($item);
            $canonicalCode = $identityBuilder->buildCodeOrStored(
                $itemType,
                (string) $item->pcode,
                $typeTag,
                $warnaTag,
                $sizeTag,
                (string) $item->code,
            );

            return [
                'id' => $item->id,
                'code' => $canonicalCode,
                'name' => $item->name,
                'size_tag_id' => $sizeTag?->id,
                'size_code' => $sizeTag?->code ?? '—',
                'size_name' => $sizeTag?->name ?? '—',
                'warna_code' => $warnaTag?->code ?? '',
                'description' => old('items.'.$item->id.'.description', $item->catalogDescription()),
                'description2' => old('items.'.$item->id.'.description2', $item->catalogDescription2()),
                'ongkir' => old('items.'.$item->id.'.ongkir', (string) ($item->ongkir ?? 0)),
                'pricing' => $pricing,
                'effective_price' => $pricing['price']['effective'] ?? 0,
                'effective_reseller_price' => $pricing['reseller_price']['effective'] ?? 0,
                'effective_cost' => $pricing['cost']['effective'] ?? 0,
                'effective_cost_cnh' => $pricing['cost_cnh']['effective'] ?? 0,
                'restock_urgent_threshold' => old(
                    'items.'.$item->id.'.restock_urgent_threshold',
                    $item->restock_urgent_threshold
                ),
                'show_url' => $item->showUrl(),
            ];
        })->all();

        $previewRows = collect($sizeRows)->map(fn (array $row) => [
            'code' => $row['code'],
            'size_code' => $row['size_code'],
        ])->values()->all();

        $parentKey = $this->identityBuilder->itemParentKey($sample);
        $parentRecord = \App\Models\ItemParentPrice::query()->where('parent_key', $parentKey)->first();
        $parentProductName = trim((string) ($parentRecord?->product_name ?? ''));
        $parentDescription = \App\Support\ItemCatalog::parentDescriptionForKey($parentKey);
        $parentDescription2 = \App\Support\ItemCatalog::parentDescription2ForKey($parentKey);
        $group->loadMissing('parent');
        $parentCatalogUrl = $group->parent !== null
            ? trim((string) ($group->parent->url ?? ''))
            : '';

        $itemTypeEnum = $sample->type;

        return view('items.colorway-edit', array_merge($this->formProps($itemTypeEnum), [
            'group' => $group,
            'sample' => $sample,
            'curType' => optional($typeTag)->id,
            'curJahit' => optional($sample->tags->firstWhere('type', Tag::TYPE_JAHIT))->id,
            'curWarna' => $resolvedSampleWarna?->id,
            'sizeRows' => $sizeRows,
            'previewRows' => $previewRows,
            'productTitle' => $titleForm['stored_title'],
            'titleForm' => $titleForm,
            'parentProductName' => $parentProductName,
            'parentDescription' => $parentDescription,
            'parentDescription2' => $parentDescription2,
            'usesPlaceholder' => $usesPlaceholder,
            'color' => $color,
            'parentId' => $parentId,
            'parentCatalogUrl' => $parentCatalogUrl,
            'isAsset' => $itemType === ItemType::ASSET_LANCAR,
            'flash' => ['success' => session('success'), 'error' => session('error')],
        ]));
    }

    public function colorwayUpdate(Request $request, ItemGroup $group)
    {
        Gate::authorize(ItemGroup::getPermissions()['edit']);

        $group->load(['items']);
        $itemIds = $group->items->pluck('id')->all();
        $sample = $group->items->first();
        abort_if($sample === null, 404);

        $isAsset = $sample->type === ItemType::ASSET_LANCAR;

        $rules = [
            'pcode' => ['required', 'string', 'max:255'],
            'product_name' => ['nullable', 'string', 'max:255'],
            'url' => ['nullable', 'string', 'max:255'],
            'image' => ['nullable', 'image', 'max:5120'],
            'items' => ['required', 'array'],
            'new_items' => ['nullable', 'array'],
        ];

        foreach ($itemIds as $itemId) {
            $rules["items.{$itemId}.size_tag_id"] = ['required', 'integer'];
            $rules["items.{$itemId}.description"] = ['nullable', 'string'];
            $rules["items.{$itemId}.description2"] = ['nullable', 'string'];
            $rules["items.{$itemId}.ongkir"] = ['nullable', 'numeric', 'min:0'];
            $rules["items.{$itemId}.restock_urgent_threshold"] = ['nullable', 'integer', 'min:1'];
            foreach (ItemPricing::FIELDS as $field) {
                $rules["items.{$itemId}.pricing.{$field}.scope"] = ['nullable', 'in:size,colorway,group'];
                $rules["items.{$itemId}.pricing.{$field}.value"] = ['nullable', 'numeric', 'min:0'];
            }
        }

        $newItemKeys = array_keys($request->input('new_items', []));
        foreach ($newItemKeys as $newKey) {
            $rules["new_items.{$newKey}.size_tag_id"] = ['required', 'integer'];
            $rules["new_items.{$newKey}.description"] = ['nullable', 'string'];
            $rules["new_items.{$newKey}.description2"] = ['nullable', 'string'];
            $rules["new_items.{$newKey}.ongkir"] = ['nullable', 'numeric', 'min:0'];
            $rules["new_items.{$newKey}.restock_urgent_threshold"] = ['nullable', 'integer', 'min:1'];
            foreach (ItemPricing::FIELDS as $field) {
                $rules["new_items.{$newKey}.pricing.{$field}.scope"] = ['nullable', 'in:size,colorway,group'];
                $rules["new_items.{$newKey}.pricing.{$field}.value"] = ['nullable', 'numeric', 'min:0'];
            }
        }

        $rules = array_merge($rules, [
            'tags.types' => $isAsset ? ['required'] : ['required'],
            'tags.warna' => ['required'],
            'tags.jahit' => $isAsset ? ['nullable'] : ['required'],
        ]);

        $request->validate($rules, [
            'product_name.required' => 'Product name is required.',
            'tags.warna.required' => 'Please select a color (warna).',
            'tags.types.required' => 'Please select a type (SKU prefix).',
            'tags.jahit.required' => 'Please select a jahit tag.',
        ]);

        $itemRows = [];
        foreach ($itemIds as $itemId) {
            $row = $request->input("items.{$itemId}", []);
            $itemRows[] = $this->colorwayMatrixRowFromRequest($row, (int) $itemId);
        }

        $newItemRows = [];
        foreach ($request->input('new_items', []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $newItemRows[] = $this->colorwayMatrixRowFromRequest($row);
        }

        try {
            $payload = $request->only([
                'pcode',
                'product_name',
                'url',
            ]);
            $payload['tags'] = $request->input('tags', []);

            $group = $this->itemService->updateColorway(
                $group,
                (object) $payload,
                $itemRows,
                $newItemRows,
                $request->file('image'),
            );

            return redirect()
                ->route('items.colorway-edit', $group)
                ->with('success', 'Colorway updated.');
        } catch (\Exception $e) {
            return back()->withErrors(['message' => $e->getMessage()])->withInput();
        }
    }

    public function updateGroup(Request $request, ItemGroup $group)
    {
        Gate::authorize(ItemGroup::getPermissions()['edit']);

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ], [
            'name.required' => 'Product name is required.',
        ]);

        try {
            $this->itemService->renameGroupProductName($group, $request->input('name'));

            $sample = $group->items()->with(['tags', 'group'])->first();
            $parentId = $sample !== null
                ? $this->groupHierarchy->parentIdForItem($sample)
                : null;
            $redirect = $parentId !== null
                ? route('items.group-parent-detail', $parentId)
                : route('items.group');

            return redirect()
                ->to($redirect)
                ->with('success', 'Colorway product name updated for this color only.');
        } catch (\Exception $e) {
            return back()->withErrors(['message' => $e->getMessage()])->withInput();
        }
    }

    public function groupStats(Request $request, ItemGroup $group)
    {
        Gate::authorize(ItemGroup::getPermissions()['view']);

        $from = $request->input('from', now()->subMonths(11)->startOfMonth()->toDateString());
        $to = $request->input('to', now()->endOfMonth()->toDateString());

        $data = \App\Models\StatSell::select([
            'type as transaction_type',
            \DB::raw("DATE_FORMAT(STR_TO_DATE(CONCAT(tahun, '-', bulan, '-01'), '%Y-%m-%d'), '%M %Y') as showdate"),
            'bulan', 'tahun',
            \DB::raw('SUM(sum_qty) as total_qty'),
        ])
            ->where('group_id', $group->id)
            ->where(\DB::raw('tahun * 100 + bulan'), '>=', \DB::raw('YEAR("'.$from.'") * 100 + MONTH("'.$from.'")'))
            ->where(\DB::raw('tahun * 100 + bulan'), '<=', \DB::raw('YEAR("'.$to.'") * 100 + MONTH("'.$to.'")'))
            ->groupBy('showdate', 'type', 'bulan', 'tahun')
            ->orderBy('tahun', 'desc')
            ->orderBy('bulan', 'desc')
            ->get();

        return view('items.group-stats', [
            'group' => $group,
            'data' => $data,
            'filters' => ['from' => $from, 'to' => $to],
        ]);
    }

    public function itemTransactions(Request $request, Item $item, ItemTransactionQueryService $queryService)
    {
        Gate::authorize(Item::getPermissions()['view']);

        $filters = $queryService->filtersFromRequest($request);
        $isAsset = $item->type === ItemType::ASSET_LANCAR;
        $formAction = $isAsset
            ? route('assetlancar.transactions', $item)
            : route('items.transactions', $item);

        $transactions = $queryService->apply(
            TransactionDetail::with(['transaction.sender', 'transaction.receiver'])
                ->where('item_id', $item->id)
                ->visibleToUser($request->user())
                ->whereHas('transaction'),
            $request,
        )
            ->paginate(50)
            ->withQueryString();

        return view('items.item-transactions', [
            'item' => $item->load('group'),
            'transactions' => $transactions,
            'isAsset' => $isAsset,
            'filters' => $filters,
            'formAction' => $formAction,
            'resetUrl' => $formAction,
            'partyLookupUrl' => route('items.party-lookup'),
            'selectedParty' => $queryService->resolveSelectedParty($filters['party'], $request->user()),
            'partyId' => $queryService->resolvePartyId($filters['party']),
            'hasActiveFilters' => $queryService->hasActiveFilters($filters),
            'transactionTypes' => Transaction::getTypes(),
        ]);
    }

    public function pcodeName(Request $request)
    {
        $type = ItemType::tryFrom((int) $request->query('type', ItemType::ITEM->value))
            ?? ItemType::ITEM;
        $permissions = Item::getPermissions();
        $create = $type === ItemType::ASSET_LANCAR
            ? $permissions['asset-lancar-create']
            : $permissions['create'];
        $edit = $type === ItemType::ASSET_LANCAR
            ? $permissions['asset-lancar-edit']
            : $permissions['edit'];

        abort_unless(Gate::check($create) || Gate::check($edit), 403);

        $pcode = strtoupper(trim((string) $request->query('pcode', '')));
        $typeCode = strtoupper(trim((string) $request->query('type_code', '')));
        $storedColorwayTitleOnly = $request->boolean('stored_colorway_title_only');

        $catalog = $this->itemService->catalogHintsForPcode(
            $type,
            $pcode,
            $typeCode !== '' ? $typeCode : null,
            $storedColorwayTitleOnly,
        );

        return response()->json([
            'pcode' => $pcode,
            'product_name' => $catalog['product_name'] ?? null,
            'description' => $catalog['description'] ?? '',
            'description2' => $catalog['description2'] ?? '',
            'url' => $catalog['url'] ?? '',
            'price' => $catalog['price'] ?? 0,
            'cost' => $catalog['cost'] ?? 0,
            'cost_cnh' => $catalog['cost_cnh'] ?? 0,
            'reseller_price' => $catalog['reseller_price'] ?? 0,
            'found' => $catalog !== null,
        ]);
    }

    public function partyLookup(Request $request)
    {
        $permissions = Item::getPermissions();
        abort_unless(
            Gate::check($permissions['view']) || Gate::check($permissions['asset-lancar-view']),
            403
        );

        $search = trim((string) $request->query('search', ''));
        if (strlen($search) <= 2) {
            return response()->json([]);
        }

        $pattern = LikeSearch::contains($search);
        $results = Addrbook::query()
            ->visibleToUser($request->user())
            ->whereIn('customers.type', Addrbook::itemTransactionPartyTypes())
            ->where(function ($q) use ($pattern) {
                $q->where('customers.name', 'like', $pattern)
                    ->orWhere('customers.id', 'like', $pattern);
            })
            ->leftJoin('customerstat', 'customers.id', '=', 'customerstat.customer_id')
            ->select(
                'customers.id',
                'customers.name',
                'customers.ppn',
                'customers.type',
                'customers.ledger_hint',
                'customerstat.balance'
            )
            ->orderBy('customers.name')
            ->limit(8)
            ->get();

        return response()->json($results);
    }

    public function itemStats(Request $request, Item $item)
    {
        $p = Item::getPermissions();
        Gate::authorize($item->type === ItemType::ASSET_LANCAR ? $p['asset-lancar-view'] : $p['view']);

        $periodDays = $this->itemStats->normalizePeriodDays($request->query('period', 90));
        $warehouseId = $request->query('warehouse_id') ? (int) $request->query('warehouse_id') : null;
        $stats = $this->itemStats->monthlyBreakdown($item->id, $periodDays, $warehouseId);

        return view('items.item-stats', [
            'item' => $item->load('group'),
            'months' => $stats['months'],
            'totals' => $stats['totals'],
            'hasData' => $stats['has_data'],
            'warehouses' => $this->itemStats->warehouses(),
            'periodOptions' => ItemStatsService::periodOptions(),
            'filters' => [
                'period' => $periodDays,
                'warehouse_id' => $warehouseId,
            ],
            'isAsset' => $item->type === ItemType::ASSET_LANCAR,
        ]);
    }

    private function isJson(Request $r): bool
    {
        return ($r->wantsJson() || $r->has('json')) && ! $r->header('X-Inertia');
    }

    protected function duplicateCreateView(Item $item)
    {
        $permissions = Item::getPermissions();
        Gate::authorize($item->type === ItemType::ASSET_LANCAR
            ? $permissions['asset-lancar-create']
            : $permissions['create']);

        $item->load(['group', 'tags']);
        $isAsset = $item->type === ItemType::ASSET_LANCAR;
        $productTitle = $this->identityBuilder->productDisplayName(
            $item->type,
            (string) ($item->group?->name ?: $item->name),
            (string) ($item->group?->variant ?? ''),
            (string) ($item->group?->master ?? ''),
        );

        $legacyAssetProductName = '';
        if ($isAsset && ! $item->group) {
            $legacyAssetProductName = str_contains($item->name, ' - ')
                ? trim(explode(' - ', $item->name, 2)[0])
                : $item->name;
        }

        $formItem = [
            'pcode' => old('pcode', $item->pcode),
            'product_name' => old('product_name', $productTitle !== '' && strtoupper($productTitle) !== strtoupper((string) $item->pcode)
                ? $productTitle
                : ($legacyAssetProductName ?: '')),
            'price' => old('price', $item->price),
            'cost' => old('cost', $item->cost),
            'cost_cnh' => old('cost_cnh', $item->cost_cnh),
            'description' => old('description', $item->catalogDescription()),
            'description2' => old('description2', $item->catalogDescription2()),
            'url' => old('url', optional($item->group)->url),
            'restock_urgent_threshold' => old('restock_urgent_threshold', $item->restock_urgent_threshold),
        ];

        return view('items.create', array_merge($this->formProps($item->type), [
            'formItem' => $formItem,
            'pricingState' => ItemPricing::formState($item),
            'curType' => optional($item->tags->firstWhere('type', Tag::TYPE_TYPE))->id,
            'curJahit' => optional($item->tags->firstWhere('type', Tag::TYPE_JAHIT))->id,
            'curWarna' => optional($item->tags->firstWhere('type', Tag::TYPE_WARNA))->id,
            'duplicateFrom' => $item,
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function colorwayMatrixRowFromRequest(array $row, ?int $id = null): array
    {
        $normalized = [
            'size_tag_id' => isset($row['size_tag_id']) ? (int) $row['size_tag_id'] : null,
            'description' => array_key_exists('description', $row) ? (string) ($row['description'] ?? '') : null,
            'description2' => array_key_exists('description2', $row) ? (string) ($row['description2'] ?? '') : null,
            'ongkir' => array_key_exists('ongkir', $row) ? $row['ongkir'] : null,
            'restock_urgent_threshold' => $row['restock_urgent_threshold'] ?? null,
            'pricing' => $row['pricing'] ?? null,
        ];

        if ($id !== null) {
            $normalized['id'] = $id;
        }

        return $normalized;
    }

    private function formProps(ItemType $t): array
    {
        $isAsset = $t === ItemType::ASSET_LANCAR;

        return [
            'brands' => $this->brandOptions(),
            'jahitTags' => Tag::tagsForItemForm($t, Tag::TYPE_JAHIT),
            'typeTags' => Tag::typeTagsForItem($t),
            'sizeTags' => Tag::tagsForItemForm($t, Tag::TYPE_SIZE),
            'warnaTags' => Tag::tagsForItemForm($t, Tag::TYPE_WARNA),
            'itemType' => $t->value,
            'isAsset' => $isAsset,
            'showDecimalQuantityOption' => ItemInventorySettings::showDecimalQuantityOptionOnForm($t),
            'assetPcodeSuggestions' => $isAsset
                ? Item::query()
                    ->where('type', ItemType::ASSET_LANCAR)
                    ->whereNotNull('pcode')
                    ->distinct()
                    ->orderBy('pcode')
                    ->limit(100)
                    ->pluck('pcode')
                : collect(),
        ];
    }

    private function tagGroupsForList(ItemType $itemType): \Illuminate\Support\Collection
    {
        $tags = Tag::all()->groupBy('type');
        $tags[Tag::TYPE_TYPE] = Tag::typeTagsForItem($itemType);

        return $tags;
    }

    private function brandOptions(): array
    {
        return collect(ItemBrand::cases())->map(fn ($b) => ['value' => $b->value, 'label' => $b->label()])->values()->all();
    }

    private function typeOptions(): array
    {
        return collect(ItemType::cases())->map(fn ($t) => ['value' => $t->value, 'label' => $t->label()])->values()->all();
    }

    private function itemPermissions(ItemType $t): array
    {
        $u = auth()->user();
        $p = Item::getPermissions();

        return [
            'create' => $u->can($p['create']),
            'create_asset' => $u->can($p['asset-lancar-create']),
            'edit' => $u->can($p['edit']),
            'edit_asset' => $u->can($p['asset-lancar-edit']),
            'delete' => $u->can($p['delete']),
            'delete_asset' => $u->can($p['asset-lancar-delete']),
            'view_cost' => $u->can($p['cost-view']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pricingValidationRules(bool $requireAssetCost = false): array
    {
        $rules = [];
        foreach (ItemPricing::FIELDS as $field) {
            $rules["pricing.{$field}.scope"] = ['nullable', 'in:size,colorway,group'];
            $valueRules = ['nullable', 'numeric', 'min:0'];
            if ($requireAssetCost && $field === 'cost') {
                $valueRules = ['required_without:cost', 'nullable', 'numeric', 'min:0.01'];
            }
            $rules["pricing.{$field}.value"] = $valueRules;
        }

        $rules['price'] = ['nullable', 'numeric', 'min:0'];
        $rules['cost_cnh'] = ['nullable', 'numeric', 'min:0'];
        $rules['reseller_price'] = ['nullable', 'numeric', 'min:0'];
        $rules['item_reseller_price'] = ['nullable', 'numeric', 'min:0'];
        $rules['cost'] = $requireAssetCost
            ? ['required_without:pricing.cost.value', 'nullable', 'numeric', 'min:0.01']
            : ['nullable', 'numeric', 'min:0'];

        return $rules;
    }

    /**
     * After a colorway save, SKUs may live on a different item_group row (canonical master/variant).
     * Follow them when the URL still points at an empty legacy group.
     */
    private function resolveColorwayEditGroupFallback(ItemGroup $group): ?ItemGroup
    {
        $master = trim((string) ($group->master ?? ''));
        $variant = trim((string) ($group->variant ?? ''));

        if ($master !== '') {
            $match = ItemGroup::query()
                ->where('id', '!=', $group->id)
                ->where('master', $master)
                ->when($variant !== '', fn ($query) => $query->where('variant', $variant))
                ->whereHas('items')
                ->orderBy('id')
                ->first();

            if ($match) {
                return $match;
            }
        }

        $pcodeHints = array_values(array_unique(array_filter([
            strtoupper(trim((string) ($group->name ?? ''))),
            $master !== '' && $variant !== '' ? strtoupper("{$master}-{$variant}") : '',
            $this->identityBuilder->normalizeManufacturedPcode($master),
        ])));

        foreach ($pcodeHints as $pcodeHint) {
            if ($pcodeHint === '') {
                continue;
            }

            $groupId = Item::query()
                ->where('group_id', '!=', $group->id)
                ->where('group_id', '>', 0)
                ->whereRaw('UPPER(TRIM(pcode)) = ?', [$pcodeHint])
                ->orderBy('id')
                ->value('group_id');

            if ($groupId) {
                $match = ItemGroup::query()->whereKey($groupId)->whereHas('items')->first();
                if ($match) {
                    return $match;
                }
            }
        }

        return null;
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function authorizeItemMarketplaceSyncView(Item $item): void
    {
        Gate::authorize($item->isAssetLancar()
            ? Item::getPermissions()['asset-lancar-view']
            : Item::getPermissions()['view']);
        Gate::authorize(\App\Models\ItemMarketplaceStockSync::getPermissions()['view']);
    }

    /**
     * @return list<int>
     */
    private function resolveMarketplaceSyncPushWarehouses(
        Item $item,
        int $warehouseId,
        \App\Services\Marketplace\TransactionMarketplaceListingItemChannels $itemChannels,
        \App\Services\Marketplace\MarketplaceListingPushTargetResolver $targets,
    ): array {
        if ($warehouseId > 0) {
            if ($itemChannels->pushableChannelsForItem($item, $warehouseId) === []) {
                return [];
            }

            return [$warehouseId];
        }

        $ids = $this->mappedListingWarehouseIds();

        $pushable = [];
        foreach ($ids as $whId) {
            if ($itemChannels->pushableChannelsForItem($item, $whId) !== []) {
                $pushable[] = $whId;
            }
        }

        return $pushable;
    }

    /**
     * @return list<int>
     */
    private function mappedListingWarehouseIds(): array
    {
        $mapped = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('marketplace_warehouse_syncs')) {
            $mapped = \App\Models\MarketplaceWarehouseSync::query()
                ->distinct()
                ->pluck('warehouse_id')
                ->map(static fn ($id) => (int) $id)
                ->filter(static fn (int $id) => $id > 0)
                ->all();
        }
        if ($mapped === [] && \Illuminate\Support\Facades\Schema::hasTable('shopee_syncs')) {
            $mapped = \App\Models\Shopeesync::query()
                ->distinct()
                ->pluck('warehouse_id')
                ->map(static fn ($id) => (int) $id)
                ->filter(static fn (int $id) => $id > 0)
                ->all();
        }
        if ($mapped === [] && \Illuminate\Support\Facades\Schema::hasTable('tiktok_shop_syncs')) {
            $mapped = \App\Models\TiktokShopSync::query()
                ->distinct()
                ->pluck('warehouse_id')
                ->map(static fn ($id) => (int) $id)
                ->filter(static fn (int $id) => $id > 0)
                ->all();
        }

        return array_values(array_unique($mapped));
    }

    private function fetchShopeeStock(Item $item, \App\Services\Shopee\ShopeeStockApiService $stockApi): array
    {
        if ((int) $item->shopee_item_id <= 0) {
            return ['Item belum terhubung ke Shopee', []];
        }

        if (! $stockApi->isReady()) {
            return ['Shopee STOCK CHECKER belum ter-authorize (OAuth terpisah dari Shopee Ads)', []];
        }

        $snapshot = $stockApi->stockSnapshotForItem(
            (int) $item->shopee_item_id,
            (int) ($item->shopee_model_id ?? 0),
            null,
            (string) $item->code,
        );

        if ($snapshot === null) {
            return ['Stok Shopee tidak ditemukan untuk item/model ini', []];
        }

        return ['ok', $snapshot];
    }

    private function fetchJubelio(Item $item, JubelioService $s): array
    {
        if ($item->jubelio_item_id <= 0) {
            return ['Item belum terhubung', []];
        }

        try {
            $r = $s->post('https://api2.jubelio.com/inventory/items/all-stocks/', [
                'ids' => [$item->jubelio_item_id],
            ]);

            if (! $r) {
                return ['Gagal otentikasi', []];
            }

            if ($r->successful()) {
                $j = $r->json();

                return empty($j['data']) ? ['Item tidak ditemukan', []] : ['ok', $j['data'][0]];
            }

            return ['Gagal: '.$r->status(), []];
        } catch (\Exception $e) {
            return ['Error: '.$e->getMessage(), []];
        }
    }

    /**
     * @param  array<int, array{sku: ?string, name: ?string}>  $linkListingLabels
     * @return array{sku: ?string, name: ?string}
     */
    private function primaryShopeeListingLabels(
        Item $item,
        array $linkListingLabels,
        \App\Services\Shopee\ShopeeStockApiService $stockApi,
    ): array {
        $primaryLink = \App\Support\ItemMarketplaceLinkUi::shopeeRows(
            $item->relationLoaded('marketplaceLinks') ? $item->marketplaceLinks : collect(),
        )->first();

        if ($primaryLink !== null) {
            return \App\Support\ItemMarketplaceLinkListingLabels::forLink($primaryLink, $linkListingLabels);
        }

        $itemId = (int) $item->shopee_item_id;
        $modelId = (int) ($item->shopee_model_id ?? 0);
        if ($itemId <= 0 || $modelId <= 0 || ! $stockApi->isReady()) {
            return ['sku' => null, 'name' => null];
        }

        $row = $stockApi->listingLabelsForPairs([
            ['item_id' => $itemId, 'model_id' => $modelId],
        ])[$itemId.':'.$modelId] ?? null;

        return [
            'sku' => is_array($row) ? ($row['marketplace_sku'] ?? null) : null,
            'name' => is_array($row) ? ($row['marketplace_name'] ?? null) : null,
        ];
    }

    /**
     * @param  array<int, array{sku: ?string, name: ?string}>  $linkListingLabels
     * @return array{sku: ?string, name: ?string}
     */
    private function primaryTikTokListingLabels(Item $item, array $linkListingLabels): array
    {
        $primaryLink = \App\Support\ItemMarketplaceLinkUi::tiktokRows(
            $item->relationLoaded('marketplaceLinks') ? $item->marketplaceLinks : collect(),
        )->first();

        if ($primaryLink !== null) {
            return \App\Support\ItemMarketplaceLinkListingLabels::forLink($primaryLink, $linkListingLabels);
        }

        if (! filled($item->tiktok_shop_product_id) || ! filled($item->tiktok_shop_sku_id)) {
            return ['sku' => null, 'name' => null];
        }

        return ['sku' => null, 'name' => null];
    }
}
