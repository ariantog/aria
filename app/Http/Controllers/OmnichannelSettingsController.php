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
use App\Services\Marketplace\MarketplaceListingSellableCalculator;
use App\Services\Marketplace\OmnichannelListingQtyTestPush;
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
        abort_unless(Omnichannel::userCanSettings($request->user()), 403);

        $tab = strtolower((string) $request->query('tab', 'connections'));
        if (! in_array($tab, ['warehouse', 'low-stock', 'connections', 'fulfillment', 'listing-sync'], true)) {
            $tab = 'connections';
        }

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

        if ($tab === 'listing-sync' && $allowlistItemIds !== []) {
            $pilotListingItems = Item::query()
                ->whereIn('id', $allowlistItemIds)
                ->orderBy('code')
                ->get(['id', 'code', 'name']);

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

            if ($mappedWarehouseIds !== []) {
                $pilotListingWarehouses = Addrbook::query()
                    ->where('type', Addrbook::TYPE_WAREHOUSE)
                    ->whereIn('id', $mappedWarehouseIds)
                    ->orderBy('name')
                    ->get(['id', 'name']);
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
            'listingQtyTestResult' => session('listing_qty_test_result'),
            'flash' => [
                'success' => session('success'),
                'error' => session('error') ?? session('errorMessage'),
            ],
        ]);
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

    public function pushListingQtyTest(
        Request $request,
        OmnichannelListingQtyTestPush $testPush,
        MarketplaceListingSellableCalculator $sellable,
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
}