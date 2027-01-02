<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\Jubelioorder;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceMissedPushGap;
use App\Models\MarketplaceOrderShadow;
use App\Models\Omnichannel;
use App\Models\Transaction;
use App\Models\WarehouseItem;
use App\Services\Jubelio\JubelioSellInvoiceGuard;
use App\Services\Marketplace\MarketplaceChannelOrderAwbCourierPartition;
use App\Services\Marketplace\MarketplaceChannelOrderAwbDocumentState;
use App\Services\Marketplace\MarketplaceChannelOrderAwbErrorState;
use App\Services\Marketplace\MarketplaceChannelOrderAwbPrintGuard;
use App\Services\Marketplace\MarketplaceChannelOrderAwbPromoter;
use App\Services\Marketplace\MarketplaceChannelOrderDataCompleteness;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\MarketplaceChannelOrderWarehousePersist;
use App\Services\Marketplace\MarketplaceChannelOrderWarehouseRelocation;
use App\Services\Marketplace\MarketplaceMissedPushGapQuery;
use App\Services\Marketplace\MarketplaceMissedPushReconcileService;
use App\Services\Marketplace\MarketplaceOrderErrorSweep;
use App\Services\Marketplace\MarketplaceOrderStatusCheck;
use App\Services\Marketplace\MarketplaceSellPostGuard;
use App\Services\Marketplace\MarketplaceShopeePickupOnOrderRealign;
use App\Services\Marketplace\MarketplaceWebhookInboxQuery;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\MarketplaceWebhookShopWarehouseResolver;
use App\Services\Marketplace\MarketplaceWebhookStatusPresenter;
use App\Services\Marketplace\OmnichannelAwbScanService;
use App\Services\Marketplace\OmnichannelBulkAwbPdfDownloader;
use App\Services\Marketplace\OmnichannelBuyerCancellationResponseService;
use App\Services\Marketplace\OmnichannelBuyerCancelMarketplaceReconcile;
use App\Services\Marketplace\OmnichannelChannelOrderManualSellPrefillService;
use App\Services\Marketplace\OmnichannelFinishStillOpenException;
use App\Services\Marketplace\OmnichannelFinishWithoutSellException;
use App\Services\Marketplace\OmnichannelJubelioCutoverGate;
use App\Services\Marketplace\OmnichannelMarketplaceApiJsonService;
use App\Services\Marketplace\OmnichannelMarkOrderFinishedService;
use App\Services\Marketplace\OmnichannelOnOrderReconcileService;
use App\Services\Marketplace\OmnichannelOnOrderStaleReservationRelease;
use App\Services\Marketplace\OmnichannelOrderDetailReader;
use App\Services\Marketplace\OmnichannelOrderSellPostListState;
use App\Services\Marketplace\OmnichannelOrdersPageRefreshService;
use App\Services\Marketplace\OmnichannelOrderStockPostPresenter;
use App\Services\Marketplace\OmnichannelOrdersWorkflowBadgeCounts;
use App\Services\Marketplace\OmnichannelPostSellDashboardStats;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher;
use App\Services\Marketplace\OmnichannelReadyToShipClearService;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;
use App\Services\Marketplace\OmnichannelSiapProsesOrdersExport;
use App\Services\Marketplace\OmnichannelTikTokAwbStaleHeal;
use App\Services\Marketplace\OmnichannelUserWarehouseScope;
use App\Services\Marketplace\ShopeeFlexiAwbStagingMoveCoordinator;
use App\Services\Marketplace\ShopeeFlexiOrderLookupService;
use App\Services\Marketplace\ShopeeFlexiSellPrefillService;
use App\Services\Marketplace\ShopeeMissedPushReconcileService;
use App\Services\Marketplace\ShopeeOrderShadowRecorder;
use App\Services\Marketplace\ShopeeShippingParameterSnapshot;
use App\Services\Marketplace\ShopeeSyncInvoicePrefix;
use App\Services\Marketplace\Support\OmnichannelAwbUnduhException;
use App\Services\Marketplace\TikTokCancelRejectReasonRequired;
use App\Services\Marketplace\TikTokMissedPushReconcileService;
use App\Services\Omnichannel\OmnichannelOrderErrorsGuidePdfService;
use App\Services\Omnichannel\OmnichannelStockPostPanelGuidePdfService;
use App\Services\Shopee\ShopeeShippingDocumentService;
use App\Services\TikTokShop\TikTokShopShippingDocumentService;
use App\Support\OmnichannelChannelOrderDetailUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

class OmnichannelOrdersController extends Controller
{
    /** One bulk "Tandai selesai" or "Ambil status terbaru" stops asking the marketplace after this long (web requests end at about 30 s). */
    private const WEB_MARKETPLACE_SECONDS = 20;

    public function stockPostPanelPanduanPdf(Request $request, OmnichannelStockPostPanelGuidePdfService $pdf): Response
    {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        return $pdf->download();
    }

    public function orderErrorsPanduanPdf(Request $request, OmnichannelOrderErrorsGuidePdfService $pdf): Response
    {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        return $pdf->download();
    }

    public function index(
        Request $request,
        MarketplaceWebhookInboxQuery $inboxQuery,
        MarketplaceWebhookShopWarehouseResolver $shopResolver,
        MarketplaceWebhookStatusPresenter $statusPresenter,
        MarketplaceChannelOrderWarehousePersist $warehousePersist,
        MarketplaceChannelOrderOpsBucket $opsBucket,
        OmnichannelOrdersWorkflowBadgeCounts $workflowBadgeCounts,
        OmnichannelPostSellEligibility $postSellEligibility,
        OmnichannelPostSellDashboardStats $postSellDashboardStats,
        OmnichannelUserWarehouseScope $warehouseScope,
        OmnichannelOrderSellPostListState $sellPostListState,
        MarketplaceSellPostGuard $sellPostGuard,
        JubelioSellInvoiceGuard $sellInvoiceGuard,
        MarketplaceChannelOrderDataCompleteness $dataCompleteness,
    ): View|RedirectResponse {
        $viewer = $request->user();
        abort_unless(Omnichannel::userCanOrders($viewer), 403);

        if ($request->query('view') === 'missed_push') {
            $query = $request->query();
            unset($query['view']);

            return redirect()->route('omnichannel.missed-push.index', $query);
        }

        $filters = $inboxQuery->parseFilters($request);

        $eventsTableExists = Schema::hasTable('marketplace_webhook_events');
        $ordersTableExists = Schema::hasTable('marketplace_channel_orders');
        $rows = null;
        $statusOptions = $opsBucket->knownOrderStatusHints($filters['channel']);
        $workflowBadgeCountsByKey = [];
        $opsBucketStatsStale = false;
        $postSellDashboardCounts = null;

        if ($filters['view'] === 'orders' && $ordersTableExists) {
            $workflowBadgeCountsByKey = $workflowBadgeCounts->countBadgesForIndex(
                $filters,
                $viewer,
                $inboxQuery,
            );
            if (filled($filters['sell_post'] ?? null) || $request->query->has('sell_post')) {
                $postSellDashboardCounts = $postSellDashboardStats->counts();
            }
            $rows = $inboxQuery->ordersQuery($filters, $viewer)
                ->paginate($filters['per_page'])
                ->withQueryString();
            if (Schema::hasColumn('marketplace_channel_orders', 'awb_printed_by')) {
                $rows->load('awbPrintedBy:id,username');
            }
        } elseif ($filters['view'] === 'events' && $eventsTableExists) {
            $rows = $inboxQuery->eventsQuery($filters)
                ->paginate($filters['per_page'])
                ->withQueryString();
        }

        $channelForShops = $filters['channel'] === 'all' ? null : $filters['channel'];
        if ($channelForShops === 'tokopedia') {
            $channelForShops = 'tiktok';
        }

        $warehouseOptions = $warehouseScope->filterWarehouseOptionsForUser(
            $shopResolver->warehouseOptions(),
            $viewer,
        );
        $shopOptions = $shopResolver->distinctMappedShopRefsForChannel($channelForShops);
        if ($shopOptions->isEmpty()) {
            $shopOptions = $shopResolver->distinctShopRefsForChannel($channelForShops);
        }
        $shopRefToWarehouse = $shopResolver->shopRefToWarehouseMap();
        $showShopFilter = $shopOptions->count() > 1;
        $showShopColumn = $showShopFilter && blank($filters['shop_ref']);

        $shippingAgentOptions = [];
        if ($filters['view'] === 'orders' && $ordersTableExists) {
            $shippingAgentOptions = $inboxQuery->distinctShippingAgentOptions($filters, $viewer);
        }

        $postSellByOrderId = [];
        $incompleteRefreshOrderIds = [];
        $warehouseRelocationChipsByOrderId = [];
        if ($filters['view'] === 'orders' && $rows !== null) {
            $shopResolver->primeListWebhookPayloads(
                $warehousePersist->webhookWarehousePayloadHintsForList($rows->getCollection()),
            );

            $txnIds = $rows->pluck('posted_transaction_id')
                ->map(fn ($id) => (int) $id)
                ->filter(fn (int $id) => $id > 0)
                ->unique()
                ->values()
                ->all();
            $txnsById = $txnIds !== []
                ? Transaction::query()->whereIn('id', $txnIds)->get()->keyBy('id')
                : collect();

            $linkedInvoicesByOrderId = $sellPostGuard->batchResolveExistingSellInvoicesForOrders($rows);

            $invoices = [];
            foreach ($rows as $row) {
                foreach ($sellPostGuard->sellInvoiceCandidates($row) as $candidate) {
                    if ($candidate !== '') {
                        $invoices[] = $candidate;
                    }
                }
                $linkedInvoice = $linkedInvoicesByOrderId[(int) $row->id] ?? null;
                if ($linkedInvoice !== null && $linkedInvoice !== '') {
                    $invoices[] = $linkedInvoice;
                }
                $eligibilityInvoice = $postSellEligibility->resolveInvoice($row);
                if ($eligibilityInvoice !== '') {
                    $invoices[] = $eligibilityInvoice;
                }
            }
            $invoices = array_values(array_unique($invoices));
            $txnsByInvoice = $invoices !== []
                ? Transaction::query()
                    ->where('type', Transaction::TYPE_SELL)
                    ->whereIn('invoice', $invoices)
                    ->orderByDesc('id')
                    ->get()
                    ->unique('invoice')
                    ->keyBy('invoice')
                    ->all()
                : [];

            // One query each for the whole page; the checks per row below then answer from memory.
            $sellInvoiceGuard->sellInvoicesInTransactions($invoices);
            $jubelioBlocksByInvoice = $sellPostGuard->jubelioQueueBlocksNativeMap($invoices);

            $incompleteRefreshOrderIds = $dataCompleteness->incompleteOrderIds($rows);

            $txnIdsForPage = $rows->pluck('posted_transaction_id')
                ->map(fn ($id) => (int) $id)
                ->filter(fn (int $id) => $id > 0);
            foreach ($linkedInvoicesByOrderId as $linkedInvoice) {
                if ($linkedInvoice !== null && $linkedInvoice !== '' && isset($txnsByInvoice[$linkedInvoice])) {
                    $txnIdsForPage->push((int) $txnsByInvoice[$linkedInvoice]->id);
                }
            }
            $txnsByIdForResolve = $txnIdsForPage->unique()->isNotEmpty()
                ? Transaction::query()->whereIn('id', $txnIdsForPage->unique()->values()->all())->get()->keyBy('id')->all()
                : [];

            $warehouseRelocation = app(MarketplaceChannelOrderWarehouseRelocation::class);
            foreach ($rows as $row) {
                $postedId = (int) ($row->posted_transaction_id ?? 0);
                $prefetched = $postedId > 0 ? $txnsById->get($postedId) : null;
                $postSellByOrderId[$row->id] = $sellPostListState->resolve(
                    $row,
                    $prefetched,
                    $txnsByInvoice,
                    $jubelioBlocksByInvoice,
                    $linkedInvoicesByOrderId,
                    $txnsByIdForResolve,
                );
                $relocationChip = $warehouseRelocation->listChipForOrder($row);
                if ($relocationChip !== null) {
                    $warehouseRelocationChipsByOrderId[(int) $row->id] = $relocationChip;
                }
            }
        }

        return view('omnichannel.orders', [
            'filters' => $filters,
            'rows' => $rows,
            'eventsTableExists' => $eventsTableExists,
            'ordersTableExists' => $ordersTableExists,
            'statusOptions' => $statusOptions,
            'warehouseOptions' => $warehouseOptions,
            'shopOptions' => $shopOptions,
            'showShopColumn' => $showShopColumn,
            'showShopFilter' => $showShopFilter,
            'shopRefToWarehouse' => $shopRefToWarehouse,
            'warehouseNames' => $warehouseOptions,
            'shopResolver' => $shopResolver,
            'detailUrlTemplate' => url('/omnichannel/orders/__CHANNEL__/__ORDER__'),
            'statusPresenter' => $statusPresenter,
            'workflowBadgeCounts' => $workflowBadgeCountsByKey,
            'opsBucketStatsStale' => $opsBucketStatsStale,
            'opsBucketService' => $opsBucket,
            'shippingAgentOptions' => $shippingAgentOptions,
            'nativePostedCount' => $postSellDashboardCounts['posted'] ?? null,
            'postSellDashboardCounts' => $postSellDashboardCounts,
            'postSellByOrderId' => $postSellByOrderId,
            'jubelioActive' => (bool) config('services.jubelio.active'),
            'canReprintAwb' => Omnichannel::userCanReprintAwb($request->user()),
            'canMarkFinished' => Omnichannel::userCanMarkFinished($request->user()),
            'refreshDataUrl' => route('omnichannel.orders.refresh-data'),
            'incompleteRefreshOrderIds' => $incompleteRefreshOrderIds,
            'warehouseRelocationChipsByOrderId' => $warehouseRelocationChipsByOrderId,
        ]);
    }

