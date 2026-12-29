<?php

namespace App\Http\Controllers;

use App\Enums\AddrbookType;
use App\Enums\ItemType;
use App\Enums\TransactionType;
use App\Http\Requests\StoreAddrbookRequest;
use App\Http\Requests\UpdateAddrbookRequest;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Location;
use App\Models\Operation;
use App\Models\ReportingEntity;
use App\Models\ReportingLedgerRole;
use App\Models\ShopeeStock;
use App\Models\TikTokShop;
use App\Models\Tag;
use App\Services\ExportSellExportService;
use App\Services\ExportSellQueryService;
use App\Services\ItemListFilter;
use App\Services\Shopee\WarehouseShopeeStockService;
use App\Services\TikTokShop\WarehouseTikTokShopService;
use App\Services\WarehouseJubelioStockService;
use App\Services\WarehouseStockExportService;
use App\Services\Warehouse\WarehouseItemAgeService;
use App\Services\TransactionListExportService;
use App\Services\TransactionListFilterService;
use App\Services\WarehouseStockQueryService;
use App\Support\LikeSearch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class AddrbookController extends Controller
{
    public function index(?string $type = null)
    {
        if ($type === null) {
            abort(404);
        }

        Gate::authorize(Addrbook::getPermissions($type)['view']);

        $typeId = null;
        if ($type) {
            $d = collect(Addrbook::getTypes())->firstWhere('slug', $type);
            if (! $d) {
                abort(404);
            }
            $typeId = $d['id'];
        }

        $q = Addrbook::with(['stat'])
            ->visibleToUser(request()->user())
            ->when(request('trashed') === 'with', fn ($q) => $q->withTrashed())
            ->when(request('trashed') === 'only', fn ($q) => $q->onlyTrashed())
            ->when($typeId, fn ($q) => $q->where('type', $typeId))
            ->when(request('type') && ! $typeId, fn ($q) => $q->where('type', request('type')))
            ->when($s = request('search'), function ($q) use ($s) {
                $pattern = LikeSearch::contains($s);

                return $q->where(fn ($q) => $q
                    ->where('name', 'like', $pattern)
                    ->orWhere('contact_person', 'like', $pattern)
                    ->orWhere('id', 'like', $pattern)
                    ->orWhere('phone', 'like', $pattern)
                    ->orWhere('description', 'like', $pattern)
                    ->orWhere('address', 'like', $pattern)
                );
            })
            ->orderBy('name')
            ->orderBy('id');

        // Combobox / autocomplete requests (?json=1)
        if ($this->isJsonRequest()) {
            return $q->limit(20)->get(['id', 'code', 'name', 'alias', 'ppn', 'ppn_included', 'description', 'ledger_hint']);
        }

        $can = [
            'create' => request()->user()?->can(Addrbook::getPermissions($type)['create']) ?? false,
            'edit' => request()->user()?->can(Addrbook::getPermissions($type)['edit']) ?? false,
            'delete' => request()->user()?->can(Addrbook::getPermissions($type)['delete']) ?? false,
            'bank_hidden_balance' => ! (request()->user()?->is_superadmin ?? false) && (request()->user()?->can('addrbook-bank-account-hidden-balance') ?? false),
        ];

        // Tabulator AJAX requests
        if (request()->expectsJson() || request()->ajax()) {
            return response()->json($q->paginate((int) request('size', 50))->withQueryString());
        }

        return view('addrbook.index', [
            'customers' => $q->paginate(50)->withQueryString(),
            'filters' => request()->all(['search', 'type', 'trashed']),
            'can' => $can,
            'current_type' => $type,
            'ppn_rate' => (float) \App\Models\Setting::getValue('ppn_rate', 11),
            'flash' => ['success' => session('success'), 'error' => session('error')],
        ]);
    }

    public function create(?string $type = null)
    {
        if ($type === null) {
            abort(404);
        }

        Gate::authorize(Addrbook::getPermissions($type)['create']);

        $pt = null;
        if ($type) {
            $d = collect(Addrbook::getTypes())->firstWhere('slug', $type);
            $pt = $d ? $d['id'] : null;
        }

        return view('addrbook.create', [
            'types' => Addrbook::getTypes(),
            'preselected_type_id' => $pt,
            'current_type' => $type,
            'ppn_rate' => (float) \App\Models\Setting::getValue('ppn_rate', 11),
            ...$this->locationFormProps(),
            ...$this->arrangementFormProps(),
            ...$this->reportingFormProps(),
        ]);
    }

    public function store(StoreAddrbookRequest $r)
    {
        $td = collect(Addrbook::getTypes())->firstWhere('id', $r->type);
        Gate::authorize(Addrbook::getPermissions($td['slug'] ?? null)['create']);

        $a = Addrbook::create($r->safe()->except(['location_ids', 'arrangement_source_ids', 'initial_balance', 'ledger_role']));
        $a->stat()->create(['balance' => $r->input('initial_balance', 0)]);
        $this->syncAddrbookLocations($a, $r->input('location_ids', []));
        $this->syncArrangementSources($a, $r->input('arrangement_source_ids', []));
        $this->syncLedgerRole($a, $r->input('ledger_role'));

        return redirect()->to(Addrbook::typeIndexRoute((int) $a->type))->with('success', 'Created.');
    }

    public function show(Addrbook $addrbook)
    {
        $a = $addrbook;
        $slug = $this->addrbookTypeSlug($a);
        Gate::authorize(Addrbook::getPermissions($slug)['view']);
        $this->authorizeAddrbookLocation($a);

        $load = ['stat', 'dailies' => fn ($q) => $q->latest('date')->limit(50)];

        if ($this->addrbookIsWarehouse($a)) {
            $load[] = 'items';
        }

        $a->load($load);

        if ($this->addrbookIsWarehouse($a) && $a->relationLoaded('items')) {
            $a->items->each(function ($i) {
                $c = ($i->type instanceof ItemType && $i->type === ItemType::ASSET_LANCAR)
                    ? (float) $i->cost
                    : (float) $i->price * 0.3;
                $i->calculated_cost = $c;
                $i->total_calculated_cost = $c * (float) ($i->pivot->quantity ?? 0);
            });
        }

        return view('addrbook.show', [
            'addrbook' => $a,
            'ppn_rate' => (float) \App\Models\Setting::getValue('ppn_rate', 11),
            'flash' => ['success' => session('success'), 'error' => session('error')],
        ]);
    }

    public function showType(string $type, Addrbook $addrbook)
    {
        return $this->show($addrbook);
    }

    public function transactionsType(string $type, Addrbook $addrbook)
    {
        return app()->call([$this, 'transactions'], ['id' => $addrbook->id]);
    }

    public function transactionsTypeExport(string $type, Addrbook $addrbook)
    {
        return app()->call([$this, 'transactionsExport'], ['id' => $addrbook->id]);
    }

    public function itemsType(string $type, Addrbook $addrbook)
    {
        return app()->call([$this, 'items'], ['id' => $addrbook->id]);
    }

    public function itemsMarketplaceStockType(string $type, Addrbook $addrbook)
    {
        return app()->call([$this, 'itemsMarketplaceStock'], ['id' => $addrbook->id]);
    }

    public function statType(string $type, Addrbook $addrbook)
    {
        return $this->stat($addrbook->id);
    }

    public function itemSalesType(string $type, Addrbook $addrbook)
    {
        return app()->call([$this, 'itemSales'], ['id' => $addrbook->id]);
    }

    public function itemSalesTypeExport(string $type, Addrbook $addrbook)
    {
        return app()->call([$this, 'itemSalesExport'], ['id' => $addrbook->id]);
    }

    public function itemsTypeExport(string $type, Addrbook $addrbook)
    {
        return app()->call([$this, 'itemsExport'], ['id' => $addrbook->id]);
    }

    public function itemAge($id, Request $request, WarehouseItemAgeService $ageService)
    {
        $a = Addrbook::withTrashed()->findOrFail($id);
        if (! Addrbook::typeHasWarehouseStock((int) $a->type)) {
            abort(404);
        }
        Gate::authorize(Addrbook::getPermissions($this->addrbookTypeSlug($a))['warehouse-items']);
        $this->authorizeAddrbookLocation($a);

        $staleMonths = $ageService->resolveStaleMonths($request);
        $items = $ageService->paginate($a, $request, $request->user());
        $ageMeta = $ageService->decorateRows($items->getCollection(), null, $staleMonths);

        return view('addrbook.item-age', [
            'addrbook' => $a,
            'items' => $items,
            'ageMeta' => $ageMeta,
            'staleMonths' => $staleMonths,
            'perPage' => $ageService->resolvePerPage($request),
            'filters' => $request->only(['sort', 'show0', 'stale_months', 'stale_only']),
            'can' => [
                'bank_hidden_balance' => ! (request()->user()?->is_superadmin ?? false) && (request()->user()?->can('addrbook-bank-account-hidden-balance') ?? false),
            ],
            'flash' => ['success' => session('success'), 'error' => session('error')],
        ]);
    }

    public function itemAgeType(string $type, Addrbook $addrbook)
    {
        return app()->call([$this, 'itemAge'], ['id' => $addrbook->id]);
    }

    public function edit(Addrbook $addrbook)
    {
        $a = $addrbook;
        Gate::authorize(Addrbook::getPermissions($this->addrbookTypeSlug($a))['edit']);
        $this->authorizeAddrbookLocation($a);

        return view('addrbook.edit', [
            'addrbook' => $a->load(['stat', 'locations', 'arrangementSources', 'reportingLedgerRole']),
            'types' => Addrbook::getTypes(),
            'ppn_rate' => (float) \App\Models\Setting::getValue('ppn_rate', 11),
            ...$this->locationFormProps($a),
            ...$this->arrangementFormProps($a),
            ...$this->reportingFormProps($a),
        ]);
    }

    public function editType(string $type, Addrbook $addrbook)
    {
        return $this->edit($addrbook);
    }

    public function update(UpdateAddrbookRequest $r, Addrbook $addrbook)
    {
        $a = $addrbook;
        Gate::authorize(Addrbook::getPermissions($this->addrbookTypeSlug($a))['edit']);
        $a->update($r->safe()->except(['location_ids', 'arrangement_source_ids', 'ledger_role']));
        $this->syncAddrbookLocations($a, $r->input('location_ids', []));
        $this->syncArrangementSources($a, $r->input('arrangement_source_ids', []));
        $this->syncLedgerRole($a, $r->input('ledger_role'));

        return redirect()->to(Addrbook::typeIndexRoute((int) $a->type))->with('success', 'Updated.');
    }

    public function transactions($id, Request $request, TransactionListFilterService $listFilter)
    {
        $a = Addrbook::withTrashed()->findOrFail($id);
        Gate::authorize(Addrbook::getPermissions($this->addrbookTypeSlug($a))['view']);
        $this->authorizeAddrbookLocation($a);

        $q = $this->addrbookTransactionsQuery($a, $request, $listFilter);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json($q->paginate((int) $request->input('size', 50))->withQueryString());
        }

        return view('addrbook.transactions', [
            'addrbook' => $a,
            'transactions' => $q->paginate(50)->withQueryString(),
            'transactionTypes' => \App\Models\Transaction::getTypes(),
            'filters' => $request->all(['from', 'to', 'type', 'invoice', 'total', 'order_date']),
            'can' => [
                'edit_transaction' => request()->user()?->can(\App\Models\Transaction::getPermissions()['edit']) ?? false,
                'delete_transaction' => request()->user()?->can(\App\Models\Transaction::getPermissions()['delete']) ?? false,
                'bank_hidden_balance' => ! (request()->user()?->is_superadmin ?? false) && (request()->user()?->can('addrbook-bank-account-hidden-balance') ?? false),
            ],
            'flash' => ['success' => session('success'), 'error' => session('error')],
        ]);
    }

    public function transactionsExport($id, Request $request, TransactionListFilterService $listFilter, TransactionListExportService $exportService)
    {
        $a = Addrbook::withTrashed()->findOrFail($id);
        Gate::authorize(Addrbook::getPermissions($this->addrbookTypeSlug($a))['view']);
        $this->authorizeAddrbookLocation($a);

        $user = $request->user();
        $hideBank = ! ($user?->is_superadmin ?? false) && ($user?->can('addrbook-bank-account-hidden-balance') ?? false);

        $slug = str($a->name)->slug()->limit(40, '');
        $timestamp = now()->format('Y-m-d-His');
        $rows = $this->addrbookTransactionsQuery($a, $request, $listFilter)->cursor();

        if ($request->input('format') === 'csv') {
            return $exportService->downloadCsv(
                $rows,
                sprintf('%s-transactions-%s.csv', $slug, $timestamp),
                $hideBank,
            );
        }

        return $exportService->downloadExcel(
            $rows,
            $hideBank,
            sprintf('%s-transactions-%s.xlsx', $slug, $timestamp),
        );
    }

    protected function addrbookTransactionsQuery(Addrbook $a, Request $request, TransactionListFilterService $listFilter): \Illuminate\Database\Eloquent\Builder
    {
        $q = $listFilter->applyCommonFilters(
            \App\Models\Transaction::query()
                ->where(fn ($q) => $q
                    ->where('sender_id', $a->id)
                    ->orWhere('receiver_id', $a->id)
                )
                ->visibleToUser($request->user())
                ->with(['sender', 'receiver', 'user']),
            $request,
        );

        if ($request->input('order_date', 'date') === 'created_at') {
            $q->orderBy('created_at', 'desc');
        } else {
            $q->orderBy('date', 'desc')->orderBy('id', 'desc');
        }

        return $q;
    }

    public function items($id, Request $request, WarehouseStockQueryService $queryService, WarehouseJubelioStockService $jubelioStockService, WarehouseShopeeStockService $shopeeStockService, WarehouseTikTokShopService $tiktokShopService)
    {
        $a = Addrbook::withTrashed()->findOrFail($id);
        if (! Addrbook::typeHasWarehouseStock((int) $a->type)) {
            abort(404);
        }
        Gate::authorize(Addrbook::getPermissions($this->addrbookTypeSlug($a))['warehouse-items']);
        $this->authorizeAddrbookLocation($a);

        $query = $queryService->buildItemsQuery($a, $request);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json($query->paginate($queryService->resolvePerPage($request))->withQueryString());
        }

        $items = $query->paginate($queryService->resolvePerPage($request))->withQueryString();
        $jubelioSync = $jubelioStockService->syncForWarehouse($a->id);
        $jubelioUnlinkedCount = $jubelioSync
            ? $items->getCollection()->filter(fn (Item $item) => (int) $item->jubelio_item_id <= 0)->count()
            : 0;

        $shopeeSync = $shopeeStockService->syncForWarehouse($a->id);
        $canViewShopeeStock = $shopeeSync !== null && Gate::check(ShopeeStock::getPermissions()['view']);
        $shopeeUnlinkedCount = $canViewShopeeStock
            ? $items->getCollection()->filter(fn (Item $item) => (int) $item->shopee_item_id <= 0)->count()
            : 0;

        $hasTikTokWarehouse = $tiktokShopService->hasWarehouseMapping((int) $a->id);
        $canViewTikTokItemLink = Gate::any([
            TikTokShop::getPermissions()['item_link'],
            TikTokShop::getPermissions()['view'],
        ]);
        $tiktokUnlinkedCount = ($hasTikTokWarehouse && $canViewTikTokItemLink)
            ? $items->getCollection()->filter(fn (Item $item) => ! filled($item->tiktok_shop_product_id))->count()
            : 0;

        return view('addrbook.items', [
            'addrbook' => $a,
            'items' => $items,
            'perPage' => $queryService->resolvePerPage($request),
            'filters' => $request->only(array_merge(app(ItemListFilter::class)->filterKeys(), ['sort', 'show0'])),
            'tags' => $this->tagGroupsForWarehouseItems(),
            'marketplaceStockUrl' => route('addrbook.type.items.marketplace-stock', [$this->addrbookTypeSlug($a), $a->id]),
            'marketplaceItemIds' => $items->pluck('id')->values()->all(),
            'jubelioSync' => $jubelioSync,
            'jubelioUnlinkedCount' => $jubelioUnlinkedCount,
            'shopeeSync' => $canViewShopeeStock ? $shopeeSync : null,
            'shopeeUnlinkedCount' => $shopeeUnlinkedCount,
            'hasTikTokWarehouse' => $hasTikTokWarehouse && $canViewTikTokItemLink,
            'tiktokUnlinkedCount' => $tiktokUnlinkedCount,
            'can' => [
                'bank_hidden_balance' => ! (request()->user()?->is_superadmin ?? false) && (request()->user()?->can('addrbook-bank-account-hidden-balance') ?? false),
            ],
            'flash' => ['success' => session('success'), 'error' => session('error')],
        ]);
    }

    public function itemsMarketplaceStock(
        $id,
        Request $request,
        WarehouseJubelioStockService $jubelioStockService,
        WarehouseShopeeStockService $shopeeStockService,
    ) {
        $a = Addrbook::withTrashed()->findOrFail($id);
        if (! Addrbook::typeHasWarehouseStock((int) $a->type)) {
            abort(404);
        }
        Gate::authorize(Addrbook::getPermissions($this->addrbookTypeSlug($a))['warehouse-items']);
        $this->authorizeAddrbookLocation($a);

        $validated = $request->validate([
            'item_ids' => ['required', 'array', 'max:'.WarehouseStockQueryService::PER_PAGE],
            'item_ids.*' => ['integer', 'min:1'],
            'include_jubelio' => ['sometimes', 'boolean'],
            'include_shopee' => ['sometimes', 'boolean'],
        ]);

        $includeJubelio = $request->boolean('include_jubelio', true);
        $includeShopee = $request->boolean('include_shopee', false);

        $itemIds = array_values(array_unique(array_map('intval', $validated['item_ids'])));
        if ($itemIds === []) {
            return response()->json([
                'jubelio' => null,
                'shopee' => null,
            ]);
        }

        $itemsById = $a->items()
            ->whereIn('items.id', $itemIds)
            ->get()
            ->keyBy('id');

        $items = collect($itemIds)
            ->map(fn (int $itemId) => $itemsById->get($itemId))
            ->filter()
            ->values();

        $payload = [
            'jubelio' => null,
            'shopee' => null,
        ];

        $jubelioSync = $jubelioStockService->syncForWarehouse($a->id);
        if ($includeJubelio && $jubelioSync) {
            $payload['jubelio'] = $jubelioStockService->stockDataForItems($jubelioSync, $items);
        }

        $shopeeSync = $shopeeStockService->syncForWarehouse($a->id);
        if ($includeShopee && $shopeeSync && Gate::check(ShopeeStock::getPermissions()['view'])) {
            $payload['shopee'] = $shopeeStockService->stockDataForItems($shopeeSync, $items);
        }

        return response()->json($payload);
    }

    public function itemsExport($id, Request $request, WarehouseStockQueryService $queryService, WarehouseStockExportService $exportService, WarehouseJubelioStockService $jubelioStockService)
    {
        $a = Addrbook::withTrashed()->findOrFail($id);
        if (! Addrbook::typeHasWarehouseStock((int) $a->type)) {
            abort(404);
        }
        Gate::authorize(Addrbook::getPermissions($this->addrbookTypeSlug($a))['warehouse-items']);
        $this->authorizeAddrbookLocation($a);

        $items = $queryService->buildItemsQuery($a, $request)->get();
        $jubelioSync = $jubelioStockService->syncForWarehouse($a->id);
        $jubelioStocks = [];

        if ($jubelioSync) {
            $jubelioStocks = $jubelioStockService->stockDataForItems($jubelioSync, $items)['stocks'];
        }

        return $exportService->download($items, $a->name, $jubelioSync, $jubelioStocks);
    }

    public function itemSales($id, Request $request, ExportSellQueryService $queryService)
    {
        $a = Addrbook::withTrashed()->findOrFail($id);
        if (! Addrbook::typeSupportsItemSales((int) $a->type)) {
            abort(404);
        }
        Gate::authorize(Addrbook::getPermissions($this->addrbookTypeSlug($a))['item-sales']);
        $this->authorizeAddrbookLocation($a);

        $perPage = $queryService->resolvePerPage($request);
        $filters = $queryService->effectiveFilters($request);
        $rows = $queryService->paginateForIndex($request, Auth::user(), $a->id);

        return view('addrbook.item-sales', [
            'addrbook' => $a,
            'rows' => $rows,
            'filters' => $filters,
            'exportQuery' => $queryService->exportQueryFromRequest($request),
            'perPage' => $perPage,
            'typeOptions' => $queryService->typeOptions(),
            'can' => [
                'bank_hidden_balance' => ! (request()->user()?->is_superadmin ?? false) && (request()->user()?->can('addrbook-bank-account-hidden-balance') ?? false),
            ],
            'flash' => ['success' => session('success'), 'error' => session('error')],
        ]);
    }

    public function itemSalesExport($id, Request $request, ExportSellQueryService $queryService, ExportSellExportService $exportService)
    {
        $a = Addrbook::withTrashed()->findOrFail($id);
        if (! Addrbook::typeSupportsItemSales((int) $a->type)) {
            abort(404);
        }
        Gate::authorize(Addrbook::getPermissions($this->addrbookTypeSlug($a))['item-sales']);
        $this->authorizeAddrbookLocation($a);

        $rows = $queryService->rowsForExport($request, Auth::user(), $a->id);

        return $exportService->download(
            $rows,
            $queryService->visibleTransactionColumnsFromRequest($request),
        );
    }

    public function stat($id)
    {
        $a = Addrbook::withTrashed()->findOrFail($id);
        Gate::authorize(Addrbook::getPermissions($this->addrbookTypeSlug($a))['view']);
        $this->authorizeAddrbookLocation($a);

        $mo = request('month');
        $yr = request('year', date('Y'));

        $tx = \App\Models\Transaction::where(fn ($q) => $q
            ->where('sender_id', $a->id)
            ->orWhere('receiver_id', $a->id)
        )
            ->whereYear('date', $yr)
            ->when($mo, fn ($q) => $q->whereMonth('date', $mo))
            ->with(['sender', 'receiver'])
            ->get();

        $ds = [];
        foreach (['cash_in', 'cash_out', 'sell', 'return'] as $m) {
            foreach (['customer', 'reseller', 'journal', 'bank', 'warehouse', 'other'] as $c) {
                $ds[$m][$c] = 0;
            }
            $ds[$m]['total'] = 0;
        }

        foreach ($tx as $t) {
            $op = ($t->sender_id == $a->id) ? $t->receiver : $t->sender;
            if (! $op) {
                continue;
            }

            $cat = $this->categorizeAddrbook($op);
            $amt = (float) $t->total;
            $txType = $t->type instanceof TransactionType ? $t->type->value : $t->type;

            if ($txType == TransactionType::CashIn->value) {
                $ds['cash_in'][$cat] += $amt;
                $ds['cash_in']['total'] += $amt;
            } elseif ($txType == TransactionType::CashOut->value) {
                $ds['cash_out'][$cat] += $amt;
                $ds['cash_out']['total'] += $amt;
            } elseif ($txType == TransactionType::Sell->value) {
                $ds['sell'][$cat] += $amt;
                $ds['sell']['total'] += $amt;
            } elseif ($txType == TransactionType::Return->value) {
                $ds['return'][$cat] += $amt;
                $ds['return']['total'] += $amt;
            }
        }

        return view('addrbook.stats', [
            'addrbook' => $a,
            'dataStat' => $ds,
            'filters' => ['month' => (int) $mo, 'year' => (int) $yr],
            'years' => range(date('Y'), date('Y') - 5),
            'can' => [
                'bank_hidden_balance' => ! (request()->user()?->is_superadmin ?? false) && (request()->user()?->can('addrbook-bank-account-hidden-balance') ?? false),
            ],
            'flash' => ['success' => session('success'), 'error' => session('error')],
        ]);
    }

    public function destroy(Addrbook $addrbook)
    {
        $a = $addrbook;
        Gate::authorize(Addrbook::getPermissions($this->addrbookTypeSlug($a))['delete']);

        // Soft delete only — Addrbook uses SoftDeletes on customers.deleted_at.
        $a->delete();

        return redirect()->to(Addrbook::typeIndexRoute((int) $a->type))->with('success', 'Deleted.');
    }

    public function restore(Addrbook $addrbook)
    {
        $a = $addrbook;
        Gate::authorize(Addrbook::getPermissions($this->addrbookTypeSlug($a))['edit']);
        $this->authorizeAddrbookLocation($a);

        if (! $a->trashed()) {
            return redirect()->back()->with('error', 'Entry is not deleted.');
        }

        $a->restore();

        return redirect()->to(Addrbook::typeIndexRoute((int) $a->type))->with('success', 'Restored.');
    }

    private function tagGroupsForWarehouseItems(): \Illuminate\Support\Collection
    {
        $tags = Tag::all()->groupBy('type');
        $tags[Tag::TYPE_TYPE] = Tag::typeTagsForItem(ItemType::ITEM);

        return $tags;
    }

    private function authorizeAddrbookLocation(Addrbook $addrbook): void
    {
        abort_unless(
            app(\App\Services\LocationAccessService::class)->canAccessAddrbook(request()->user(), $addrbook),
            403
        );
    }

    private function isJsonRequest(): bool
    {
        return (request()->wantsJson() || request()->has('json')) && ! request()->header('X-Inertia');
    }

    private function addrbookTypeSlug(Addrbook $a): ?string
    {
        $type = $a->type instanceof AddrbookType
            ? $a->type
            : AddrbookType::tryFrom((int) $a->type);

        return $type?->slug();
    }

    private function addrbookIsWarehouse(Addrbook $a): bool
    {
        return Addrbook::typeIsWarehouse((int) $a->type);
    }

    private function categorizeAddrbook($addrbook): string
    {
        $type = $addrbook->type;
        if ($type instanceof AddrbookType) {
            return match ($type) {
                AddrbookType::Customer => 'customer',
                AddrbookType::Reseller => 'reseller',
                AddrbookType::Account => 'journal',
                AddrbookType::Bank => 'bank',
                AddrbookType::Warehouse, AddrbookType::VirtualWarehouse => 'warehouse',
                default => 'other',
            };
        }

        // Fallback for uncast integer types
        return match ((int) $type) {
            AddrbookType::Customer->value => 'customer',
            AddrbookType::Reseller->value => 'reseller',
            AddrbookType::Account->value => 'journal',
            AddrbookType::Bank->value => 'bank',
            AddrbookType::Warehouse->value, AddrbookType::VirtualWarehouse->value => 'warehouse',
            default => 'other',
        };
    }

    /**
     * @return array{locations: \Illuminate\Support\Collection, selectedLocationIds: \Illuminate\Support\Collection<int, int>}
     */
    private function locationFormProps(?Addrbook $addrbook = null): array
    {
        return [
            'locations' => Location::query()->orderBy('name')->get(),
            'selectedLocationIds' => $addrbook?->locations->pluck('id') ?? collect(),
        ];
    }

    private function syncAddrbookLocations(Addrbook $addrbook, array $locationIds): void
    {
        $type = $addrbook->type instanceof AddrbookType
            ? $addrbook->type
            : AddrbookType::tryFrom((int) $addrbook->type);

        if (! in_array($type, [AddrbookType::Customer, AddrbookType::Warehouse], true)) {
            return;
        }

        $addrbook->locations()->sync($locationIds);
    }

    private function syncArrangementSources(Addrbook $addrbook, array $sourceIds): void
    {
        if ((int) $addrbook->type !== Addrbook::TYPE_WAREHOUSE || ! $addrbook->arrangement_enabled) {
            $addrbook->arrangementSources()->sync([]);

            return;
        }

        $sourceIds = collect($sourceIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0 && $id !== $addrbook->id)
            ->unique()
            ->values()
            ->all();

        $sourceIds = Addrbook::query()
            ->where('type', AddrbookType::Warehouse)
            ->whereIn('id', $sourceIds)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $addrbook->arrangementSources()->sync($sourceIds);
    }

    /**
     * @return array{
     *     arrangementWarehouses: \Illuminate\Support\Collection,
     *     selectedArrangementSourceIds: \Illuminate\Support\Collection<int, int>
     * }
     */
    private function arrangementFormProps(?Addrbook $addrbook = null): array
    {
        return [
            'arrangementWarehouses' => Addrbook::query()
                ->where('type', AddrbookType::Warehouse)
                ->orderBy('name')
                ->get(['id', 'name']),
            'selectedArrangementSourceIds' => $addrbook?->arrangementSources->pluck('id') ?? collect(),
        ];
    }

    /**
     * @return array{
     *     operations: \Illuminate\Support\Collection,
     *     assignedEntity: ?ReportingEntity
     * }
     */
    private function reportingFormProps(?Addrbook $addrbook = null): array
    {
        $assignedEntity = null;
        if ($addrbook && (int) $addrbook->type === Addrbook::TYPE_BANK) {
            $assignedEntity = ReportingEntity::findActiveForBank($addrbook->id);
        }

        return [
            'operations' => Operation::query()->orderBy('name')->get(['id', 'name']),
            'assignedEntity' => $assignedEntity,
            'ledgerRole' => $addrbook?->reportingLedgerRole?->role?->value ?? '',
        ];
    }

    private function syncLedgerRole(Addrbook $addrbook, mixed $role): void
    {
        if ((int) $addrbook->type !== Addrbook::TYPE_ACCOUNT) {
            return;
        }

        $role = is_string($role) ? trim($role) : '';
        if ($role === '') {
            ReportingLedgerRole::query()->where('customer_id', $addrbook->id)->delete();

            return;
        }

        ReportingLedgerRole::updateOrCreate(
            ['customer_id' => $addrbook->id],
            ['role' => $role],
        );
    }
}
