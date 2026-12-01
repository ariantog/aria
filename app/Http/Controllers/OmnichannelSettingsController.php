<?php

namespace App\Http\Controllers;

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubelio;
use App\Models\Jubeliosync;
use App\Models\MarketplaceListingStockPush;
use App\Models\Omnichannel;
use App\Models\ShopeePushInbox;
use App\Models\MarketplaceWarehouseSync;
use App\Models\ShopeeStock;
use App\Models\Shopeesync;
use App\Models\TikTokShop;
use App\Models\TiktokShopSync;
use App\Services\JubelioService;
use App\Services\Marketplace\MarketplaceListingPushTargetResolver;
use App\Services\Marketplace\MarketplaceListingSellableCalculator;
use App\Services\Marketplace\OmnichannelListingQtyTestPush;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelPostSellTestHarnessService;
use App\Services\Marketplace\OmnichannelSettingStore;
use App\Services\Omnichannel\OmnichannelCutoverChecklistPdfService;
use Illuminate\Http\Response;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\Shopee\ShopeeStockOpenApiService;
use App\Services\TikTokShop\TikTokShopOAuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class OmnichannelSettingsController extends Controller
{
    public function index(
        Request $request,
        OmnichannelSettingStore $settings,
        ShopeeAdminOpenApiService $shopeeAdmin,
        ShopeeStockOpenApiService $shopeeStockOpen,
        TikTokShopOAuthService $tikTokOAuth,
        JubelioService $jubelioService,
    ): View {
        $tab = strtolower((string) $request->query('tab', 'connections'));
        if (! in_array($tab, ['warehouse', 'low-stock', 'connections', 'fulfillment', 'listing-sync'], true)) {
            $tab = 'connections';
        }

        abort_unless(
            Omnichannel::userCanSettings($request->user())
            || ($tab === 'listing-sync' && Omnichannel::userCanListingPush($request->user())),
            403,
        );

        $listingSyncPushes = collect();
        $shopeePushInboxForOrders = collect();
        $listingPushTableExists = Schema::hasTable('marketplace_listing_stock_pushes');
        $allowlistItemIds = array_values(array_filter(
            config('marketplace.listing_push.allowlist_item_ids', []),
            static fn ($id) => (int) $id > 0,
        ));

        $pilotListingItems = collect();
        $pilotListingWarehouses = collect();
        $canListingQtyTest = Omnichannel::userCanListingPush($request->user());
        $listingQtySelectedItem = null;
        $listingQtyItemSearchUrl = route('omnichannel.settings.listing-qty-item-search');

        if ($tab === 'listing-sync') {
            $mappedWarehouseIds = [];
            if (Schema::hasTable('marketplace_warehouse_syncs')) {
                $mappedWarehouseIds = MarketplaceWarehouseSync::query()
                    ->distinct()
                    ->pluck('warehouse_id')
                    ->map(static fn ($id) => (int) $id)
                    ->filter(static fn (int $id) => $id > 0)
                    ->all();
            }
            if ($mappedWarehouseIds === [] && Schema::hasTable('shopee_syncs')) {
                $mappedWarehouseIds = Shopeesync::query()
                    ->distinct()
                    ->pluck('warehouse_id')
                    ->map(static fn ($id) => (int) $id)
                    ->filter(static fn (int $id) => $id > 0)
                    ->all();
            }
            if ($mappedWarehouseIds === [] && Schema::hasTable('tiktok_shop_syncs')) {
                $mappedWarehouseIds = TiktokShopSync::query()
                    ->distinct()
                    ->pluck('warehouse_id')
                    ->map(static fn ($id) => (int) $id)
                    ->filter(static fn (int $id) => $id > 0)
                    ->all();
            }

            if ($mappedWarehouseIds !== []) {
                $pilotListingWarehouses = Addrbook::query()
                    ->where('type', Addrbook::TYPE_WAREHOUSE)
                    ->whereIn('id', $mappedWarehouseIds)
                    ->orderBy('name')
                    ->get(['id', 'name']);
            }

            if ($allowlistItemIds !== []) {
                $pilotListingItems = Item::query()
                    ->whereIn('id', $allowlistItemIds)
                    ->orderBy('code')
                    ->get(['id', 'code', 'name']);
            }

            $lastListingQtyTest = session('listing_qty_test_result');
            $selectedItemId = (int) old(
                'item_id',
                is_array($lastListingQtyTest) ? ($lastListingQtyTest['item_id'] ?? 0) : 0,
            );
            if ($selectedItemId > 0) {
                $listingQtySelectedItem = Item::query()
                    ->find($selectedItemId, ['id', 'code', 'name']);
            }
        }

        if ($tab === 'listing-sync' && $listingPushTableExists) {
            $pushQuery = MarketplaceListingStockPush::query()
                ->with(['item:id,code,name'])
                ->orderByDesc('id')
                ->limit(50);
            if ($allowlistItemIds !== []) {
                $pushQuery->whereIn('item_id', $allowlistItemIds);
            }
            $listingSyncPushes = $pushQuery->get();

            $orderRefs = $listingSyncPushes
                ->pluck('order_ref')
                ->filter()
                ->unique()
                ->values()
                ->all();

            if ($orderRefs !== [] && Schema::hasTable('shopee_push_inbox')) {
                $shopeePushInboxForOrders = ShopeePushInbox::query()
                    ->whereIn('ordersn', $orderRefs)
                    ->orderByDesc('id')
                    ->limit(200)
                    ->get()
                    ->groupBy('ordersn');
            }
        }

        $jubelioSyncRows = collect();
        $tokopediaSyncRows = collect();
        $shopeeSyncRows = collect();
        $tiktokSyncRows = collect();
        if ($tab === 'warehouse') {
            if (Gate::check(Jubelio::getPermissions()['sync'])) {
                $jubelioSyncRows = Jubeliosync::query()
                    ->with(['warehouse', 'customer'])
                    ->orderByDesc('created_at')
                    ->limit(25)
                    ->get();
                $tokopediaSyncRows = Jubeliosync::query()
                    ->with(['warehouse', 'customer'])
                    ->where('jubelio_store_name', 'LIKE', '%tokopedia%')
                    ->orderByDesc('created_at')
                    ->get();
            }
            if (Gate::check(ShopeeStock::getPermissions()['sync'])) {
                $shopeeSyncRows = Shopeesync::query()
                    ->with(['warehouse'])
                    ->orderByDesc('created_at')
                    ->limit(25)
                    ->get();
            }
            if (Gate::check(TikTokShop::getPermissions()['sync'])
                || Omnichannel::userCanSettingsEdit($request->user())) {
                $tiktokSyncRows = TiktokShopSync::query()
                    ->with(['warehouse'])
                    ->orderByDesc('created_at')
                    ->limit(25)
                    ->get();
            }
        }

        $lowStockThreshold = $settings->getInt(
            OmnichannelSettingStore::KEY_SHOPEE_LOW_STOCK_THRESHOLD,
            0,
        );
        $tokopediaStoreId = $settings->getString(OmnichannelSettingStore::KEY_TOKOPEDIA_STORE_ID, '');
        $tokopediaNotes = $settings->getString(OmnichannelSettingStore::KEY_TOKOPEDIA_NOTES, '');
        $flexiStagingWarehouseId = $settings->getInt(
            OmnichannelSettingStore::KEY_FLEXI_STAGING_WAREHOUSE_ID,
            0,
        );
        $physicalWarehouses = collect();
        if ($tab === 'warehouse') {
            $physicalWarehouses = Addrbook::query()
                ->where('type', Addrbook::TYPE_WAREHOUSE)
                ->orderBy('name')
                ->get(['id', 'name', 'arrangement_enabled']);
        }

        $postSellEligibility = app(OmnichannelPostSellEligibility::class);
        $postSellHarnessLastRun = null;
        if ($tab === 'fulfillment') {
            $postSellHarnessLastRun = app(OmnichannelPostSellTestHarnessService::class)->lastRun();
        }

        return view('omnichannel.settings', [
            'tab' => $tab,
            'canEditLowStock' => Omnichannel::userCanSettingsEdit($request->user()),
            'canJubelioSync' => Gate::check(Jubelio::getPermissions()['sync']),
            'canShopeeSync' => Gate::check(ShopeeStock::getPermissions()['sync']),
            'canTiktokSync' => Gate::check(TikTokShop::getPermissions()['sync'])
                || Omnichannel::userCanSettingsEdit($request->user()),
            'jubelioSyncRows' => $jubelioSyncRows,
            'tokopediaSyncRows' => $tokopediaSyncRows,
            'shopeeSyncRows' => $shopeeSyncRows,
            'tiktokSyncRows' => $tiktokSyncRows,
            'lowStockThreshold' => $lowStockThreshold,
            'tokopediaStoreId' => $tokopediaStoreId ?? '',
            'tokopediaNotes' => $tokopediaNotes ?? '',
            'flexiStagingWarehouseId' => $flexiStagingWarehouseId,
            'physicalWarehouses' => $physicalWarehouses,
            'settingsTableExists' => $settings->tableExists(),
            'shopeeAdminConnection' => $shopeeAdmin->getConnectionStatus(),
            'shopeeStockConnection' => $shopeeStockOpen->getConnectionStatus(),
            'jubelioConnection' => $jubelioService->getConnectionStatus(),
            'shopeePushConfigured' => filled(config('services.shopee_push.partner_key')),
            'tiktokAppConfigured' => filled(config('tiktok_shop.app_key')) && filled(config('tiktok_shop.app_secret')),
            'tiktokAppKeyHint' => filled(config('tiktok_shop.app_key'))
                ? '…'.substr((string) config('tiktok_shop.app_key'), -4)
                : null,
            'tiktokDriver' => (string) config('tiktok_shop.driver', 'mock'),
            'tiktokOAuthConnection' => $tikTokOAuth->getConnectionStatus(),
            'tiktokWebhookInbox' => (bool) config('tiktok_shop.webhook.store_inbox'),
            'jubelioActive' => (bool) config('services.jubelio.active'),
            'listingSyncPushes' => $listingSyncPushes,
            'shopeePushInboxForOrders' => $shopeePushInboxForOrders,
            'listingPushTableExists' => $listingPushTableExists,
            'allowlistItemIds' => $allowlistItemIds,
            'returnListingSyncEnabled' => (bool) config('marketplace.listing_push.return_listing_sync', false),
            'canListingQtyTest' => $canListingQtyTest,
            'pilotListingItems' => $pilotListingItems,
            'pilotListingWarehouses' => $pilotListingWarehouses,
            'listingQtySelectedItem' => $listingQtySelectedItem,
            'listingQtyItemSearchUrl' => $listingQtyItemSearchUrl,
            'listingQtyTestResult' => session('listing_qty_test_result'),
            'postSellEnabled' => $postSellEligibility->masterEnabled(),
            'postSellEnvDryRun' => $postSellEligibility->configDryRun(),
            'postSellGate' => $postSellEligibility->gateMode(),
            'postSellHarnessLastRun' => $postSellHarnessLastRun,
            'postSellHarnessDefaultLimit' => OmnichannelPostSellTestHarnessService::DEFAULT_LIMIT,
            'postSellHarnessMaxLimit' => OmnichannelPostSellTestHarnessService::MAX_LIMIT,
            'stopJubelioQueue' => (bool) config('marketplace.cutover.stop_jubelio_queue', true),
            'skipNativeMarketplaceSellsInJubelio' => (bool) config('marketplace.cutover.skip_native_marketplace_sells', true),
            'shopeePrecreateJubelioQueue' => (bool) config('services.shopee_push.precreate_jubelio_queue', false),
            'flash' => [
                'success' => session('success'),
                'error' => session('error') ?? session('errorMessage'),
            ],
        ]);
    }

    public function runPostSellDryRun(
        Request $request,
        OmnichannelPostSellTestHarnessService $harness,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanSettingsEdit($request->user()), 403);

        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.OmnichannelPostSellTestHarnessService::MAX_LIMIT],
        ]);

        $limit = (int) ($validated['limit'] ?? OmnichannelPostSellTestHarnessService::DEFAULT_LIMIT);

        try {
            $payload = $harness->runShopeeDryRun($limit, $request->user());
        } catch (\Throwable $e) {
            report($e);

            return redirect()
                ->route('omnichannel.settings.index', ['tab' => 'fulfillment'])
                ->with('error', 'Dry-run gagal: '.$e->getMessage());
        }

        return redirect()
            ->route('omnichannel.settings.index', ['tab' => 'fulfillment'])
            ->with('success', $harness->summaryMessage($payload));
    }

    public function updateLowStock(Request $request, OmnichannelSettingStore $settings): RedirectResponse
    {
        abort_unless(Omnichannel::userCanSettingsEdit($request->user()), 403);
        abort_unless($settings->tableExists(), 503, 'Migrasi omnichannel_settings belum dijalankan.');

        $validated = $request->validate([
            'shopee_low_stock_threshold' => 'required|integer|min:0|max:999999',
        ]);

        $settings->set(
            OmnichannelSettingStore::KEY_SHOPEE_LOW_STOCK_THRESHOLD,
            (string) $validated['shopee_low_stock_threshold'],
        );

        return redirect()
            ->route('omnichannel.settings.index', ['tab' => 'low-stock'])
            ->with('success', 'Threshold stok rendah Shopee disimpan.');
    }

    public function updateTokopedia(Request $request, OmnichannelSettingStore $settings): RedirectResponse
    {
        abort_unless(Omnichannel::userCanSettingsEdit($request->user()), 403);
        abort_unless($settings->tableExists(), 503, 'Migrasi omnichannel_settings belum dijalankan.');

        $validated = $request->validate([
            'tokopedia_store_id' => 'nullable|string|max:64',
            'tokopedia_notes' => 'nullable|string|max:2000',
        ]);

        $settings->set(
            OmnichannelSettingStore::KEY_TOKOPEDIA_STORE_ID,
            trim((string) ($validated['tokopedia_store_id'] ?? '')),
        );
        $settings->set(
            OmnichannelSettingStore::KEY_TOKOPEDIA_NOTES,
            trim((string) ($validated['tokopedia_notes'] ?? '')),
        );

        return redirect()
            ->route('omnichannel.settings.index', ['tab' => 'warehouse'])
            ->with('success', 'Catatan Tokopedia disimpan.');
    }

    public function updateFlexiStaging(Request $request, OmnichannelSettingStore $settings): RedirectResponse
    {
        abort_unless(Omnichannel::userCanSettingsEdit($request->user()), 403);
        abort_unless($settings->tableExists(), 503, 'Migrasi omnichannel_settings belum dijalankan.');

        $rules = [
            'flexi_staging_warehouse_id' => ['nullable', 'integer', 'min:0'],
        ];
        if ((int) $request->input('flexi_staging_warehouse_id', 0) > 0) {
            $rules['flexi_staging_warehouse_id'][] = Rule::exists('customers', 'id')
                ->where(fn ($query) => $query->where('type', Addrbook::TYPE_WAREHOUSE));
        }

        $validated = $request->validate($rules);

        $id = (int) ($validated['flexi_staging_warehouse_id'] ?? 0);
        $settings->set(
            OmnichannelSettingStore::KEY_FLEXI_STAGING_WAREHOUSE_ID,
            (string) $id,
        );

        return redirect()
            ->route('omnichannel.settings.index', ['tab' => 'warehouse'])
            ->with('success', 'Gudang staging FLEXI disimpan.');
    }

    public function cutoverChecklistPdf(Request $request, OmnichannelCutoverChecklistPdfService $pdf): Response
    {
        abort_unless(Gate::check(Omnichannel::getPermissions()['view'])
            || Omnichannel::userCanSettings($request->user()), 403);

        return $pdf->download();
    }

    public function listingQtyItemSearch(Request $request): \Illuminate\Http\JsonResponse
    {
        abort_unless(Omnichannel::userCanListingPush($request->user()), 403);

        $search = trim((string) $request->query('search', ''));
        $id = (int) $request->query('id', 0);

        $query = Item::query();

        if ($id > 0) {
            $query->where('id', $id);
        } elseif ($search === '' || strlen($search) <= 2) {
            return response()->json([]);
        } else {
            $query->search($search);
        }

        $query->where(function ($q) {
            $q->where(function ($inner) {
                $inner->where('shopee_item_id', '>', 0)
                    ->where('shopee_model_id', '>', 0);
            })->orWhere(function ($inner) {
                $inner->whereNotNull('tiktok_shop_product_id')
                    ->where('tiktok_shop_product_id', '!=', '')
                    ->whereNotNull('tiktok_shop_sku_id')
                    ->where('tiktok_shop_sku_id', '!=', '');
            });
        });

        $items = $query->orderBy('code')->limit(15)->get(['id', 'code', 'name']);

        return response()->json($items->map(static fn (Item $item) => [
            'id' => $item->id,
            'name' => $item->code.' — '.$item->name,
            'code' => $item->code,
        ])->values());
    }

    public function pushListingQtyTest(
        Request $request,
        OmnichannelListingQtyTestPush $testPush,
        MarketplaceListingSellableCalculator $sellable,
        MarketplaceListingPushTargetResolver $targets,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanListingPush($request->user()), 403);

        $validated = $request->validate([
            'item_id' => ['required', 'integer', 'exists:items,id'],
            'warehouse_id' => [
                'required',
                'integer',
                Rule::exists('customers', 'id')->where(fn ($query) => $query->where('type', Addrbook::TYPE_WAREHOUSE)),
            ],
            'mode' => ['required', 'string', Rule::in(['set', 'add', 'subtract'])],
            'qty' => ['required', 'integer', 'min:0', 'max:999999'],
            'channel' => ['nullable', 'string', Rule::in(['', 'shopee', 'tiktok'])],
        ]);

        $item = Item::query()->findOrFail((int) $validated['item_id']);
        $warehouseId = (int) $validated['warehouse_id'];
        $channel = filled($validated['channel'] ?? null)
            ? strtolower((string) $validated['channel'])
            : null;

        if (! $this->itemHasListingChannelLink($item, $channel)) {
            return redirect()
                ->route('omnichannel.settings.index', ['tab' => 'listing-sync'])
                ->with(
                    'error',
                    'SKU '.$item->code.' belum punya link marketplace'.($channel ? ' ('.$channel.')' : '').' — tautkan di Item Links dulu.',
                );
        }

        $warehouseTargets = $targets->targetsForWarehouse($warehouseId);
        if ($channel !== null && $channel !== '') {
            $warehouseTargets = array_values(array_filter(
                $warehouseTargets,
                static fn (array $target): bool => strtolower((string) ($target['channel'] ?? '')) === $channel,
            ));
        }
        if ($warehouseTargets === []) {
            return redirect()
                ->route('omnichannel.settings.index', ['tab' => 'listing-sync'])
                ->with(
                    'error',
                    'Gudang #'.$warehouseId.' tidak punya mapping marketplace'.($channel ? ' untuk channel '.$channel : '').'.',
                );
        }

        $result = $testPush->push(
            $item,
            $warehouseId,
            (string) $validated['mode'],
            (int) $validated['qty'],
            $channel,
        );

        $resultPayload = [
            'item_id' => $item->id,
            'item_code' => $item->code,
            'warehouse_id' => $warehouseId,
            'mode' => $validated['mode'],
            'amount' => (int) $validated['qty'],
            'target_qty' => $result['target_qty'],
            'sellable_hint' => $result['sellable_hint'],
            'audit_ids' => $result['audit_ids'],
            'channel' => $channel,
        ];

        $pushed = $result['pushed'];
        $errors = $result['errors'];

        if ($pushed > 0) {
            $message = 'Listing pilot push: target '.$result['target_qty'].' (sellable hint '.$result['sellable_hint'].') — '
                .$pushed.' lokasi ter-push.';
            if ($result['skipped'] > 0) {
                $message .= ' '.$result['skipped'].' dilewati (idempoten).';
            }

            return redirect()
                ->route('omnichannel.settings.index', ['tab' => 'listing-sync'])
                ->with('success', $message)
                ->with('listing_qty_test_result', $resultPayload);
        }

        $errorText = $errors !== []
            ? implode(' ', array_slice($errors, 0, 5))
            : 'Push listing gagal — tidak ada lokasi terkirim (hint sellable '.$sellable->listingQtyForWarehouseItem($item->id, $warehouseId).').';

        return redirect()
            ->route('omnichannel.settings.index', ['tab' => 'listing-sync'])
            ->with('error', $errorText)
            ->with('listing_qty_test_result', $resultPayload);
    }

    private function itemHasListingChannelLink(Item $item, ?string $channel): bool
    {
        $hasShopee = (int) ($item->shopee_item_id ?? 0) > 0 && (int) ($item->shopee_model_id ?? 0) > 0;
        $hasTiktok = filled($item->tiktok_shop_product_id) && filled($item->tiktok_shop_sku_id);

        return match ($channel) {
            'shopee' => $hasShopee,
            'tiktok' => $hasTiktok,
            default => $hasShopee || $hasTiktok,
        };
    }
}