    public function refreshPageData(
        Request $request,
        OmnichannelOrdersPageRefreshService $pageRefresh,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $validated = $request->validate([
            'ids' => ['required', 'array', 'max:50'],
            'ids.*' => ['integer', 'min:1'],
            'redirect' => ['nullable', 'array'],
            'refresh_all' => ['sometimes', 'boolean'],
        ]);

        if (! Schema::hasTable('marketplace_channel_orders')) {
            return back()->with('error', 'Tabel orders belum ada — jalankan migrasi.');
        }

        $ids = array_values(array_unique(array_map('intval', $validated['ids'])));
        $orders = MarketplaceChannelOrder::query()->whereIn('id', $ids)->get();
        $refreshAll = (bool) ($validated['refresh_all'] ?? false);

        $result = $pageRefresh->refresh($orders, $refreshAll);

        $redirectQuery = is_array($validated['redirect'] ?? null) ? $validated['redirect'] : [];
        if ($redirectQuery === []) {
            $redirectQuery = ['view' => 'orders'];
        }

        $skipped = (int) ($result['skipped_complete'] ?? 0);
        if ($result['refreshed'] === 0 && $result['errors'] === 0 && $skipped > 0) {
            $message = 'Semua baris yang dipilih sudah lengkap — tidak ada API marketplace dipanggil.';
            $flashKey = 'success';
        } elseif ($result['errors'] > 0) {
            $message = sprintf('%d order diperbarui, %d gagal.', $result['refreshed'], $result['errors']);
            if ($skipped > 0) {
                $message .= sprintf(' %d sudah lengkap (dilewati).', $skipped);
            }
            $flashKey = $result['refreshed'] === 0 ? 'warning' : 'success';
        } else {
            $message = sprintf('%d order diperbarui.', $result['refreshed']);
            if ($skipped > 0) {
                $message .= sprintf(' %d sudah lengkap (dilewati).', $skipped);
            }
            $flashKey = 'success';
        }

        return redirect()
            ->route('omnichannel.orders.index', $redirectQuery)
            ->with($flashKey, $message);
    }

    /**
     * "Ambil status terbaru": asks the marketplace about the selected orders, one call each, and shows what
     * happened to every one of them.
     */
    public function refreshOrderStatuses(Request $request, MarketplaceOrderStatusCheck $statusCheck): RedirectResponse
    {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $validated = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:100'],
            'rows.*.channel' => ['required', 'string', 'max:32'],
            'rows.*.order_ref' => ['required', 'string', 'max:64'],
        ]);

        // Least recently read first: after a click that ran out of time, the same selection goes on with the rest.
        $orders = MarketplaceChannelOrder::query()
            ->whereIn('order_ref', array_column($validated['rows'], 'order_ref'))
            ->whereIn('channel', array_map(fn (array $row): string => $this->resolveStorageChannel(strtolower($row['channel'])), $validated['rows']))
            ->orderBy('detail_enriched_at')
            ->orderBy('id')
            ->get();

        $deadline = microtime(true) + self::WEB_MARKETPLACE_SECONDS;
        $results = [];
        foreach ($orders as $order) {
            $answer = match (true) {
                ! MarketplaceOrderStatusCheck::isOpen($order) => ['result' => 'finished'],
                microtime(true) > $deadline => ['result' => 'not_reached'],
                default => $statusCheck->check($order),
            };
            $results[] = [
                ...$answer,
                'order_ref' => (string) $order->order_ref,
                'where' => $statusCheck->whereItIs($order),
            ];
        }

        return redirect()->back()->with('orderStatusResults', $results);
    }

    /**
     * "Cek ulang error" on the Error tab: looks again at every order in the tab and takes out the ones that
     * are no error any more (ari, 2027-01-02). The same check the post-shipped cron does every run, for a
     * user who does not want to wait for it. Never posts a SELL, moves stock or closes an order.
     */
    public function recheckErrorOrders(Request $request, MarketplaceOrderErrorSweep $sweep): RedirectResponse
    {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $result = $sweep->recheckErrorTab(self::WEB_MARKETPLACE_SECONDS);

        $message = sprintf(
            'Cek ulang error: %s order dicek, %s keluar dari tab Error, %s masih error.',
            number_format($result['checked']),
            number_format($result['left_tab']),
            number_format($result['in_tab']),
        );
        if ($result['left_tab'] > 0) {
            $message .= ' Order yang sudah keluar gudang dan tidak ada masalah lagi diposting SELL-nya otomatis dalam beberapa menit.';
        }
        if ($result['not_reached'] > 0) {
            $message .= sprintf(
                ' %s order belum sempat dicek: klik Cek ulang error lagi.',
                number_format($result['not_reached']),
            );
        }

        return redirect()->back()->with('success', $message);
    }

    public function exportSiapProses(
        Request $request,
        MarketplaceWebhookInboxQuery $inboxQuery,
        OmnichannelSiapProsesOrdersExport $export,
    ): StreamedResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        if (! Schema::hasTable('marketplace_channel_orders')) {
            abort(404);
        }

        $filters = $inboxQuery->parseFilters($request);
        $filename = $export->downloadFilename($filters);

        return response()->streamDownload(function () use ($export, $filters, $request) {
            $out = fopen('php://output', 'w');
            fwrite($out, implode(',', OmnichannelSiapProsesOrdersExport::CSV_HEADERS)."\n");

            foreach ($export->rows($filters, $request->user()) as $row) {
                fwrite($out, $export->formatCsvLine($row)."\n");
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function missedPushIndex(
        Request $request,
        MarketplaceMissedPushGapQuery $missedPushQuery,
        MarketplaceWebhookShopWarehouseResolver $shopResolver,
        MarketplaceMissedPushReconcileService $missedPushReconcile,
    ): View {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $missedPushTableExists = Schema::hasTable('marketplace_missed_push_gaps');
        $reconciledTableExists = Schema::hasTable('marketplace_reconciled_orders');
        $filters = $missedPushQuery->parseFilters($request);
        $rows = null;
        $reconciledRows = null;

        if ($missedPushTableExists && ($filters['queue'] ?? 'open') === 'open') {
            $rows = $missedPushQuery->openGapsQuery($filters)
                ->paginate($filters['per_page'])
                ->withQueryString();
        }

        if ($reconciledTableExists && ($filters['queue'] ?? 'open') === 'reconciled') {
            $reconciledRows = $missedPushQuery->reconciledOrdersQuery($filters)
                ->paginate($filters['per_page'])
                ->withQueryString();
        }

        $channelForShops = $filters['channel'] === 'all' ? null : $filters['channel'];
        $shopOptions = $shopResolver->distinctMappedShopRefsForChannel($channelForShops);
        if ($shopOptions->isEmpty()) {
            $shopOptions = $shopResolver->distinctShopRefsForChannel($channelForShops);
        }
        $showShopFilter = $shopOptions->count() > 1;

        return view('omnichannel.missed-push', [
            'filters' => $filters,
            'rows' => $rows,
            'reconciledRows' => $reconciledRows,
            'missedPushTableExists' => $missedPushTableExists,
            'reconciledTableExists' => $reconciledTableExists,
            'shopeeLastReconcileByShop' => $missedPushQuery->shopeeLastReconcileByShop(),
            'lastRun' => $missedPushReconcile->lastRun(),
            'reconcileEnabled' => $missedPushReconcile->cronManagerActive(),
            'shopOptions' => $shopOptions,
            'showShopFilter' => $showShopFilter,
        ]);
    }

    public function ingestMissedPush(
        Request $request,
        int $gap,
        ShopeeMissedPushReconcileService $reconcile,
        TikTokMissedPushReconcileService $tikTokReconcile,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        if (! Schema::hasTable('marketplace_missed_push_gaps')) {
            return back()->with('error', 'Tabel missed push belum ada — jalankan migrasi.');
        }

        $row = MarketplaceMissedPushGap::query()->find($gap);
        if ($row === null || ! in_array($row->channel, [
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        ], true)) {
            return back()->with('error', 'Gap tidak ditemukan atau channel belum didukung untuk ingest manual.');
        }

        if (! $row->isOpen()) {
            return back()->with('warning', "Order {$row->order_ref} sudah di-ingest.");
        }

        $result = $row->channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK
            ? $tikTokReconcile->ingestGap($row)
            : $reconcile->ingestGap($row);

        if (($result['error'] ?? null) !== null) {
            return back()->with('error', $result['error']);
        }

        $ingested = (bool) ($result['ingested'] ?? false);
        if ($ingested && $row->channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            // TikTok reports "ingested" for its legacy inbox row too; the gap closes once the order is listed.
            $ingested = MarketplaceChannelOrder::query()
                ->where('channel', $row->channel)
                ->where('order_ref', $row->order_ref)
                ->exists();
        }

        if ($ingested) {
            $row->forceFill(['ingested_at' => now()])->save();

            return back()->with('success', "Order {$row->order_ref} di-ingest ke unified storage.");
        }

        return back()->with(
            'warning',
            'Pull selesai tetapi tidak ada layer ingest aktif (cek MARKETPLACE_WEBHOOK_UNIFIED_STORAGE / shadow / jubelio queue).',
        );
    }

    public function show(
        Request $request,
        string $channel,
        string $orderRef,
        OmnichannelOrderDetailReader $detailReader,
        MarketplaceWebhookStatusPresenter $statusPresenter,
    ): JsonResponse|View {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $channel = strtolower($channel);
        if (! in_array($channel, ['shopee', 'tiktok'], true)) {
            abort(404);
        }

        if (Schema::hasTable('marketplace_channel_orders')) {
            $exists = MarketplaceChannelOrder::query()
                ->where('channel', $channel)
                ->where('order_ref', $orderRef)
                ->exists();
            if (! $exists) {
                abort(404);
            }
        }

        $payload = $detailReader->build($channel, $orderRef);

        if ($request->wantsJson() || $request->query('format') === 'json') {
            return response()->json($payload);
        }

        if (! $request->ajax()) {
            return $this->showChannelPage($request, $channel, $orderRef, $detailReader, $statusPresenter);
        }

        $manualPost = $this->manualSellPostViewState($channel, $orderRef, $channel, $request->user());
        $flexiManualPost = $this->flexiManualPostViewState($channel, $orderRef, $channel, $request->user());
        $stockPost = $this->stockPostPanelForDetail($channel, $orderRef, $channel, $request->user());

        return view('omnichannel.partials.order-detail-panel', [
            'detail' => $payload,
            'statusPresenter' => $statusPresenter,
            'stockPost' => $stockPost,
            'manualPost' => $manualPost,
            'flexiManualPost' => $flexiManualPost,
            'canMarkFinished' => Omnichannel::userCanMarkFinished($request->user()),
            'showWarehouseRelocationProofJson' => (bool) $request->user()?->is_superadmin,
        ]);
    }

    public function showShopeePage(
        Request $request,
        string $orderRef,
        ShopeeOrderShadowRecorder $shadowRecorder,
        OmnichannelOrdersPageRefreshService $pageRefresh,
        OmnichannelOrderDetailReader $detailReader,
        MarketplaceWebhookStatusPresenter $statusPresenter,
    ): View {
        $shadow = Schema::hasTable('marketplace_order_shadows')
            ? MarketplaceOrderShadow::query()
                ->where('channel', MarketplaceOrderShadow::CHANNEL_SHOPEE)
                ->where('external_order_sn', $orderRef)
                ->first()
            : null;

        $detailFetchedNow = false;
        $detailFromCache = false;

        if ($shadow !== null && ! $shadow->detailFresh()) {
            $shadow = $shadowRecorder->recordFromPush(
                $shadow->shop_id,
                $orderRef,
                $shadow->channel_status,
                (int) ($shadow->last_push_code ?? 3),
            );
            $detailFetchedNow = true;
        }

        if ($detailFetchedNow) {
            $pageRefresh->syncChannelOrderAfterShopeeShadow($orderRef);
        }

        if ($shadow !== null) {
            $detailFromCache = ! $detailFetchedNow && $shadow->detailLoaded();
        }

        $hasChannelOrder = Schema::hasTable('marketplace_channel_orders')
            && MarketplaceChannelOrder::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                ->where('order_ref', $orderRef)
                ->exists();

        if ($shadow === null && ! $hasChannelOrder) {
            abort(404);
        }

        return $this->showChannelPage(
            $request,
            'shopee',
            $orderRef,
            $detailReader,
            $statusPresenter,
            allowMissingChannelOrder: true,
            detailFetchHints: [
                'detailFetchedNow' => $detailFetchedNow,
                'detailFromCache' => $detailFromCache,
            ],
        );
    }

    public function showTikTokPage(
        Request $request,
        string $orderRef,
        OmnichannelOrderDetailReader $detailReader,
        MarketplaceWebhookStatusPresenter $statusPresenter,
    ): View {
        return $this->showChannelPage($request, 'tiktok', $orderRef, $detailReader, $statusPresenter);
    }

    public function showTokopediaPage(
        Request $request,
        string $orderRef,
        OmnichannelOrderDetailReader $detailReader,
        MarketplaceWebhookStatusPresenter $statusPresenter,
    ): View {
        return $this->showChannelPage($request, 'tokopedia', $orderRef, $detailReader, $statusPresenter);
    }

    public function shopeeApiJson(
        Request $request,
        string $ordersn,
        OmnichannelMarketplaceApiJsonService $apiJson,
    ): JsonResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        if (! $this->shopeeOrderExistsForApiJson($ordersn)) {
            abort(404);
        }

        $forceRefresh = $request->isMethod('POST') || $request->boolean('refresh');
        $payload = $apiJson->shopeeOrderDetailJson($ordersn, $forceRefresh);

        return response()->json($this->filterApiJsonResponse($payload));
    }

    /**
     * Maintainer: raw Shopee get_shipping_parameter (courier pickup address_id — not fulfilment gudang).
     */
    public function shopeeShippingParameterJson(
        Request $request,
        string $ordersn,
        OmnichannelMarketplaceApiJsonService $apiJson,
    ): JsonResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);
        abort_unless($request->user()?->is_superadmin, 403);

        if (! $this->shopeeOrderExistsForApiJson($ordersn)) {
            abort(404);
        }

        $packageNumber = $request->query('package_number');
        $packageNumber = is_string($packageNumber) ? trim($packageNumber) : null;
        if ($packageNumber === '') {
            $packageNumber = null;
        }

        $payload = $apiJson->shopeeShippingParameterJson($ordersn, $packageNumber);

        return response()->json($this->filterShippingParameterJsonResponse($payload));
    }

    public function tikTokApiJson(
        Request $request,
        string $orderRef,
        OmnichannelMarketplaceApiJsonService $apiJson,
    ): JsonResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        if (! $this->tikTokOrderExistsForApiJson($orderRef)) {
            abort(404);
        }

        $forceRefresh = $request->isMethod('POST') || $request->boolean('refresh');
        $payload = $apiJson->tikTokOrderDetailJson($orderRef, $forceRefresh);

        return response()->json($this->filterApiJsonResponse($payload));
    }

    public function showChannelPage(
        Request $request,
        string $channel,
        string $orderRef,
        OmnichannelOrderDetailReader $detailReader,
        MarketplaceWebhookStatusPresenter $statusPresenter,
        bool $allowMissingChannelOrder = false,
        ?array $detailFetchHints = null,
    ): View {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $storageChannel = $this->resolveStorageChannel(strtolower($channel));
        $urlChannel = strtolower($channel);

        if (Schema::hasTable('marketplace_channel_orders')) {
            $channelOrder = MarketplaceChannelOrder::query()
                ->where('channel', $storageChannel)
                ->where('order_ref', $orderRef)
                ->first();
            if ($channelOrder === null && ! $allowMissingChannelOrder) {
                abort(404);
            }

            if ($channelOrder !== null) {
                app(OmnichannelBuyerCancelMarketplaceReconcile::class)->reconcileOrder($channelOrder);
            }
        }

        $detail = $detailReader->build($storageChannel, $orderRef);

        $manualPost = $this->manualSellPostViewState($storageChannel, $orderRef, $channel, $request->user());
        $flexiManualPost = $this->flexiManualPostViewState($storageChannel, $orderRef, $channel, $request->user());
        $stockPost = $this->stockPostPanelForDetail($storageChannel, $orderRef, $channel, $request->user());

        $awbScanSkip = $this->awbScanSkipViewState($storageChannel, $orderRef, $channel);
        $detailAwb = $this->detailAwbViewState($storageChannel, $orderRef, $request->user(), $urlChannel);
        $readyToShipClear = $this->readyToShipClearViewState($storageChannel, $orderRef, $urlChannel);

        $shopeeShippingParameterSavedSnapshot = null;
        if (
            $storageChannel === 'shopee'
            && $request->user()?->is_superadmin
        ) {
            $shopeeShippingParameterSavedSnapshot = app(ShopeeShippingParameterSnapshot::class)
                ->loadSnapshotForOrderRef($orderRef);
        }

        return view('omnichannel.channel-order-show', [
            'channelLabel' => $channel === 'tokopedia' ? 'Tokopedia' : ucfirst($storageChannel),
            'storageChannel' => $storageChannel,
            'urlChannel' => $urlChannel,
            'detail' => $detail,
            'statusPresenter' => $statusPresenter,
            'manualPost' => $manualPost,
            'flexiManualPost' => $flexiManualPost,
            'stockPost' => $stockPost,
            'liveUpdateUrl' => $this->channelOrderLiveUpdateRoute($urlChannel, $orderRef),
            'awbScanSkip' => $awbScanSkip,
            'detailAwb' => $detailAwb,
            'readyToShipClear' => $readyToShipClear,
            'detailFetchedNow' => (bool) ($detailFetchHints['detailFetchedNow'] ?? false),
            'detailFromCache' => (bool) ($detailFetchHints['detailFromCache'] ?? false),
            'marketplaceApiJsonUrl' => $this->marketplaceApiJsonRoute($urlChannel, $orderRef),
            'shopeeShippingParameterJsonUrl' => $request->user()?->is_superadmin
                ? $this->shopeeShippingParameterJsonRoute($urlChannel, $orderRef)
                : null,
            'shopeeShippingParameterSavedSnapshot' => $shopeeShippingParameterSavedSnapshot,
            'canMarkFinished' => Omnichannel::userCanMarkFinished($request->user()),
        ]);
    }

    public function markAwbReadyWithoutScan(
        Request $request,
        string $channel,
        string $orderRef,
        OmnichannelAwbScanService $scan,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $urlChannel = strtolower($channel);
        if ($urlChannel !== 'shopee') {
            abort(404);
        }

        if (! Schema::hasTable('marketplace_channel_orders')) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Tabel marketplace_channel_orders belum ada.');
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', 'shopee')
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Order tidak ditemukan.');
        }

        try {
            $flexiMoveError = $scan->markScannedWithoutBarcode($request->user(), $order);
        } catch (\InvalidArgumentException $e) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', $e->getMessage());
        }

        $response = $this->redirectToOrderShow($urlChannel, $orderRef)
            ->with('success', 'Pesanan dipindah ke Siap kirim tanpa scan barcode.');
        if ($flexiMoveError !== null) {
            $response = $response->with('warning', 'FLEXI MOVE '.$orderRef.': '.$flexiMoveError);
        }

        return $response;
    }

    public function clearShopeeReadyToShip(
        Request $request,
        string $channel,
        string $orderRef,
        OmnichannelReadyToShipClearService $clearService,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $urlChannel = strtolower($channel);
        if (! in_array($urlChannel, $this->readyToShipClearUrlChannels(), true)) {
            abort(404);
        }

        if (! $clearService->columnsReady()) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Kolom siap kirim belum tersedia — jalankan migrasi.');
        }

        $storageChannel = $this->resolveStorageChannel($urlChannel);

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $storageChannel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Order tidak ditemukan.');
        }

        try {
            $flexiMoveError = $clearService->clear($request->user(), $order);
        } catch (\InvalidArgumentException $e) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', $e->getMessage());
        }

        $response = $this->redirectToOrderShow($urlChannel, $orderRef)
            ->with('success', 'Order dikeluarkan dari Siap kirim (diserahkan kurir).');
        if ($flexiMoveError !== null) {
            $response = $response->with('warning', 'FLEXI MOVE '.$orderRef.': '.$flexiMoveError);
        }

        return $response;
    }

    public function acceptBuyerCancellation(
        Request $request,
        string $channel,
        string $orderRef,
        OmnichannelBuyerCancellationResponseService $cancellationResponse,
    ): RedirectResponse {
        return $this->handleBuyerCancellationResponse(
            $request,
            $channel,
            $orderRef,
            $cancellationResponse,
            accept: true,
        );
    }

    public function rejectBuyerCancellation(
        Request $request,
        string $channel,
        string $orderRef,
        OmnichannelBuyerCancellationResponseService $cancellationResponse,
    ): RedirectResponse {
        return $this->handleBuyerCancellationResponse(
            $request,
            $channel,
            $orderRef,
            $cancellationResponse,
            accept: false,
        );
    }

    private function handleBuyerCancellationResponse(
        Request $request,
        string $channel,
        string $orderRef,
        OmnichannelBuyerCancellationResponseService $cancellationResponse,
        bool $accept,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $urlChannel = strtolower($channel);
        if (! in_array($urlChannel, ['shopee', 'tiktok', 'tokopedia'], true)) {
            abort(404);
        }

        $storageChannel = $this->resolveStorageChannel($urlChannel);

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $storageChannel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return redirect()->back()->with('error', 'Order tidak ditemukan.');
        }

        try {
            if ($accept) {
                $message = $cancellationResponse->accept($request->user(), $order)
                    ?? 'Pembatalan pembeli diterima. Order diperbarui dari marketplace.';
            } else {
                $reason = $request->validate(['reject_reason' => ['nullable', 'string', 'max:255']])['reject_reason'] ?? null;
                $message = $cancellationResponse->reject($request->user(), $order, $reason)
                    ?? 'Pembatalan pembeli ditolak. Lanjutkan proses kirim di marketplace jika perlu.';
            }
        } catch (TikTokCancelRejectReasonRequired $e) {
            return redirect()->back()->with('cancelRejectReasonChoice', [
                'channel' => $urlChannel,
                'order_ref' => $order->order_ref,
                'message' => $e->getMessage(),
                'reasons' => $e->reasons,
            ]);
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->back()->with('success', $message);
    }

    public function bulkClearShopeeReadyToShip(
        Request $request,
        OmnichannelReadyToShipClearService $clearService,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        if (! $clearService->columnsReady()) {
            return redirect()->back()->with('error', 'Kolom siap kirim belum tersedia — jalankan migrasi.');
        }

        $validated = $request->validate([
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.channel' => ['required', 'string', 'max:32'],
            'rows.*.order_ref' => ['required', 'string', 'max:64'],
            'rows.*.shop_ref' => ['nullable', 'string', 'max:64'],
        ]);

        $successRefs = [];
        $skippedLines = [];
        $notFoundRefs = [];

        foreach ($validated['rows'] as $row) {
            $channel = strtolower(trim((string) $row['channel']));
            $orderRef = trim((string) $row['order_ref']);
            if ($orderRef === '') {
                continue;
            }

            if (! in_array($channel, $this->readyToShipClearUrlChannels(), true)) {
                $skippedLines[] = "{$orderRef} (channel tidak didukung)";

                continue;
            }

            $storageChannel = $this->resolveStorageChannel($channel);

            $order = MarketplaceChannelOrder::query()
                ->where('channel', $storageChannel)
                ->where('order_ref', $orderRef)
                ->first();

            if ($order === null) {
                $notFoundRefs[] = $orderRef;

                continue;
            }

            try {
                $flexiMoveError = $clearService->clear($request->user(), $order);
                $successRefs[] = $orderRef;
                if ($flexiMoveError !== null) {
                    $this->addWarningFlash('FLEXI MOVE '.$orderRef.': '.$flexiMoveError);
                }
            } catch (\InvalidArgumentException $e) {
                $skippedLines[] = "{$orderRef}: {$e->getMessage()}";
            }
        }

        if ($successRefs === [] && $skippedLines === [] && $notFoundRefs === []) {
            return redirect()->back()->with('error', 'Tidak ada baris order yang valid dipilih.');
        }

        $response = redirect()->back();

        if ($successRefs !== []) {
            $response->with(
                'success',
                count($successRefs).' order ditandai diserahkan kurir: '.implode(', ', $successRefs),
            );
        }

        if ($skippedLines !== []) {
            $this->addWarningFlash(implode(' · ', $skippedLines));
        }

        if ($notFoundRefs !== []) {
            $this->addWarningFlash('Tidak ditemukan: '.implode(', ', $notFoundRefs));
        }

        return $response;
    }

    /**
     * One bulk click can give several warnings, and a plain flash keeps only the last one.
     */
    private function addWarningFlash(string $message): void
    {
        $previous = trim((string) session('warning', ''));
        session()->flash('warning', $previous === '' ? $message : $previous.' · '.$message);
    }

    public function markOrderFinished(
        Request $request,
        string $channel,
        string $orderRef,
        OmnichannelMarkOrderFinishedService $markFinishedService,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanMarkFinished($request->user()), 403);

        $urlChannel = strtolower($channel);
        if (! in_array($urlChannel, $this->markFinishedUrlChannels(), true)) {
            abort(404);
        }

        if (! $markFinishedService->columnsReady()) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Kolom tandai selesai belum tersedia — jalankan migrasi.');
        }

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:255'],
            'without_sell' => ['nullable', 'boolean'],
        ]);

        $storageChannel = $this->resolveStorageChannel($urlChannel);

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $storageChannel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Order tidak ditemukan.');
        }

        try {
            $result = $markFinishedService->markFinished(
                $request->user(),
                $order,
                $validated['note'] ?? null,
                $request->boolean('without_sell'),
            );
        } catch (\InvalidArgumentException $e) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', $e->getMessage());
        }

        return $this->redirectToOrderShow($urlChannel, $orderRef)
            ->with('success', $result === OmnichannelMarkOrderFinishedService::RESULT_CANCELLED
                ? 'Order ternyata sudah batal di marketplace: dipindah ke Dibatalkan, error hilang dan stok yang dipesan dikembalikan.'
                : 'Order ditandai selesai (tanpa posting SELL / retur).');
    }

    public function bulkMarkOrderFinished(
        Request $request,
        OmnichannelMarkOrderFinishedService $markFinishedService,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanMarkFinished($request->user()), 403);

        if (! $markFinishedService->columnsReady()) {
            return redirect()->back()->with('error', 'Kolom tandai selesai belum tersedia — jalankan migrasi.');
        }

        $validated = $request->validate([
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.channel' => ['required', 'string', 'max:32'],
            'rows.*.order_ref' => ['required', 'string', 'max:64'],
            'rows.*.shop_ref' => ['nullable', 'string', 'max:64'],
            'note' => ['nullable', 'string', 'max:255'],
            'without_sell' => ['nullable', 'boolean'],
        ]);
        $withoutSell = $request->boolean('without_sell');

        $skippedLines = [];
        $notFoundRefs = [];
        $orders = [];
        foreach ($validated['rows'] as $row) {
            $channel = strtolower(trim((string) $row['channel']));
            $orderRef = trim((string) $row['order_ref']);
            if ($orderRef === '') {
                continue;
            }

            if (! in_array($channel, $this->markFinishedUrlChannels(), true)) {
                $skippedLines[] = "{$orderRef} (channel tidak didukung)";

                continue;
            }

            $order = MarketplaceChannelOrder::query()
                ->where('channel', $this->resolveStorageChannel($channel))
                ->where('order_ref', $orderRef)
                ->first();

            if ($order === null) {
                $notFoundRefs[] = $orderRef;

                continue;
            }

            $orders[] = $order;
        }

        // An order Aria still waits for costs a marketplace call, so those come last and stop in time.
        [$slow, $fast] = collect($orders)->partition(
            fn (MarketplaceChannelOrder $order): bool => $markFinishedService->asksMarketplace($order),
        );
        $deadline = microtime(true) + self::WEB_MARKETPLACE_SECONDS;

        $successRefs = [];
        $cancelledRefs = [];
        $withoutSellRefs = [];
        $stillOpenLines = [];
        $noAnswerRefs = [];
        $notReachedRefs = [];
        foreach ($fast->values()->concat($slow) as $position => $order) {
            $orderRef = (string) $order->order_ref;
            if ($position >= $fast->count() && microtime(true) > $deadline) {
                $notReachedRefs[] = $orderRef;

                continue;
            }

            try {
                $result = $markFinishedService->markFinished(
                    $request->user(),
                    $order,
                    $validated['note'] ?? null,
                    $withoutSell,
                );
                if ($result === OmnichannelMarkOrderFinishedService::RESULT_CANCELLED) {
                    $cancelledRefs[] = $orderRef;
                } else {
                    $successRefs[] = $orderRef;
                }
            } catch (OmnichannelFinishWithoutSellException) {
                $withoutSellRefs[] = $orderRef;
            } catch (OmnichannelFinishStillOpenException $e) {
                if ($e->marketplaceStatus === null) {
                    $noAnswerRefs[] = $orderRef;
                } else {
                    $stillOpenLines[] = "{$orderRef} ({$e->marketplaceStatus})";
                }
            } catch (\InvalidArgumentException $e) {
                $skippedLines[] = "{$orderRef}: {$e->getMessage()}";
            }
        }

        if ($orders === [] && $skippedLines === [] && $notFoundRefs === []) {
            return redirect()->back()->with('error', 'Tidak ada baris order yang valid dipilih.');
        }

        $success = array_filter([
            $successRefs === [] ? null : count($successRefs).' order ditandai selesai: '.implode(', ', $successRefs),
            $cancelledRefs === [] ? null : count($cancelledRefs).' order ternyata sudah batal di marketplace (error hilang, stok yang dipesan dikembalikan): '
                .implode(', ', $cancelledRefs),
        ]);
        $response = redirect()->back();
        if ($success !== []) {
            $response->with('success', implode(' · ', $success));
        }

        foreach (array_filter([
            $withoutSellRefs === [] ? null : count($withoutSellRefs).' order belum ditutup karena belum ada SELL di Aria: '
                .implode(', ', $withoutSellRefs).'. '.OmnichannelFinishWithoutSellException::WHAT_TO_DO,
            $stillOpenLines === [] ? null : count($stillOpenLines).' order belum ditutup karena masih aktif di marketplace: '
                .implode(', ', $stillOpenLines).'. Selesaikan errornya supaya order bisa dikirim.',
            $noAnswerRefs === [] ? null : count($noAnswerRefs).' order belum ditutup karena marketplace tidak menjawab: '
                .implode(', ', $noAnswerRefs).'. Coba lagi beberapa menit lagi.',
            $notReachedRefs === [] ? null : count($notReachedRefs).' order belum sempat dicek ke marketplace: '
                .implode(', ', $notReachedRefs).'. Klik Tandai selesai lagi untuk sisanya.',
            $skippedLines === [] ? null : implode(' · ', $skippedLines),
            $notFoundRefs === [] ? null : 'Tidak ditemukan: '.implode(', ', $notFoundRefs),
        ]) as $warning) {
            $this->addWarningFlash($warning);
        }

        return $response;
    }

    public function bulkMarkAwbReadyWithoutScan(
        Request $request,
        OmnichannelAwbScanService $scan,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        if (! Schema::hasTable('marketplace_channel_orders')) {
            return redirect()->back()->with('error', 'Tabel marketplace_channel_orders belum ada.');
        }

        $validated = $request->validate([
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.channel' => ['required', 'string', 'max:32'],
            'rows.*.order_ref' => ['required', 'string', 'max:64'],
            'rows.*.shop_ref' => ['nullable', 'string', 'max:64'],
        ]);

        $successRefs = [];
        $skippedLines = [];
        $notFoundRefs = [];

        foreach ($validated['rows'] as $row) {
            $channel = strtolower(trim((string) $row['channel']));
            $orderRef = trim((string) $row['order_ref']);
            if ($orderRef === '') {
                continue;
            }

            if ($channel !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
                $skippedLines[] = "{$orderRef} (bukan Shopee)";

                continue;
            }

            $order = MarketplaceChannelOrder::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                ->where('order_ref', $orderRef)
                ->first();

            if ($order === null) {
                $notFoundRefs[] = $orderRef;

                continue;
            }

            try {
                $scan->markScannedWithoutBarcode($request->user(), $order);
                $successRefs[] = $orderRef;
            } catch (\InvalidArgumentException $e) {
                $skippedLines[] = "{$orderRef}: {$e->getMessage()}";
            }
        }

        if ($successRefs === [] && $skippedLines === [] && $notFoundRefs === []) {
            return redirect()->back()->with('error', 'Tidak ada baris order yang valid dipilih.');
        }

        $response = redirect()->back();

        if ($successRefs !== []) {
            $response->with(
                'success',
                count($successRefs).' order Shopee dipindah ke Siap kirim tanpa scan: '.implode(', ', $successRefs),
            );
        }

        if ($skippedLines !== []) {
            $preview = array_slice($skippedLines, 0, 8);
            $tail = count($skippedLines) > 8 ? ' …' : '';
            session()->flash(
                'warning',
                count($skippedLines).' order dilewati — '.implode('; ', $preview).$tail,
            );
        }

        if ($notFoundRefs !== []) {
            session()->flash(
                'warning',
                count($notFoundRefs).' order tidak ditemukan: '.implode(', ', array_slice($notFoundRefs, 0, 8)),
            );
        }

        if ($successRefs === []) {
            return $response->with(
                'error',
                'Tidak ada order yang bisa dipindah ke Siap kirim (Minta AWB dulu, belum discan).',
            );
        }

        return $response;
    }

    public function updateTikTokFromLive(
        Request $request,
        string $orderRef,
        OmnichannelOrdersPageRefreshService $pageRefresh,
    ): RedirectResponse {
        return $this->updateChannelOrderFromLive($request, 'tiktok', $orderRef, $pageRefresh);
    }

    public function updateTokopediaFromLive(
        Request $request,
        string $orderRef,
        OmnichannelOrdersPageRefreshService $pageRefresh,
    ): RedirectResponse {
        return $this->updateChannelOrderFromLive($request, 'tokopedia', $orderRef, $pageRefresh);
    }

    private function updateChannelOrderFromLive(
        Request $request,
        string $channel,
        string $orderRef,
        OmnichannelOrdersPageRefreshService $pageRefresh,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $urlChannel = strtolower($channel);
        $storageChannel = $this->resolveStorageChannel($urlChannel);

        if (! Schema::hasTable('marketplace_channel_orders')) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Tabel orders belum ada — jalankan migrasi.');
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $storageChannel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Order tidak ditemukan.');
        }

        [$flash, $message] = $pageRefresh->refreshOneForUser($order);

        return $this->redirectToOrderShow($urlChannel, $orderRef)->with($flash, $message);
    }

    /**
     * Emergency maintainer path to tweak warehouse_item.on_order for one SKU — not exposed in ops UI.
     * Prefer `php artisan omnichannel:reconcile-on-order` for ledger-aligned corrections.
     * Restricted to the superadmin account (user id 1); omnichannel-orders permission is not sufficient.
     */
    public function adjustOnOrder(
        Request $request,
        string $channel,
        string $orderRef,
    ): RedirectResponse {
        abort_unless($request->user()?->is_superadmin, 403);

        $urlChannel = strtolower($channel);
        $storageChannel = $this->resolveStorageChannel($urlChannel);

        $validated = $request->validate([
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'item_id' => ['required', 'integer', 'min:1'],
            'adjust_mode' => ['required', 'in:target,delta'],
            'target_on_order' => ['nullable', 'numeric', 'min:0'],
            'delta_on_order' => ['nullable', 'numeric'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $warehouseId = (int) $validated['warehouse_id'];
        $itemId = (int) $validated['item_id'];

        if (! Schema::hasTable('marketplace_channel_orders')) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Tabel marketplace_channel_orders belum ada.');
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $storageChannel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Order tidak ditemukan.');
        }

        if ((int) ($order->aria_warehouse_id ?? 0) !== $warehouseId) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Gudang tidak cocok dengan order ini.');
        }

        $delta = 0.0;
        if ($validated['adjust_mode'] === 'delta') {
            if (! isset($validated['delta_on_order'])) {
                return $this->redirectToOrderShow($urlChannel, $orderRef)
                    ->with('error', 'Isi delta on_order.');
            }
            $delta = (float) $validated['delta_on_order'];
        } else {
            if (! isset($validated['target_on_order'])) {
                return $this->redirectToOrderShow($urlChannel, $orderRef)
                    ->with('error', 'Isi nilai target on_order.');
            }
            $current = (float) (WarehouseItem::query()
                ->where('warehouse_id', $warehouseId)
                ->where('item_id', $itemId)
                ->value('on_order') ?? 0);
            $delta = (float) $validated['target_on_order'] - $current;
        }

        if (abs($delta) < 0.0001) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('warning', 'Tidak ada perubahan on_order.');
        }

        $row = WarehouseItem::applyOnOrderDelta($warehouseId, $itemId, $delta);
        $itemCode = Item::query()->whereKey($itemId)->value('code') ?? '#'.$itemId;
        $note = trim((string) ($validated['note'] ?? ''));

        $message = sprintf(
            'on_order %s di gudang #%d diset ke %s (Δ %s).',
            $itemCode,
            $warehouseId,
            number_format((float) $row->on_order, 2, '.', ''),
            ($delta >= 0 ? '+' : '').number_format($delta, 2, '.', ''),
        );
        if ($note !== '') {
            $message .= ' Catatan: '.$note;
        }

        return $this->redirectToOrderShow($urlChannel, $orderRef)->with('success', $message);
    }

    /**
     * Ledger-aligned on_order fix for one SKU from order detail (scoped reconcile).
     */
    public function reconcileOnOrderLine(
        Request $request,
        string $channel,
        string $orderRef,
        OmnichannelOnOrderReconcileService $reconcile,
    ): RedirectResponse {
        abort_unless(
            Omnichannel::userCanOrders($request->user()) || Omnichannel::userCanTools($request->user()),
            403,
        );

        $urlChannel = strtolower($channel);
        $storageChannel = $this->resolveStorageChannel($urlChannel);

        $validated = $request->validate([
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'item_id' => ['required', 'integer', 'min:1'],
            'force' => ['sometimes', 'boolean'],
            'force_confirm' => ['nullable', 'string', 'max:32'],
        ]);

        if (! $reconcile->ready()) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Tabel warehouse_item.on_order atau marketplace_on_order_reservations belum tersedia.');
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $storageChannel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Order tidak ditemukan.');
        }

        $warehouseId = (int) $validated['warehouse_id'];
        $itemId = (int) $validated['item_id'];

        if ((int) ($order->aria_warehouse_id ?? 0) !== $warehouseId) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Gudang tidak cocok dengan order ini.');
        }

        $rows = $reconcile->buildDriftRows($warehouseId, $itemId, 1);
        if ($rows->isEmpty()) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('success', 'Tidak ada drift on_order untuk SKU ini — sudah selaras dengan ledger.');
        }

        $row = $rows->first();
        $force = (bool) ($validated['force'] ?? false);

        if ($row->requires_force) {
            if (! $force) {
                return $this->redirectToOrderShow($urlChannel, $orderRef)
                    ->with(
                        'warning',
                        'Penyesuaian menurunkan on_order — centang Force dan ketik FORCE, atau gunakan Omnichannel → Tools untuk reconcile bulk.',
                    );
            }
            if (($validated['force_confirm'] ?? '') !== 'FORCE') {
                return $this->redirectToOrderShow($urlChannel, $orderRef)
                    ->with('error', 'Penurunan on_order: ketik FORCE pada konfirmasi.');
            }
        }

        $stats = $reconcile->applyRows($rows, $force);
        $itemCode = Item::query()->whereKey($itemId)->value('code') ?? '#'.$itemId;

        $message = sprintf(
            'Reconcile on_order %s gudang #%d: %d diperbarui, %d dibuat (target ledger %s).',
            $itemCode,
            $warehouseId,
            $stats['updated'],
            $stats['created'],
            number_format((float) $row->target_on_order, 2, '.', ''),
        );

        if ($stats['skipped_requires_force'] > 0) {
            $message .= ' Masih tertahan (butuh force): '.$stats['skipped_requires_force'].'.';
        }

        return $this->redirectToOrderShow($urlChannel, $orderRef)->with('success', $message);
    }

    /**
     * Move Shopee marketplace_on_order_reservations from pickup-stale gudang to order aria_warehouse_id.
     */
    public function realignPickupOnOrder(
        Request $request,
        string $channel,
        string $orderRef,
        MarketplaceShopeePickupOnOrderRealign $pickupRealign,
        OmnichannelPostSellOrderFlagsRefresher $refresher,
    ): RedirectResponse {
        abort_unless(
            Omnichannel::userCanOrders($request->user()) || Omnichannel::userCanTools($request->user()),
            403,
        );

        $urlChannel = strtolower($channel);
        if ($urlChannel !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            abort(404);
        }

        $storageChannel = $this->resolveStorageChannel($urlChannel);

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $storageChannel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Order tidak ditemukan.');
        }

        if (app(MarketplaceSellPostGuard::class)->nativeAlreadyPosted($order)) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with(
                    'warning',
                    'Transaksi SELL untuk order ini sudah ada — jangan pindahkan reservasi. Gunakan Hapus reservasi usang lalu Reconcile SKU bila kolom on_order masih salah.',
                );
        }

        if (! $pickupRealign->enabledForOrder($order)) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Realign reservasi pickup hanya untuk order Shopee non-FLEXI dengan on_order aktif.');
        }

        $toWarehouseId = (int) ($order->aria_warehouse_id ?? 0);
        if ($toWarehouseId <= 0) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Gudang order belum dipetakan (aria_warehouse_id).');
        }

        $fromWarehouseIds = $pickupRealign->distinctReservationWarehouseIdsOtherThan($order, $toWarehouseId);
        if ($fromWarehouseIds === []) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('success', 'Tidak ada reservasi on_order di gudang lain — sudah selaras dengan gudang order.');
        }

        $movedFrom = [];
        foreach ($fromWarehouseIds as $fromWarehouseId) {
            $error = $pickupRealign->realignOrReportError($order, $fromWarehouseId, $toWarehouseId);
            if ($error !== null) {
                return $this->redirectToOrderShow($urlChannel, $orderRef)
                    ->with('error', 'Realign dari gudang #'.$fromWarehouseId.' gagal: '.$error);
            }
            $movedFrom[] = $fromWarehouseId;
        }

        $remaining = $pickupRealign->distinctReservationWarehouseIdsOtherThan($order, $toWarehouseId);
        if ($remaining !== []) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with(
                    'error',
                    'Masih ada reservasi on_order di gudang lain (#'.implode(', #', $remaining).') setelah realign.',
                );
        }

        $refresher->refreshOrder($order->fresh());

        $fromList = implode(', #', $movedFrom);

        return $this->redirectToOrderShow($urlChannel, $orderRef)
            ->with(
                'success',
                'Reservasi on_order dipindahkan ke gudang #'.$toWarehouseId.' (dari #'.$fromList.'). Status native post diperbarui.',
            );
    }

    public function releaseStaleOnOrderReservations(
        Request $request,
        string $channel,
        string $orderRef,
        OmnichannelOnOrderStaleReservationRelease $release,
    ): RedirectResponse {
        abort_unless(
            Omnichannel::userCanOrders($request->user()) || Omnichannel::userCanTools($request->user()),
            403,
        );

        $urlChannel = strtolower($channel);
        $storageChannel = $this->resolveStorageChannel($urlChannel);

        $validated = $request->validate([
            'item_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $storageChannel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Order tidak ditemukan.');
        }

        $itemId = isset($validated['item_id']) ? (int) $validated['item_id'] : null;
        $result = $release->releaseForPostedOrder($order, $itemId);

        if (! $result['released']) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('warning', $result['message']);
        }

        $flash = $result['rows_deleted'] > 0 ? 'success' : 'warning';

        return $this->redirectToOrderShow($urlChannel, $orderRef)->with($flash, $result['message']);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function stockPostPanelForDetail(
        string $storageChannel,
        string $orderRef,
        string $urlChannel,
        ?\App\Models\User $viewer = null,
    ): ?array {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return null;
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $storageChannel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return null;
        }

        $panel = app(OmnichannelOrderStockPostPresenter::class)
            ->forOrder($order, $urlChannel, $viewer);

        if ($panel['show'] && $this->userCanRefreshPostSellStatus($viewer)) {
            $panel['can_repair_post_sell_status'] = $this->shouldOfferRepairPostSellStatus($order, $panel);
            $panel['repair_post_sell_status_url'] = route('omnichannel.orders.refresh-post-sell-status', [
                'channel' => strtolower($urlChannel),
                'orderRef' => $orderRef,
            ]);
        }

        return $panel;
    }

    public function postSell(
        Request $request,
        string $channel,
        string $orderRef,
        OmnichannelShippedOrderPoster $poster,
        OmnichannelPostSellEligibility $eligibility,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $urlChannel = strtolower($channel);
        $storageChannel = $this->resolveStorageChannel($urlChannel);

        if (! Schema::hasTable('marketplace_channel_orders')) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Tabel marketplace_channel_orders belum ada.');
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $storageChannel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Order tidak ditemukan.');
        }

        if (! $eligibility->canOfferManualPost($order)) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Order ini tidak dapat diposting manual.');
        }

        $result = $poster->postOrder($order, false, returnVerifySellBackfill: false, allowInstantPreShipManualOverride: true);

        if ($result['posted']) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('success', 'Transaksi SELL dibuat untuk '.$order->order_ref.'.');
        }

        if ($result['skipped']) {
            $message = $result['error'] ?? 'Order dilewati.';
            if ($message === 'Transaction sudah ada.') {
                return $this->redirectToOrderShow($urlChannel, $orderRef)
                    ->with('success', 'Invoice sudah ada — order ditandai terhubung.');
            }

            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('warning', $message);
        }

        return $this->redirectToOrderShow($urlChannel, $orderRef)
            ->with('error', $result['error'] ?? 'Posting gagal.');
    }

    public function createFlexiSell(
        Request $request,
        string $channel,
        string $orderRef,
        ShopeeFlexiOrderLookupService $lookup,
        ShopeeFlexiSellPrefillService $prefillService,
        ShopeeSyncInvoicePrefix $invoicePrefix,
        JubelioSellInvoiceGuard $sellInvoiceGuard,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $urlChannel = strtolower($channel);
        if ($urlChannel !== 'shopee') {
            abort(404);
        }

        if (! Transaction::userCanAccessType($request->user(), 'sell')) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Anda tidak punya izin membuat transaksi SELL.');
        }

        $shopId = (int) (MarketplaceChannelOrder::query()
            ->where('channel', 'shopee')
            ->where('order_ref', $orderRef)
            ->value('shop_ref') ?? 0);

        if ($shopId <= 0 || ! $invoicePrefix->isFlexiExportShop($shopId)) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Order ini bukan shop FLEXI export.');
        }

        $orderSn = $lookup->normalizeOrderSn($orderRef);
        $invoice = $invoicePrefix->invoiceForOrderSn($shopId, $orderSn);

        if ($sellInvoiceGuard->sellInvoiceInTransactions($invoice)) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Invoice sudah ada di Transaksi.');
        }

        $result = $prefillService->build($shopId, $orderSn);
        if (! ($result['success'] ?? false) || empty($result['prefill'])) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', $result['message'] ?? 'Gagal membangun prefill SELL FLEXI.');
        }

        Session::put('transaction_sell_prefill', $result['prefill']);

        return redirect()->route('transactions.create', ['type' => 'sell']);
    }

    public function createManualSell(
        Request $request,
        string $channel,
        string $orderRef,
        OmnichannelChannelOrderManualSellPrefillService $prefillService,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $urlChannel = strtolower($channel);
        $storageChannel = $this->resolveStorageChannel($urlChannel);

        if (! Transaction::userCanAccessType($request->user(), 'sell')) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Anda tidak punya izin membuat transaksi SELL.');
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $storageChannel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Order tidak ditemukan.');
        }

        $offer = $prefillService->offerState($order, $request->user(), $urlChannel, $orderRef);
        if (empty($offer['url'])) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', $offer['block_reason'] ?? 'Buat SELL manual tidak tersedia untuk order ini.');
        }

        $result = $prefillService->build($order);
        if (! ($result['success'] ?? false) || empty($result['prefill'])) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', $result['message'] ?? 'Gagal membangun prefill SELL manual.');
        }

        $request->session()->put('transaction_sell_prefill', $result['prefill']);

        return redirect()->route('transactions.create', ['type' => 'sell']);
    }

    public function createPartialReturn(
        Request $request,
        string $channel,
        string $orderRef,
        \App\Services\Marketplace\OmnichannelChannelOrderPartialReturnEntryService $entryService,
        \App\Services\Marketplace\OmnichannelReturnPartialPrefillService $partialPrefill,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $urlChannel = strtolower($channel);
        $storageChannel = $this->resolveStorageChannel($urlChannel);

        if (! Transaction::userCanAccessType($request->user(), 'return')) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Anda tidak punya izin membuat transaksi RETURN.');
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $storageChannel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Order tidak ditemukan.');
        }

        $offer = $entryService->offerState($order, $request->user(), $urlChannel, $orderRef);
        if (empty($offer['url'])) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', $offer['block_reason'] ?? 'Partial RETURN tidak tersedia untuk order ini.');
        }

        $result = $partialPrefill->build($order, fromOrderDetail: true);
        if (! ($result['success'] ?? false) || empty($result['prefill'])) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', $result['message'] ?? 'Gagal membangun prefill RETURN.');
        }

        $request->session()->put('transaction_omnichannel_return_prefill', $result['prefill']);

        return redirect()->route('transactions.create', ['type' => 'return']);
    }

    public function refreshPostSellStatus(
        Request $request,
        string $channel,
        string $orderRef,
        OmnichannelPostSellOrderFlagsRefresher $refresher,
        OmnichannelShippedOrderPoster $poster,
        MarketplaceSellPostGuard $sellPostGuard,
        OmnichannelOrdersPageRefreshService $pageRefresh,
    ): RedirectResponse {
        abort_unless($this->userCanRefreshPostSellStatus($request->user()), 403);

        $urlChannel = strtolower($channel);
        $storageChannel = $this->resolveStorageChannel($urlChannel);

        if (! Schema::hasTable('marketplace_channel_orders')) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Tabel marketplace_channel_orders belum ada.');
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $storageChannel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Order tidak ditemukan.');
        }

        $sellPostGuard->clearStalePostedTransactionId($order);
        $order->refresh();

        $lineMissingNeedle = 'Baris item tidak ditemukan';
        if ($storageChannel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $storedBlock = (string) ($order->post_sell_block_reason ?? '');
            $diagnoseBlock = $poster->diagnosePrimarySkipReason($order);
            if (str_contains($storedBlock, $lineMissingNeedle)
                || str_contains($diagnoseBlock, $lineMissingNeedle)) {
                $pageRefresh->refreshShopeeShadowFromApi($order);
                $order->refresh();
            }
        }

        $refresher->refreshOrder($order->fresh());
        $order->refresh();

        $transactionId = $sellPostGuard->existingSellTransactionIdForOrder($order);
        $diagnose = $poster->diagnosePrimarySkipReason($order);

        if ($transactionId !== null) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with(
                    'success',
                    'Status native post diperbarui. Transaksi SELL terhubung (#'.$transactionId.').',
                );
        }

        if ($diagnose === '(would post)') {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('success', 'Status native post diperbarui. Order siap dipost (tidak ada blokir aktif).');
        }

        if (str_contains($diagnose, OmnichannelPostSellEligibility::REJECT_JUBELIO_QUEUE)) {
            $invoice = app(OmnichannelPostSellEligibility::class)->resolveInvoice($order);

            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with(
                    'warning',
                    'Status diperbarui, tetapi masih diblokir: '.$diagnose
                    .($invoice !== '' ? ' Lihat antrean Jubelio untuk invoice '.$invoice.'.' : ''),
                );
        }

        return $this->redirectToOrderShow($urlChannel, $orderRef)
            ->with('success', 'Status native post diperbarui. Blokir saat ini: '.$diagnose);
    }

    public function deferJubelioForNative(
        Request $request,
        string $channel,
        string $orderRef,
        MarketplaceSellPostGuard $sellPostGuard,
        OmnichannelJubelioCutoverGate $cutoverGate,
        OmnichannelPostSellOrderFlagsRefresher $refresher,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanTools($request->user()), 403);

        $urlChannel = strtolower($channel);
        $storageChannel = $this->resolveStorageChannel($urlChannel);

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $storageChannel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Order tidak ditemukan.');
        }

        $invoice = app(OmnichannelPostSellEligibility::class)->resolveInvoice($order);
        if ($invoice === '') {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Invoice SELL tidak dapat ditentukan untuk order ini.');
        }

        $jubelioOrder = Jubelioorder::query()
            ->where('type', 'SELL')
            ->where('invoice', $invoice)
            ->orderByDesc('id')
            ->first();

        if ($jubelioOrder === null) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Baris antrian Jubelio SELL tidak ditemukan untuk invoice '.$invoice.'.');
        }

        $blocksNative = $sellPostGuard->jubelioQueueBlocksNative($invoice, $order->order_ref);
        $hasSellTxn = $sellPostGuard->existingSellTransactionId($invoice) !== null;
        $isDeferred = $sellPostGuard->isJubelioDeferredToNative($jubelioOrder);
        $pendingNativeQueueHygiene = (int) $jubelioOrder->status === 0
            && $cutoverGate->stopFeedingJubelioQueue()
            && $cutoverGate->isNativeMarketplaceInvoice($invoice);

        $canHandOff = $invoice !== ''
            && $cutoverGate->isNativeMarketplaceInvoice($invoice)
            && ($blocksNative || $pendingNativeQueueHygiene)
            && ! $hasSellTxn
            && ! $isDeferred;

        if (! $canHandOff) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Antrian Jubelio tidak dapat dilepas ke native untuk invoice ini.');
        }

        $sellPostGuard->finishJubelioSellDeferredToOmnichannel(
            $jubelioOrder,
            (int) $jubelioOrder->run_count + 1,
            (int) ($request->user()?->id ?? 0),
        );

        $refresher->refreshOrder($order->fresh());

        return $this->redirectToOrderShow($urlChannel, $orderRef)
            ->with(
                'success',
                'Antrian Jubelio diselesaikan untuk posting native (tanpa transaksi Jubelio). Invoice: '.$invoice,
            );
    }

    public function resetJubelioGhostQueue(
        Request $request,
        string $channel,
        string $orderRef,
        MarketplaceSellPostGuard $sellPostGuard,
        OmnichannelPostSellOrderFlagsRefresher $refresher,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanTools($request->user()), 403);

        $urlChannel = strtolower($channel);
        $storageChannel = $this->resolveStorageChannel($urlChannel);

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $storageChannel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Order tidak ditemukan.');
        }

        $invoice = app(OmnichannelPostSellEligibility::class)->resolveInvoice($order);
        $ghost = $sellPostGuard->findGhostJubelioSellForInvoice($invoice);
        if ($ghost === null) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('warning', 'Tidak ada antrian Jubelio SUCCESS hantu untuk invoice '.$invoice.'.');
        }

        if (! $sellPostGuard->resetGhostJubelioSellSuccess($ghost)) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', 'Gagal mereset antrian Jubelio #'.$ghost->id.'.');
        }

        $refresher->refreshOrder($order->fresh());

        return $this->redirectToOrderShow($urlChannel, $orderRef)
            ->with(
                'success',
                'Antrian Jubelio #'.$ghost->id.' dikembalikan ke pending (SUCCESS tanpa SELL). Status native post diperbarui untuk invoice '.$invoice.'.',
            );
    }

    /**
     * @return array{
     *     can_post: bool,
     *     can_offer: bool,
     *     post_url: ?string,
     *     block_reason: ?string,
     *     post_sell_block_reason: ?string,
     * }
     */
    /**
     * @return array{show: bool, post_url: ?string}
     */
    /**
     * @return array{show: bool, post_url: ?string}
     */
    /**
     * @return list<string>
     */
    private function readyToShipClearUrlChannels(): array
    {
        return ['shopee', 'tiktok', 'tokopedia'];
    }

    /**
     * @return list<string>
     */
    private function markFinishedUrlChannels(): array
    {
        return ['shopee', 'tiktok', 'tokopedia'];
    }

    /**
     * @return array{
     *     show_request: bool,
     *     show_download: bool,
     *     show_reload: bool,
     *     request_url: string,
     *     download_url: string,
     *     reload_url: ?string,
     *     row: array{channel: string, order_ref: string, shop_ref: string}|null,
     * }
     */
    private function detailAwbViewState(string $storageChannel, string $orderRef, mixed $user, ?string $urlChannel = null): array
    {
        $urls = [
            'show_request' => false,
            'show_download' => false,
            'show_reload' => false,
            'request_url' => route('omnichannel.orders.shipping-documents.request'),
            'download_url' => route('omnichannel.orders.shipping-documents'),
            'reload_url' => null,
            'row' => null,
        ];

        if (! $user || ! Omnichannel::userCanOrders($user)) {
            return $urls;
        }

        $storageChannel = strtolower($storageChannel);
        if (! in_array($storageChannel, [
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        ], true)) {
            return $urls;
        }

        if (! Schema::hasTable('marketplace_channel_orders')) {
            return $urls;
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $storageChannel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return $urls;
        }

        $awbPrintGuard = app(MarketplaceChannelOrderAwbPrintGuard::class);
        $partition = $awbPrintGuard->partitionOrdersForAwbPrint($storageChannel, [$orderRef], $user);
        if ($partition['allowed'] === []) {
            return $urls;
        }

        $urls['row'] = [
            'channel' => $storageChannel,
            'order_ref' => $orderRef,
            'shop_ref' => (string) ($order->shop_ref ?? ''),
        ];

        if ($order->awb_printed_at === null) {
            $urls['show_request'] = true;
        }

        $downloadPartition = app(MarketplaceChannelOrderAwbDocumentState::class)
            ->partitionOrdersForAwbDownload($storageChannel, $partition['allowed']);

        if ($downloadPartition['allowed'] !== []) {
            $urls['show_download'] = true;
        }

        if (filled($order->awb_document_ready_at ?? null)) {
            $routeChannel = $urlChannel ?? $storageChannel;
            $urls['show_reload'] = true;
            $urls['reload_url'] = route('omnichannel.orders.reload-awb', [
                'channel' => $routeChannel,
                'orderRef' => $orderRef,
            ]);
        }

        return $urls;
    }

    private function readyToShipClearViewState(string $storageChannel, string $orderRef, string $urlChannel): array
    {
        $empty = ['show' => false, 'post_url' => null];

        $urlChannel = strtolower($urlChannel);
        if (! in_array($urlChannel, $this->readyToShipClearUrlChannels(), true)) {
            return $empty;
        }

        $clearService = app(OmnichannelReadyToShipClearService::class);
        if (! $clearService->columnsReady()) {
            return $empty;
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $storageChannel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null || ! $clearService->qualifiesForClear($order)) {
            return $empty;
        }

        return [
            'show' => true,
            'post_url' => route('omnichannel.orders.clear-ready-to-ship', [
                'channel' => $urlChannel,
                'orderRef' => $orderRef,
            ]),
        ];
    }

    private function awbScanSkipViewState(string $storageChannel, string $orderRef, string $urlChannel): array
    {
        $empty = ['show' => false, 'post_url' => null];

        if (! Schema::hasTable('marketplace_channel_orders')
            || strtolower($urlChannel) !== 'shopee') {
            return $empty;
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $storageChannel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return $empty;
        }

        $opsBucket = app(MarketplaceChannelOrderOpsBucket::class);
        if (! $opsBucket->qualifiesForAwaitingAwbScan($order)) {
            return $empty;
        }

        return [
            'show' => true,
            'post_url' => route('omnichannel.orders.mark-awb-ready', [
                'channel' => 'shopee',
                'orderRef' => $orderRef,
            ]),
        ];
    }

    private function flexiManualPostViewState(
        string $storageChannel,
        string $orderRef,
        string $urlChannel,
        ?\App\Models\User $viewer = null,
    ): array {
        $empty = [
            'can_offer' => false,
            'can_post' => false,
            'post_url' => null,
            'block_reason' => null,
        ];

        if (strtolower($urlChannel) !== 'shopee'
            || ! Schema::hasTable('marketplace_channel_orders')) {
            return $empty;
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $storageChannel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return $empty;
        }

        $invoicePrefix = app(ShopeeSyncInvoicePrefix::class);
        $shopId = (int) ($order->shop_ref ?? 0);
        if ($shopId <= 0 || ! $invoicePrefix->isFlexiExportShop($shopId)) {
            return $empty;
        }

        if (! Omnichannel::userCanOrders($viewer) || ! Transaction::userCanAccessType($viewer, 'sell')) {
            return $empty;
        }

        if (app(MarketplaceSellPostGuard::class)->nativeAlreadyPosted($order)) {
            return $empty;
        }

        if (! Route::has('omnichannel.orders.flexi-create-sell')) {
            return $empty;
        }

        $postUrl = route('omnichannel.orders.flexi-create-sell', ['channel' => 'shopee', 'orderRef' => $orderRef]);
        $lookup = app(ShopeeFlexiOrderLookupService::class);
        $preview = $lookup->lookup($shopId, $orderRef, loadDetail: true);

        if ($preview['can_manual_sell'] ?? false) {
            return [
                'can_offer' => true,
                'can_post' => true,
                'post_url' => $postUrl,
                'block_reason' => null,
            ];
        }

        return [
            'can_offer' => true,
            'can_post' => false,
            'post_url' => $postUrl,
            'block_reason' => filled($preview['manual_sell_block'] ?? null)
                ? (string) $preview['manual_sell_block']
                : 'SELL FLEXI ditahan — tunggu order COMPLETED dan escrow IDR tersedia di Shopee.',
        ];
    }

    private function manualSellPostViewState(
        string $storageChannel,
        string $orderRef,
        string $urlChannel,
        ?\App\Models\User $viewer = null,
    ): array {
        $empty = [
            'can_post' => false,
            'can_offer' => false,
            'post_url' => null,
            'block_reason' => null,
            'post_sell_block_reason' => null,
            'can_repair_post_sell_status' => false,
            'repair_post_sell_status_url' => null,
        ];

        if (! Schema::hasTable('marketplace_channel_orders')) {
            return $empty;
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $storageChannel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return $empty;
        }

        $eligibility = app(OmnichannelPostSellEligibility::class);
        $poster = app(OmnichannelShippedOrderPoster::class);
        $stockPresenter = app(OmnichannelOrderStockPostPresenter::class);
        $sellPostGuard = app(MarketplaceSellPostGuard::class);

        $canOffer = $stockPresenter->shouldShow($order)
            && ! $sellPostGuard->nativeAlreadyPosted($order);
        $diagnose = $poster->diagnosePrimarySkipReason($order);
        $liveBlockReason = $diagnose !== '(would post)' ? $diagnose : null;
        $canPost = $eligibility->canOfferManualPost($order) && $diagnose === '(would post)';

        $stockPanel = $stockPresenter->forOrder($order, $urlChannel, $viewer);
        $displayBlock = $stockPanel['post_sell_block_reason'] ?? $liveBlockReason;

        $columnReason = null;
        if (Schema::hasColumn('marketplace_channel_orders', 'post_sell_block_reason')) {
            $raw = trim((string) ($order->post_sell_block_reason ?? ''));
            $columnReason = $raw !== '' ? $raw : null;
        }

        $canRepair = $this->userCanRefreshPostSellStatus($viewer)
            && $this->shouldOfferRepairPostSellStatus($order, $stockPanel);

        $manualEntry = app(OmnichannelChannelOrderManualSellPrefillService::class)
            ->offerState($order, $viewer, $urlChannel, $orderRef);

        $partialReturnEntry = app(\App\Services\Marketplace\OmnichannelChannelOrderPartialReturnEntryService::class)
            ->offerState($order, $viewer, $urlChannel, $orderRef);

        $canOffer = $canOffer || $manualEntry['can_offer'] || $partialReturnEntry['can_offer'];

        return [
            'can_post' => $canPost,
            'can_offer' => $canOffer,
            'post_url' => $canPost
                ? route('omnichannel.orders.post-sell', ['channel' => strtolower($urlChannel), 'orderRef' => $orderRef])
                : null,
            'block_reason' => $displayBlock,
            'post_sell_block_reason' => $columnReason,
            'can_repair_post_sell_status' => $canRepair,
            'repair_post_sell_status_url' => $canRepair
                ? route('omnichannel.orders.refresh-post-sell-status', [
                    'channel' => strtolower($urlChannel),
                    'orderRef' => $orderRef,
                ])
                : null,
            'can_manual_sell_entry' => $manualEntry['can_offer'] && filled($manualEntry['url'] ?? null),
            'manual_sell_entry_url' => $manualEntry['url'],
            'manual_sell_entry_block' => $manualEntry['block_reason'],
            'can_partial_return_entry' => $partialReturnEntry['can_offer'] && filled($partialReturnEntry['url'] ?? null),
            'partial_return_entry_url' => $partialReturnEntry['url'],
            'partial_return_entry_block' => $partialReturnEntry['block_reason'],
        ];
    }

    private function userCanRefreshPostSellStatus(?\App\Models\User $user): bool
    {
        return Omnichannel::userCanOrders($user) || Omnichannel::userCanTools($user);
    }

    /**
     * @param  array<string, mixed>  $stockPanel
     */
    private function shouldOfferRepairPostSellStatus(MarketplaceChannelOrder $order, array $stockPanel): bool
    {
        if (Schema::hasColumn('marketplace_channel_orders', 'post_sell_kpi_error')
            && (bool) ($order->post_sell_kpi_error ?? false)) {
            return true;
        }

        $block = trim((string) ($stockPanel['post_sell_block_reason'] ?? ''));
        if ($block === '') {
            $block = trim((string) ($order->post_sell_block_reason ?? ''));
        }

        if ($block === '') {
            return false;
        }

        if (str_contains($block, 'Transaction sudah ada')
            || str_contains($block, OmnichannelPostSellEligibility::REJECT_JUBELIO_QUEUE)
            || str_contains($block, 'Jubelio queue')) {
            return true;
        }

        $invoice = app(OmnichannelPostSellEligibility::class)->resolveInvoice($order);

        return app(MarketplaceSellPostGuard::class)->findGhostJubelioSellForInvoice($invoice) !== null;
    }

    private function channelOrderLiveUpdateRoute(string $urlChannel, string $orderRef): ?string
    {
        return match ($urlChannel) {
            'shopee' => route('omnichannel.shopee.refresh', ['ordersn' => $orderRef]),
            'tiktok' => route('omnichannel.tiktok.update', ['orderRef' => $orderRef]),
            'tokopedia' => route('omnichannel.tokopedia.update', ['orderRef' => $orderRef]),
            default => null,
        };
    }

    private function redirectToOrderShow(string $urlChannel, string $orderRef): RedirectResponse
    {
        return redirect()->to(OmnichannelChannelOrderDetailUrl::pageUrlForUrlChannel($urlChannel, $orderRef));
    }

    private function resolveStorageChannel(string $channel): string
    {
        return match ($channel) {
            'tokopedia' => 'tiktok',
            default => $channel,
        };
    }

    private function marketplaceApiJsonRoute(string $urlChannel, string $orderRef): ?string
    {
        return match ($urlChannel) {
            'shopee' => route('omnichannel.shopee.api-json', ['ordersn' => $orderRef]),
            'tiktok', 'tokopedia' => route('omnichannel.tiktok.api-json', ['orderRef' => $orderRef]),
            default => null,
        };
    }

    private function shopeeShippingParameterJsonRoute(string $urlChannel, string $orderRef): ?string
    {
        if ($urlChannel !== 'shopee') {
            return null;
        }

        return route('omnichannel.shopee.shipping-parameter-json', ['ordersn' => $orderRef]);
    }

    private function shopeeOrderExistsForApiJson(string $ordersn): bool
    {
        $hasShadow = Schema::hasTable('marketplace_order_shadows')
            && MarketplaceOrderShadow::query()
                ->where('channel', MarketplaceOrderShadow::CHANNEL_SHOPEE)
                ->where('external_order_sn', $ordersn)
                ->exists();

        $hasChannelOrder = Schema::hasTable('marketplace_channel_orders')
            && MarketplaceChannelOrder::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                ->where('order_ref', $ordersn)
                ->exists();

        return $hasShadow || $hasChannelOrder;
    }

    private function tikTokOrderExistsForApiJson(string $orderRef): bool
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return false;
        }

        return MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('order_ref', $orderRef)
            ->exists();
    }

    /**
     * @param  array{ok: bool, fetched_at: string|null, source: string, body: mixed, error?: string|null}  $payload
     * @return array{ok: bool, fetched_at: string|null, source: string, body: mixed, error?: string}
     */
    private function filterApiJsonResponse(array $payload): array
    {
        $out = [
            'ok' => (bool) ($payload['ok'] ?? false),
            'fetched_at' => $payload['fetched_at'] ?? null,
            'source' => (string) ($payload['source'] ?? 'unknown'),
            'body' => $payload['body'] ?? null,
        ];

        if (filled($payload['error'] ?? null)) {
            $out['error'] = (string) $payload['error'];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function filterShippingParameterJsonResponse(array $payload): array
    {
        $out = [
            'ok' => (bool) ($payload['ok'] ?? false),
            'fetched_at' => $payload['fetched_at'] ?? null,
            'source' => (string) ($payload['source'] ?? 'get_shipping_parameter'),
            'query' => is_array($payload['query'] ?? null) ? $payload['query'] : [],
            'body' => $payload['body'] ?? null,
            'aria_ship_order_preview' => $payload['aria_ship_order_preview'] ?? null,
        ];

        if (filled($payload['error'] ?? null)) {
            $out['error'] = (string) $payload['error'];
        }

        return $out;
    }

    public function reloadStoredAwb(
        Request $request,
        string $channel,
        string $orderRef,
        ShopeeShippingDocumentService $shopeeAwb,
        TikTokShopShippingDocumentService $tiktokAwb,
        OmnichannelBulkAwbPdfDownloader $bulkAwbDownloader,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $urlChannel = strtolower(trim($channel));
        if (! in_array($urlChannel, ['shopee', 'tiktok', 'tokopedia'], true)) {
            abort(404);
        }

        $storageChannel = $this->resolveStorageChannel($urlChannel);

        try {
            $bulkAwbDownloader->refreshStoredAwbForOrder(
                $storageChannel,
                $orderRef,
                $shopeeAwb,
                $tiktokAwb,
            );
        } catch (\Throwable $e) {
            return $this->redirectToOrderShow($urlChannel, $orderRef)
                ->with('error', $e->getMessage());
        }

        return $this->redirectToOrderShow($urlChannel, $orderRef)
            ->with('success', 'AWB disimpan ulang dari marketplace. Gunakan Unduh AWB untuk membuka PDF.');
    }

    public function requestShippingDocuments(
        Request $request,
        ShopeeShippingDocumentService $shopeeAwb,
        TikTokShopShippingDocumentService $tiktokAwb,
        MarketplaceChannelOrderAwbPrintGuard $awbPrintGuard,
        MarketplaceChannelOrderAwbDocumentState $awbDocumentState,
        MarketplaceChannelOrderAwbErrorState $awbErrorState,
        OmnichannelTikTokAwbStaleHeal $tikTokAwbStaleHeal,
        ShopeeFlexiAwbStagingMoveCoordinator $flexiAwbStagingMove,
        MarketplaceChannelOrderAwbCourierPartition $awbCourierPartition,
        OmnichannelBulkAwbPdfDownloader $bulkAwbDownloader,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $parsed = $this->parseBulkAwbSelection($request, $shopeeAwb, $tiktokAwb);
        if ($parsed instanceof RedirectResponse) {
            return $parsed;
        }

        $shopee = $parsed['shopee'];
        $tiktok = $parsed['tiktok'];
        $skippedUnsupported = (int) ($parsed['skipped_unsupported'] ?? 0);

        $shopeeChannel = MarketplaceWebhookRecorder::CHANNEL_SHOPEE;
        $tiktokChannel = MarketplaceWebhookRecorder::CHANNEL_TIKTOK;

        $shopeePartition = $awbPrintGuard->partitionOrdersForAwbPrint($shopeeChannel, $shopee['order_refs'], $request->user());
        $shopeeFiltered = $this->filterByShopOrderRefs($shopee['by_shop'], $shopeePartition['allowed']);

        $tiktokPartition = $awbPrintGuard->partitionOrdersForAwbPrint($tiktokChannel, $tiktok['order_refs'], $request->user());
        $tiktokFiltered = $this->filterByCipherOrderRefs($tiktok['by_cipher'], $tiktokPartition['allowed']);

        if ($shopeeFiltered['order_refs'] === [] && $tiktokFiltered['order_refs'] === []) {
            return redirect()->back()->with(
                'error',
                'Tidak ada order yang bisa diminta AWB-nya (mungkin sudah dicetak atau channel tidak didukung).',
            );
        }

        $lastError = null;
        $shopeePrepared = [];
        $tiktokPrepared = [];
        $maxRequestSeconds = max(10, (int) config('marketplace.awb_prepare.max_request_seconds', 28));
        $prepareWallClockDeadline = microtime(true) + (float) $maxRequestSeconds;

        foreach ($shopeeFiltered['by_shop'] as $shopId => $orderSns) {
            $courierBatches = $awbCourierPartition->partitionOrderRefs(
                $shopeeChannel,
                array_values(array_unique($orderSns)),
            );
            foreach ($courierBatches as $batchRefs) {
                if ($batchRefs === []) {
                    continue;
                }
                $outcome = $this->prepareAwbBatchWithPerOrderFallback(
                    $shopeeChannel,
                    $batchRefs,
                    function (array $refs) use ($awbDocumentState, $shopeeAwb, $shopId, $shopeeChannel, $prepareWallClockDeadline): void {
                        $shopeeAwb->prepareShippingDocumentsForShop((int) $shopId, $refs, $prepareWallClockDeadline);
                        $awbDocumentState->markDocumentReady($shopeeChannel, $refs);
                    },
                    function (array $refs) use ($awbDocumentState, $shopeeChannel): void {
                        $awbDocumentState->clearDocumentRequested($shopeeChannel, $refs);
                    },
                );
                array_push($shopeePrepared, ...$outcome['prepared']);
                if ($outcome['error'] !== null) {
                    $lastError = $outcome['error'];
                }
                $this->recordAwbPrepareOutcomes($awbErrorState, $shopeeChannel, $outcome);

                foreach ($outcome['prepared'] as $preparedRef) {
                    $flexiMoveError = $flexiAwbStagingMove->afterAwbPrepareSucceeded((int) $shopId, (string) $preparedRef);
                    if ($flexiMoveError !== null) {
                        $this->addWarningFlash('FLEXI MOVE '.$preparedRef.': '.$flexiMoveError);
                    }
                }

                if ($outcome['prepared'] !== []) {
                    $bulkAwbDownloader->prefetchShopeeStorageAfterPrepare(
                        $shopeeAwb,
                        (int) $shopId,
                        $outcome['prepared'],
                        $prepareWallClockDeadline,
                    );
                }
            }
        }

        foreach ($tiktokFiltered['by_cipher'] as $shopCipher => $orderIds) {
            $courierBatches = $awbCourierPartition->partitionOrderRefs(
                $tiktokChannel,
                array_values(array_unique($orderIds)),
            );
            foreach ($courierBatches as $batchRefs) {
                if ($batchRefs === []) {
                    continue;
                }

                foreach ($batchRefs as $orderRef) {
                    $tikTokRow = MarketplaceChannelOrder::query()
                        ->where('channel', $tiktokChannel)
                        ->where('order_ref', $orderRef)
                        ->first();
                    if ($tikTokRow !== null
                        && filled($tikTokRow->awb_document_requested_at ?? null)
                        && blank($tikTokRow->awb_document_ready_at ?? null)) {
                        $tikTokAwbStaleHeal->healOrder($tikTokRow);
                    }
                }

                $outcome = $this->prepareAwbBatchWithPerOrderFallback(
                    $tiktokChannel,
                    $batchRefs,
                    function (array $refs) use ($awbDocumentState, $tiktokAwb, $shopCipher, $tiktokChannel, $prepareWallClockDeadline): void {
                        $tiktokAwb->prepareShippingDocumentsForShop((string) $shopCipher, $refs, $prepareWallClockDeadline);
                        $awbDocumentState->markDocumentReady($tiktokChannel, $refs);
                    },
                    function (array $refs) use ($awbDocumentState, $tiktokChannel): void {
                        $awbDocumentState->clearDocumentRequested($tiktokChannel, $refs);
                    },
                );
                array_push($tiktokPrepared, ...$outcome['prepared']);
                if ($outcome['error'] !== null) {
                    $lastError = $outcome['error'];
                }
                $this->recordAwbPrepareOutcomes($awbErrorState, $tiktokChannel, $outcome);

                if ($outcome['prepared'] !== []) {
                    $bulkAwbDownloader->prefetchTikTokStorageAfterPrepare(
                        $tiktokAwb,
                        (string) $shopCipher,
                        $outcome['prepared'],
                        $prepareWallClockDeadline,
                    );
                }
            }
        }

        $shopeePrepared = array_values(array_unique($shopeePrepared));
        $tiktokPrepared = array_values(array_unique($tiktokPrepared));

        if ($shopeePrepared === [] && $tiktokPrepared === []) {
            return redirect()->back()->with(
                'error',
                $lastError !== null ? $lastError->getMessage() : 'Tidak ada order yang bisa diminta AWB-nya.',
            );
        }

        if ($lastError !== null) {
            $this->addWarningFlash($lastError->getMessage());
        }

        $notStored = [
            ...$bulkAwbDownloader->refsWithoutStoredAwb($shopeeChannel, $shopeePrepared),
            ...$bulkAwbDownloader->refsWithoutStoredAwb($tiktokChannel, $tiktokPrepared),
        ];
        if ($notStored !== []) {
            session()->flash(
                'error',
                'AWB sudah siap di marketplace tetapi belum tersimpan untuk '.implode(', ', $notStored)
                .' — klik Minta AWB lagi untuk order tersebut.',
            );
            $shopeePrepared = array_values(array_diff($shopeePrepared, $notStored));
            $tiktokPrepared = array_values(array_diff($tiktokPrepared, $notStored));
        }

        $parts = [];
        if ($shopeePrepared !== []) {
            $parts[] = count($shopeePrepared).' order Shopee';
        }
        if ($tiktokPrepared !== []) {
            $parts[] = count($tiktokPrepared).' order TikTok/Tokopedia';
        }

        if ($shopeePartition['blocked'] !== []) {
            $this->addWarningFlash(count($shopeePartition['blocked']).' order Shopee dilewati (sudah dicetak).');
        }
        if ($tiktokPartition['blocked'] !== []) {
            $this->addWarningFlash(count($tiktokPartition['blocked']).' order TikTok/Tokopedia dilewati (sudah dicetak).');
        }
        if ($skippedUnsupported > 0) {
            $this->addWarningFlash("{$skippedUnsupported} baris channel lain dilewati.");
        }

        if ($parts === []) {
            return redirect()->back();
        }

        return redirect()->back()->with('success', implode(', ', $parts).': AWB siap diunduh.');
    }

    public function downloadShippingDocuments(
        Request $request,
        ShopeeShippingDocumentService $shopeeAwb,
        TikTokShopShippingDocumentService $tiktokAwb,
        MarketplaceChannelOrderAwbPromoter $awbStatusPromoter,
        MarketplaceChannelOrderAwbPrintGuard $awbPrintGuard,
        MarketplaceChannelOrderAwbDocumentState $awbDocumentState,
        MarketplaceChannelOrderAwbErrorState $awbErrorState,
        OmnichannelBulkAwbPdfDownloader $bulkAwbDownloader,
    ): StreamedResponse|RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $parsed = $this->parseBulkAwbSelection($request, $shopeeAwb, $tiktokAwb);
        if ($parsed instanceof RedirectResponse) {
            return $parsed;
        }

        $shopee = $parsed['shopee'];
        $tiktok = $parsed['tiktok'];
        $skippedUnsupported = (int) ($parsed['skipped_unsupported'] ?? 0);

        $shopeeChannel = MarketplaceWebhookRecorder::CHANNEL_SHOPEE;
        $tiktokChannel = MarketplaceWebhookRecorder::CHANNEL_TIKTOK;

        $allowedShopee = $this->filterAwbDownloadChannel(
            $shopeeChannel,
            $shopee,
            $awbPrintGuard,
            $awbDocumentState,
            $request,
        );
        if ($allowedShopee instanceof RedirectResponse) {
            return $allowedShopee;
        }

        $allowedTiktok = $this->filterAwbDownloadChannel(
            $tiktokChannel,
            $tiktok,
            $awbPrintGuard,
            $awbDocumentState,
            $request,
        );
        if ($allowedTiktok instanceof RedirectResponse) {
            return $allowedTiktok;
        }

        $warnings = [...$allowedShopee['warnings'], ...$allowedTiktok['warnings']];
        if ($parsed['skipped_unmapped_shop'] !== []) {
            $warnings[] = count($parsed['skipped_unmapped_shop']).' order dilewati karena shop tidak dikenali: '
                .implode(', ', $parsed['skipped_unmapped_shop']);
        }
        if ($skippedUnsupported > 0) {
            $warnings[] = "{$skippedUnsupported} baris channel lain dilewati.";
        }
        if ($warnings !== []) {
            session()->flash('warning', implode(' ', $warnings));
        }

        $notReady = [...$allowedShopee['not_ready'], ...$allowedTiktok['not_ready']];
        if ($notReady !== []) {
            return redirect()->back()->with(
                'error',
                'AWB belum tersimpan untuk '.implode(', ', $notReady).' — gunakan Minta AWB terlebih dahulu.',
            );
        }

        if ($allowedShopee['order_refs'] === [] && $allowedTiktok['order_refs'] === []) {
            $shopeePrintPartition = $awbPrintGuard->partitionOrdersForAwbPrint(
                $shopeeChannel,
                $shopee['order_refs'],
                $request->user(),
            );
            if ($shopee['order_refs'] !== [] && $shopeePrintPartition['allowed'] === [] && $shopeePrintPartition['blocked'] !== []) {
                return redirect()->back()->with(
                    'error',
                    'AWB sudah pernah dicetak untuk order Shopee: '.implode(', ', $shopeePrintPartition['blocked'])
                    .'. Minta izin cetak ulang ke admin.',
                );
            }

            $tiktokPrintPartition = $awbPrintGuard->partitionOrdersForAwbPrint(
                $tiktokChannel,
                $tiktok['order_refs'],
                $request->user(),
            );
            if ($tiktok['order_refs'] !== [] && $tiktokPrintPartition['allowed'] === [] && $tiktokPrintPartition['blocked'] !== []) {
                return redirect()->back()->with(
                    'error',
                    'AWB sudah pernah dicetak untuk order TikTok/Tokopedia: '.implode(', ', $tiktokPrintPartition['blocked'])
                    .'. Minta izin cetak ulang ke admin.',
                );
            }

            return redirect()->back()->with('error', 'Tidak ada order yang valid untuk diunduh AWB-nya.');
        }

        try {
            $orderedUnduhRows = $this->buildOrderedUnduhRows(
                $request,
                $shopeeChannel,
                $tiktokChannel,
                $allowedShopee['order_refs'],
                $allowedTiktok['order_refs'],
            );
            $unduh = $bulkAwbDownloader->mergedStoredPdfsForUnduh($orderedUnduhRows);
        } catch (OmnichannelAwbUnduhException $e) {
            $message = $e->getMessage();
            foreach ($e->rows as $row) {
                $awbErrorState->persistFailure($row['storage_channel'], $row['order_ref'], $message);
            }

            return redirect()->back()->with('error', $message);
        }

        $awbErrorState->clearForSuccessfulAwb($shopeeChannel, $allowedShopee['order_refs']);
        $awbErrorState->clearForSuccessfulAwb($tiktokChannel, $allowedTiktok['order_refs']);

        $printerUserId = (int) $request->user()->id;
        if ($allowedShopee['order_refs'] !== []) {
            $awbStatusPromoter->promoteShopeeOrdersAfterAwb($allowedShopee['order_refs']);
            $awbPrintGuard->recordSuccessfulPrints($shopeeChannel, $allowedShopee['order_refs'], $request->user());
        }
        if ($allowedTiktok['order_refs'] !== []) {
            $awbStatusPromoter->promoteTikTokOrdersAfterAwb($allowedTiktok['order_refs']);
            $awbPrintGuard->recordSuccessfulPrints($tiktokChannel, $allowedTiktok['order_refs'], $request->user());
        }

        $awbStatusPromoter->ensureJubelioQueueAfterAwb(
            $allowedShopee['by_shop'],
            $allowedTiktok['by_cipher'],
            $printerUserId,
        );

        if (count($orderedUnduhRows) === 1) {
            return $this->streamSingleAwbPdfDownload(
                (string) $unduh['merged'],
                'omnichannel-awb-'.$this->safeAwbFilename($orderedUnduhRows[0]['order_ref']).'.pdf',
            );
        }

        $files = [];
        if ($unduh['merged'] !== null) {
            $files['omnichannel-awb-'.now()->format('Y-m-d-His').'.pdf'] = $unduh['merged'];
        }
        if ($unduh['separate'] !== []) {
            foreach ($unduh['separate'] as $label) {
                $files['terpisah-'.$this->safeAwbFilename(implode('_', array_slice($label['order_refs'], 0, 5))).'.pdf'] = $label['pdf'];
            }
            $separateRefs = implode(', ', array_merge(...array_column($unduh['separate'], 'order_refs')));
            $warnings[] = $unduh['library_missing']
                ? 'Label belum bisa digabung karena library PDF (setasign/fpdi) belum terpasang di server — minta admin menjalankan composer install. PDF terpisah ada di dalam ZIP: '.$separateRefs.'.'
                : 'Label berikut tidak bisa digabung dan ada sebagai PDF terpisah di dalam ZIP: '.$separateRefs.'.';
            session()->flash('warning', implode(' ', $warnings));
        }

        return $this->streamAwbZip($files);
    }

    /**
     * @param  list<string>  $batchRefs
     * @param  callable(list<string>): void  $prepare
     * @param  callable(list<string>): void  $clearRequested
     * @return array{prepared: list<string>, failed: list<string>, error: \Throwable|null}
     */
    private function prepareAwbBatchWithPerOrderFallback(
        string $channel,
        array $batchRefs,
        callable $prepare,
        callable $clearRequested,
    ): array {
        unset($channel);

        try {
            $prepare($batchRefs);

            return ['prepared' => $batchRefs, 'failed' => [], 'error' => null];
        } catch (\Throwable $e) {
            $clearRequested($batchRefs);
            if (count($batchRefs) <= 1) {
                return ['prepared' => [], 'failed' => $batchRefs, 'error' => $e];
            }

            $prepared = [];
            $lastError = $e;
            foreach ($batchRefs as $ref) {
                try {
                    $prepare([$ref]);
                    $prepared[] = $ref;
                } catch (\Throwable $inner) {
                    $clearRequested([$ref]);
                    $lastError = $inner;
                }
            }

            $failed = array_values(array_diff($batchRefs, $prepared));

            if ($prepared === []) {
                return ['prepared' => [], 'failed' => $failed, 'error' => $lastError];
            }

            $partialFailure = count($prepared) < count($batchRefs);

            return [
                'prepared' => $prepared,
                'failed' => $failed,
                'error' => $partialFailure ? $lastError : null,
            ];
        }
    }

    /**
     * @param  array{prepared: list<string>, failed: list<string>, error: \Throwable|null}  $outcome
     */
    private function recordAwbPrepareOutcomes(
        MarketplaceChannelOrderAwbErrorState $awbErrorState,
        string $channel,
        array $outcome,
    ): void {
        $awbErrorState->clearForSuccessfulAwb($channel, $outcome['prepared'] ?? []);
        $failed = $outcome['failed'] ?? [];
        if ($failed === []) {
            return;
        }

        $message = $outcome['error'] instanceof \Throwable
            ? $outcome['error']->getMessage()
            : 'Gagal menyiapkan AWB.';
        $awbErrorState->persistFailures($channel, $failed, $message);
    }

    /**
     * @param  array{by_shop?: array<int, list<string>>, by_cipher?: array<string, list<string>>, order_refs: list<string>}  $channelSelection
     * @return array{by_shop: array<int, list<string>>, by_cipher: array<string, list<string>>, order_refs: list<string>, not_ready: list<string>, warnings: list<string>}|RedirectResponse
     */
    private function filterAwbDownloadChannel(
        string $channel,
        array $channelSelection,
        MarketplaceChannelOrderAwbPrintGuard $awbPrintGuard,
        MarketplaceChannelOrderAwbDocumentState $awbDocumentState,
        Request $request,
    ): array|RedirectResponse {
        $orderRefs = $channelSelection['order_refs'] ?? [];
        if ($orderRefs === []) {
            return [
                'by_shop' => [],
                'by_cipher' => [],
                'order_refs' => [],
                'not_ready' => [],
                'warnings' => [],
            ];
        }

        $partition = $awbPrintGuard->partitionOrdersForAwbPrint($channel, $orderRefs, $request->user());

        $warnings = [];
        if ($partition['blocked'] !== []) {
            $label = $channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE ? 'Shopee' : 'TikTok/Tokopedia';
            $warnings[] = count($partition['blocked'])." order {$label} dilewati karena AWB sudah pernah dicetak: "
                .implode(', ', $partition['blocked']).'.';
        }

        $readyPartition = $awbDocumentState->partitionOrdersForAwbDownload($channel, $partition['allowed']);

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $filtered = $this->filterByShopOrderRefs($channelSelection['by_shop'] ?? [], $readyPartition['allowed']);

            return [
                'by_shop' => $filtered['by_shop'],
                'by_cipher' => [],
                'order_refs' => $filtered['order_refs'],
                'not_ready' => $readyPartition['blocked'],
                'warnings' => $warnings,
            ];
        }

        $filtered = $this->filterByCipherOrderRefs($channelSelection['by_cipher'] ?? [], $readyPartition['allowed']);

        return [
            'by_shop' => [],
            'by_cipher' => $filtered['by_cipher'],
            'order_refs' => $filtered['order_refs'],
            'not_ready' => $readyPartition['blocked'],
            'warnings' => $warnings,
        ];
    }

    /**
     * @return array{
     *     shopee: array{by_shop: array<int, list<string>>, order_refs: list<string>},
     *     tiktok: array{by_cipher: array<string, list<string>>, order_refs: list<string>},
     *     skipped_unsupported: int,
     *     skipped_unmapped_shop: list<string>,
     * }|RedirectResponse
     */
    private function parseBulkAwbSelection(
        Request $request,
        ShopeeShippingDocumentService $shopeeAwb,
        TikTokShopShippingDocumentService $tiktokAwb,
    ): array|RedirectResponse {
        $validated = $request->validate([
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.channel' => ['required', 'string', 'max:32'],
            'rows.*.order_ref' => ['required', 'string', 'max:64'],
            'rows.*.shop_ref' => ['nullable', 'string', 'max:64'],
        ]);

        $skippedUnsupported = 0;
        $skippedUnmappedShop = [];
        $byShop = [];
        $byCipher = [];
        $shopeeOrderRefs = [];
        $tiktokOrderRefs = [];

        foreach ($validated['rows'] as $row) {
            $channel = strtolower(trim((string) $row['channel']));
            $orderRef = trim((string) $row['order_ref']);
            $shopRefLabel = trim((string) ($row['shop_ref'] ?? ''));
            if ($orderRef === '') {
                continue;
            }

            if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
                $shopId = $shopeeAwb->resolveShopId($row['shop_ref'] ?? null);
                if ($shopId === null) {
                    $skippedUnmappedShop[] = "Shopee {$orderRef} (shop_ref «{$shopRefLabel}»)";

                    continue;
                }

                $byShop[$shopId][] = $orderRef;
                $shopeeOrderRefs[] = $orderRef;

                continue;
            }

            if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK || $channel === 'tokopedia') {
                $shopCipher = $tiktokAwb->resolveShopCipher($row['shop_ref'] ?? null);
                if ($shopCipher === null) {
                    $label = $channel === 'tokopedia' ? 'Tokopedia' : 'TikTok';
                    $skippedUnmappedShop[] = "{$label} {$orderRef} (shop_ref «{$shopRefLabel}»)";

                    continue;
                }

                $byCipher[$shopCipher][] = $orderRef;
                $tiktokOrderRefs[] = $orderRef;

                continue;
            }

            $skippedUnsupported++;
        }

        if ($skippedUnmappedShop !== []) {
            session()->flash(
                'warning',
                count($skippedUnmappedShop).' order dilewati karena shop tidak dikenali: '
                .implode(', ', $skippedUnmappedShop),
            );
        }

        if ($byShop === [] && $byCipher === []) {
            $message = match (true) {
                $skippedUnmappedShop !== [] => 'Tidak ada order yang valid untuk AWB — periksa OAuth / mapping shop.',
                $skippedUnsupported > 0 => 'Cetak AWB mendukung Shopee dan TikTok/Tokopedia — baris lain dilewati.',
                default => 'Tidak ada baris Shopee atau TikTok yang valid dipilih.',
            };

            return redirect()->back()->with('error', $message);
        }

        return [
            'shopee' => [
                'by_shop' => $byShop,
                'order_refs' => array_values(array_unique($shopeeOrderRefs)),
            ],
            'tiktok' => [
                'by_cipher' => $byCipher,
                'order_refs' => array_values(array_unique($tiktokOrderRefs)),
            ],
            'skipped_unsupported' => $skippedUnsupported,
            'skipped_unmapped_shop' => $skippedUnmappedShop,
        ];
    }

    /**
     * @param  array<string, list<string>>  $byCipher
     * @param  list<string>  $allowedOrderRefs
     * @return array{by_cipher: array<string, list<string>>, order_refs: list<string>}
     */
    private function filterByCipherOrderRefs(array $byCipher, array $allowedOrderRefs): array
    {
        $allowedSet = array_fill_keys($allowedOrderRefs, true);
        foreach ($byCipher as $cipher => $orderIds) {
            $byCipher[$cipher] = array_values(array_filter(
                $orderIds,
                static fn ($id) => isset($allowedSet[$id]),
            ));
            if ($byCipher[$cipher] === []) {
                unset($byCipher[$cipher]);
            }
        }

        $remainingRefs = [];
        foreach ($byCipher as $orderIds) {
            foreach ($orderIds as $id) {
                $remainingRefs[] = $id;
            }
        }

        return [
            'by_cipher' => $byCipher,
            'order_refs' => array_values(array_unique($remainingRefs)),
        ];
    }

    /**
     * @param  array<int, list<string>>  $byShop
     * @param  list<string>  $allowedOrderRefs
     * @return array{by_shop: array<int, list<string>>, order_refs: list<string>}
     */
    private function filterByShopOrderRefs(array $byShop, array $allowedOrderRefs): array
    {
        $allowedSet = array_fill_keys($allowedOrderRefs, true);
        foreach ($byShop as $shopId => $orderSns) {
            $byShop[$shopId] = array_values(array_filter(
                $orderSns,
                static fn ($sn) => isset($allowedSet[$sn]),
            ));
            if ($byShop[$shopId] === []) {
                unset($byShop[$shopId]);
            }
        }

        $remainingRefs = [];
        foreach ($byShop as $orderSns) {
            foreach ($orderSns as $sn) {
                $remainingRefs[] = $sn;
            }
        }

        return [
            'by_shop' => $byShop,
            'order_refs' => array_values(array_unique($remainingRefs)),
        ];
    }

    /**
     * @param  list<string>  $allowedShopeeRefs
     * @param  list<string>  $allowedTiktokRefs
     * @return list<array{storage_channel: string, order_ref: string}>
     */
    private function buildOrderedUnduhRows(
        Request $request,
        string $shopeeChannel,
        string $tiktokChannel,
        array $allowedShopeeRefs,
        array $allowedTiktokRefs,
    ): array {
        $shopeeAllowed = array_fill_keys($allowedShopeeRefs, true);
        $tiktokAllowed = array_fill_keys($allowedTiktokRefs, true);
        $ordered = [];

        foreach ($request->input('rows', []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $channel = strtolower(trim((string) ($row['channel'] ?? '')));
            $orderRef = trim((string) ($row['order_ref'] ?? ''));
            if ($orderRef === '') {
                continue;
            }

            if ($channel === $shopeeChannel && isset($shopeeAllowed[$orderRef])) {
                $ordered[$channel.':'.$orderRef] = [
                    'storage_channel' => $shopeeChannel,
                    'order_ref' => $orderRef,
                ];

                continue;
            }

            if ($channel === 'tokopedia') {
                $channel = $tiktokChannel;
            }

            if ($channel === $tiktokChannel && isset($tiktokAllowed[$orderRef])) {
                $ordered[$channel.':'.$orderRef] = [
                    'storage_channel' => $tiktokChannel,
                    'order_ref' => $orderRef,
                ];
            }
        }

        return array_values($ordered);
    }

    private function streamSingleAwbPdfDownload(string $pdfBinary, string $filename): StreamedResponse
    {
        return response()->streamDownload(
            static function () use ($pdfBinary) {
                echo $pdfBinary;
            },
            $filename,
            ['Content-Type' => 'application/pdf'],
        );
    }

    private function safeAwbFilename(string $orderRef): string
    {
        return preg_replace('/[^a-zA-Z0-9_-]+/', '_', $orderRef) ?: 'awb';
    }

    /**
     * @param  array<string, string>  $files
     */
    private function streamAwbZip(array $files): StreamedResponse
    {
        return response()->streamDownload(
            function () use ($files) {
                $tmp = tempnam(sys_get_temp_dir(), 'awb-zip-');
                if ($tmp === false) {
                    throw new \RuntimeException('Gagal membuat file sementara.');
                }

                $zip = new ZipArchive;
                if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
                    @unlink($tmp);

                    throw new \RuntimeException('Gagal membuka arsip ZIP.');
                }

                foreach ($files as $name => $contents) {
                    $zip->addFromString($name, $contents);
                }
                $zip->close();

                readfile($tmp);
                @unlink($tmp);
            },
            'omnichannel-awb-'.now()->format('Y-m-d-His').'.zip',
            ['Content-Type' => 'application/zip'],
        );
    }
}
