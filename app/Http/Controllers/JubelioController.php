<?php

namespace App\Http\Controllers;

use App\Actions\Jubelio\AdjustStock;
use App\Actions\Jubelio\ProcessJubelioOrder;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubelio;
use App\Models\Jubelioorder;
use App\Models\Omnichannel;
use App\Models\Jubelioreturn;
use App\Models\Jubeliosync;
use App\Models\Transaction;
use App\Services\Jubelio\JubelioAdjustmentHint;
use App\Services\Jubelio\JubelioOrderIndexService;
use App\Services\Jubelio\JubelioOrdersExportService;
use App\Services\Jubelio\JubelioOrderSyncStatus;
use App\Services\Jubelio\JubelioOrderShowPresenter;
use App\Services\Jubelio\JubelioOrderQueueEligibility;
use App\Services\Jubelio\JubelioOrderReadyToShip;
use App\Services\Jubelio\JubelioSellInvoiceGuard;
use App\Services\Jubelio\JubelioOrderWarehouseResolver;
use App\Services\Jubelio\JubelioTransactionSyncPresenter;
use App\Services\JubelioGetOrdersService;
use App\Services\JubelioService;
use App\Services\JubelioStockCheckService;
use App\Services\Marketplace\MarketplaceSellPostGuard;
use App\Services\Marketplace\OmnichannelJubelioCutoverGate;
use App\Services\WarehouseJubelioStockService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class JubelioController extends Controller
{
    public function cekOrder(Request $request, JubelioGetOrdersService $getOrdersService): View
    {
        Gate::authorize(Jubelio::getPermissions()['view']);

        $orderId = trim((string) $request->query('order_id', old('order_id', '')));
        $lookup = null;
        $lookupError = null;

        if ($orderId !== '') {
            $apiData = $getOrdersService->lookupOrder($orderId);
            if ($apiData) {
                $lookup = [
                    'api' => $apiData,
                    'inspection' => $getOrdersService->inspectApiOrder($apiData),
                ];
            } else {
                $lookupError = 'Order tidak ditemukan di Jubelio API.';
            }
        }

        return view('jubelio.cek.index', [
            'orderId' => $orderId,
            'lookup' => $lookup,
            'lookupError' => $lookupError,
            'flash' => ['success' => session('success'), 'error' => session('error')],
        ]);
    }

    public function queueCekOrder(Request $request, JubelioGetOrdersService $getOrdersService): RedirectResponse
    {
        Gate::authorize(Jubelio::getPermissions()['view']);

        $validated = $request->validate([
            'order_id' => ['required', 'string', 'max:255'],
        ]);

        $apiData = $getOrdersService->lookupOrder($validated['order_id']);
        if (! $apiData) {
            return redirect()
                ->route('jubelio.order.cek', ['order_id' => $validated['order_id']])
                ->with('error', 'Order tidak ditemukan di Jubelio API.');
        }

        $result = $getOrdersService->queueApiOrder($apiData);

        return redirect()
            ->route('jubelio.order.cek', ['order_id' => $validated['order_id']])
            ->with($result['success'] ? 'success' : 'error', $result['message']);
    }

    public function cekStock(Request $request, JubelioService $jubelioService, JubelioStockCheckService $stockCheckService): View
    {
        Gate::authorize(Jubelio::getPermissions()['view']);

        $itemId = trim((string) $request->query('item_id', old('item_id', '')));
        $payload = null;
        $lookupError = null;
        $ariaItem = null;
        $locationInterpretation = [];

        if ($itemId !== '') {
            $jubelioItemId = (int) $itemId;
            if ($jubelioItemId <= 0) {
                $lookupError = 'Jubelio item ID harus angka positif.';
            } else {
                $response = $jubelioService->fetchItemsAllStocks([$jubelioItemId]);
                if ($response === null) {
                    $lookupError = 'Gagal memanggil Jubelio API inventory/items/all-stocks.';
                } elseif (($response['data'] ?? []) === []) {
                    $lookupError = 'Item tidak ditemukan di Jubelio all-stocks.';
                } else {
                    $payload = $response;
                    $ariaItem = Item::query()->where('jubelio_item_id', $jubelioItemId)->first();

                    foreach ($response['data'][0]['location_stocks'] ?? [] as $locationStock) {
                        $quantities = $stockCheckService->resolveLocationQuantities($locationStock);
                        $locationInterpretation[] = [
                            'location_id' => (int) ($locationStock['location_id'] ?? 0),
                            'on_hand' => $quantities['on_hand'],
                            'on_order' => $quantities['on_order'],
                            'reserved' => $quantities['reserved'],
                            'available' => $quantities['available'],
                            'parity_for_aria' => $quantities['comparable'],
                        ];
                    }
                }
            }
        }

        return view('jubelio.stock-cek.index', [
            'itemId' => $itemId,
            'payload' => $payload,
            'lookupError' => $lookupError,
            'ariaItem' => $ariaItem,
            'locationInterpretation' => $locationInterpretation,
        ]);
    }

    public function index(Request $request, JubelioOrderIndexService $indexService): View
    {
        Gate::authorize(Jubelio::getPermissions()['view']);

        $resolver = app(JubelioOrderWarehouseResolver::class);
        $mappedWarehouses = $resolver->mappedWarehousesForFilter();
        $perPage = $indexService->resolvePerPage($request);

        $attentionErrorTypes = implode(',', JubelioOrderSyncStatus::ATTENTION_ERROR_TYPES);
        $readyStatus = JubelioOrderReadyToShip::STATUS;
        $stats = Jubelioorder::selectRaw(
            "COUNT(CASE WHEN status=0 AND NOT (type='SELL' AND UPPER(TRIM(order_status)) = '{$readyStatus}') THEN 1 END) as pending,"
            ." COUNT(CASE WHEN type='SELL' AND UPPER(TRIM(order_status)) = '{$readyStatus}' THEN 1 END) as ready_to_ship,"
            ." COUNT(CASE WHEN status=2 AND error_type=10 THEN 1 END) as success,"
            ." COUNT(CASE WHEN status=2 AND error_type=2 THEN 1 END) as warning,"
            ." COUNT(CASE WHEN status=1 AND error_type IN ({$attentionErrorTypes}) THEN 1 END) as error,"
            .' COUNT(*) as total'
        )->first();
        $orders = $indexService->buildIndexQuery($request)->paginate($perPage)->withQueryString();

        $refreshedOrderId = (int) session('jubelio_refreshed_order_id', 0);
        $refreshedSummary = session('jubelio_refreshed_summary');
        $indexService->decorateOrdersForIndex(
            $orders,
            $refreshedOrderId > 0 ? $refreshedOrderId : null,
            is_array($refreshedSummary) ? $refreshedSummary : null,
        );

        return view('jubelio.index', [
            'canDelete' => auth()->user()?->can(Jubelio::getPermissions()['delete']) ?? false,
            'orders' => $orders,
            'perPage' => $perPage,
            'stats' => [
                'pending' => (int) $stats->pending,
                'ready_to_ship' => (int) $stats->ready_to_ship,
                'success' => (int) $stats->success,
                'warning' => (int) $stats->warning,
                'error' => (int) $stats->error,
                'total' => (int) $stats->total,
            ],
            'mappedWarehouses' => $mappedWarehouses,
            'filters' => $request->only(['status', 'invoice', 'warehouse_id', 'per_page']),
            'flash' => ['success' => session('success'), 'error' => session('error') ?? session('errorMessage')],
        ]);
    }

    public function export(Request $request, JubelioOrderIndexService $indexService, JubelioOrdersExportService $exportService)
    {
        Gate::authorize(Jubelio::getPermissions()['view']);

        $orders = $indexService->buildIndexQuery($request)->get();
        $refreshedOrderId = (int) session('jubelio_refreshed_order_id', 0);
        $refreshedSummary = session('jubelio_refreshed_summary');
        $indexService->decorateOrdersForIndex(
            $orders,
            $refreshedOrderId > 0 ? $refreshedOrderId : null,
            is_array($refreshedSummary) ? $refreshedSummary : null,
        );

        return $exportService->download($orders);
    }

    public function show(
        Jubelioorder $jubelio,
        JubelioOrderShowPresenter $presenter,
        MarketplaceSellPostGuard $sellPostGuard,
        OmnichannelJubelioCutoverGate $cutoverGate,
    ): View {
        Gate::authorize(Jubelio::getPermissions()['view']);

        $order = $jubelio->load(['user', 'trx', 'scanner']);
        $presented = $presenter->present($order);

        return view('jubelio.show', [
            'order' => $order,
            'summary' => $order->payloadSummary(),
            'items' => $presented['items'],
            'parties' => $presented['parties'],
            'transactionsUrl' => $order->transactionsSearchUrl(),
            'canDelete' => auth()->user()?->can(Jubelio::getPermissions()['delete']) ?? false,
            'queueMaintainer' => $this->queueMaintainerContext($order, $sellPostGuard, $cutoverGate),
            'flash' => ['success' => session('success'), 'error' => session('error')],
        ]);
    }

    public function handOffToNativeOmnichannel(
        Jubelioorder $jubelio,
        MarketplaceSellPostGuard $sellPostGuard,
        OmnichannelJubelioCutoverGate $cutoverGate,
    ): RedirectResponse {
        $this->authorizeQueueMaintainerTools();

        $order = $jubelio;
        $invoice = trim((string) $order->invoice);
        $context = $this->queueMaintainerContext($order, $sellPostGuard, $cutoverGate);

        if (! ($context['can_hand_off_native'] ?? false)) {
            return back()->with('error', 'Hand-off ke native omnichannel tidak tersedia untuk baris antrian ini.');
        }

        $sellPostGuard->finishJubelioSellDeferredToOmnichannel(
            $order,
            (int) $order->run_count + 1,
            auth()->id(),
        );

        return back()->with(
            'success',
            'Antrian Jubelio diselesaikan untuk posting native omnichannel (tanpa transaksi Jubelio). Invoice: '.$invoice,
        );
    }

    public function updateQueueMaintainer(Request $request, Jubelioorder $jubelio): RedirectResponse
    {
        $this->authorizeQueueMaintainerTools();

        $validated = $request->validate([
            'status' => ['required', 'integer', 'in:0,1,2'],
            'error_type' => ['required', 'integer', 'min:0', 'max:99'],
            'error' => ['nullable', 'string', 'max:2000'],
        ]);

        $jubelio->update([
            'status' => (int) $validated['status'],
            'error_type' => (int) $validated['error_type'],
            'error' => $validated['error'] !== null && $validated['error'] !== ''
                ? $validated['error']
                : null,
        ]);

        return back()->with('success', 'Kolom sinkronisasi antrian diperbarui.');
    }

    /**
     * @return array{visible: bool, blocks_native: bool, can_hand_off_native: bool, is_deferred: bool}|null
     */
    private function queueMaintainerContext(
        Jubelioorder $order,
        MarketplaceSellPostGuard $sellPostGuard,
        OmnichannelJubelioCutoverGate $cutoverGate,
    ): ?array {
        if (! Omnichannel::userCanTools(auth()->user())) {
            return null;
        }

        $invoice = trim((string) $order->invoice);
        $blocksNative = $invoice !== '' && $sellPostGuard->jubelioQueueBlocksNative($invoice);
        $hasSellTxn = $invoice !== '' && $sellPostGuard->existingSellTransactionId($invoice) !== null;
        $isDeferred = $sellPostGuard->isJubelioDeferredToNative($order);

        $pendingNativeQueueHygiene = (int) $order->status === 0
            && $cutoverGate->stopFeedingJubelioQueue()
            && $cutoverGate->isNativeMarketplaceInvoice($invoice);

        $canHandOff = $order->type === 'SELL'
            && $invoice !== ''
            && $cutoverGate->isNativeMarketplaceInvoice($invoice)
            && ($blocksNative || $pendingNativeQueueHygiene)
            && ! $hasSellTxn
            && ! $isDeferred;

        return [
            'visible' => true,
            'blocks_native' => $blocksNative,
            'can_hand_off_native' => $canHandOff,
            'is_deferred' => $isDeferred,
        ];
    }

    private function authorizeQueueMaintainerTools(): void
    {
        Gate::authorize(Jubelio::getPermissions()['view']);
        abort_unless(Omnichannel::userCanTools(auth()->user()), 403);
    }

    public function destroy(Request $request, Jubelioorder $jubelio): RedirectResponse
    {
        Gate::authorize(Jubelio::getPermissions()['delete']);

        if (! $jubelio->canDeleteFromQueue()) {
            return $this->redirectAfterJubelioOrderDelete($request)
                ->with('error', 'Order tidak bisa dihapus — sudah ada transaksi Aria untuk invoice ini.');
        }

        $invoice = $jubelio->invoice;
        $jubelio->delete();

        return $this->redirectAfterJubelioOrderDelete($request)
            ->with('success', 'Order antrian '.$invoice.' dihapus.');
    }

    private function redirectAfterJubelioOrderDelete(Request $request): RedirectResponse
    {
        if ($request->boolean('return_to_index')) {
            return redirect()->route('jubelio.index', array_filter([
                'status' => $request->input('return_status'),
                'invoice' => $request->input('return_invoice'),
                'warehouse_id' => $request->input('return_warehouse_id'),
                'page' => $request->input('return_page'),
                'per_page' => $request->input('return_per_page'),
            ], fn ($value) => $value !== null && $value !== ''));
        }

        return redirect()->route('jubelio.index');
    }

    public function payload(Jubelioorder $jubelio): JsonResponse
    {
        Gate::authorize(Jubelio::getPermissions()['view']);

        return response()->json([
            'payload' => $jubelio->payloadArray(),
        ]);
    }

    public function refreshPayload(Request $request, Jubelioorder $jubelio, JubelioOrderWarehouseResolver $resolver): RedirectResponse
    {
        Gate::authorize(Jubelio::getPermissions()['view']);

        $result = $resolver->refreshFromApi($jubelio);

        $redirect = $this->redirectAfterJubelioOrderAction($request);
        $flashKey = $result['success'] ? 'success' : 'error';

        $redirect = $redirect->with($flashKey, $result['message']);

        if ($result['success'] && is_array($result['payload_summary'] ?? null)) {
            $redirect->with('jubelio_refreshed_order_id', $jubelio->id)
                ->with('jubelio_refreshed_summary', $result['payload_summary']);
        }

        return $redirect;
    }

    private function redirectAfterJubelioOrderAction(Request $request): RedirectResponse
    {
        if ($request->boolean('return_to_index')) {
            return redirect()->route('jubelio.index', array_filter([
                'status' => $request->input('return_status'),
                'invoice' => $request->input('return_invoice'),
                'warehouse_id' => $request->input('return_warehouse_id'),
                'page' => $request->input('return_page'),
                'per_page' => $request->input('return_per_page'),
            ], fn ($value) => $value !== null && $value !== ''));
        }

        return back();
    }

    public function processOrder(Jubelioorder $jubelio, ProcessJubelioOrder $processor): RedirectResponse
    {
        Gate::authorize(Jubelio::getPermissions()['view']);

        if (! $jubelio->canProcessManually()) {
            return back()->with('error', 'Order ini tidak dapat diproses manual.');
        }

        $result = $processor->execute($jubelio, auth()->id());

        return $result['success']
            ? back()->with('success', $result['message'])
            : back()->with('errorMessage', $result['message']);
    }

    public function markSolved(Jubelioorder $jubelio): RedirectResponse
    {
        Gate::authorize(Jubelio::getPermissions()['view']);

        if (! $jubelio->canMarkSolved()) {
            return back()->with('error', 'Order ini tidak dapat ditandai selesai.');
        }

        $jubelio->update([
            'error_type' => 10,
            'error' => null,
            'execute_by' => auth()->id(),
            'status' => 2,
        ]);

        return redirect()->route('jubelio.index')->with('success', 'Order ditandai selesai.');
    }

    public function webhookReturn(Request $request, JubelioService $jubelioService): JsonResponse
    {
        $secret = config('services.jubelio.webhook_secret');
        if ($request->header('Sign') !== hash_hmac('sha256', trim($request->getContent()).$secret, $secret, false)) {
            return response()->json(['error' => 'Invalid signature'], 403);
        }

        $payload = $request->all();
        $returnId = $payload['return_id'] ?? null;

        if (! $returnId) {
            return response()->json(['status' => 'ok', 'message' => 'return_id missing']);
        }

        $dataApi = $jubelioService->fetchSalesReturn($returnId);

        if (! $dataApi) {
            return response()->json(['status' => 'ok', 'message' => 'Gagal mengambil data retur dari API.']);
        }

        if (Jubelioorder::where('invoice', $dataApi['return_no'])
            ->where('type', 'RETURN')
            ->where('order_status', 'RETURN')
            ->exists()) {
            return response()->json(['status' => 'ok', 'message' => 'Data already exists']);
        }

        $sellExists = Transaction::where('type', Transaction::TYPE_SELL)
            ->where('invoice', $dataApi['salesorder_no'])
            ->exists();

        if (! $sellExists) {
            return response()->json(['status' => 'ok', 'message' => 'Transaksi sell tidak ada.']);
        }

        $sellTransaction = Transaction::where('type', Transaction::TYPE_SELL)
            ->where('invoice', $dataApi['salesorder_no'])
            ->first();

        $warehouseId = (int) ($sellTransaction?->sender_id ?? 0);
        $sellJubelioKeys = app(JubelioOrderWarehouseResolver::class)
            ->storeLocationIdsFromSellJubelioOrder((string) ($dataApi['salesorder_no'] ?? ''));
        [$payloadStoreId, $payloadLocationId] = app(JubelioOrderWarehouseResolver::class)
            ->storeLocationIdsFromPayload($dataApi);

        Jubelioorder::create([
            'jubelio_order_id' => $dataApi['return_id'],
            'source' => 1,
            'invoice' => $dataApi['return_no'],
            'source_sell_invoice' => $dataApi['salesorder_no'] ?? null,
            'type' => 'RETURN',
            'order_status' => 'RETURN',
            'run_count' => 0,
            'warehouse_id' => $warehouseId,
            'jubelio_store_id' => Jubeliosync::isMappedStoreId($payloadStoreId)
                ? $payloadStoreId
                : $sellJubelioKeys['store_id'],
            'jubelio_location_id' => Jubeliosync::isMappedLocationId($payloadLocationId)
                ? $payloadLocationId
                : $sellJubelioKeys['location_id'],
            'status' => 0,
        ]);

        return response()->json(['status' => 'ok', 'message' => 'Data saved successfully']);
    }

    public function webhookOrder(Request $request): JsonResponse
    {
        $s = config('services.jubelio.webhook_secret');
        if ($request->header('Sign') !== hash_hmac('sha256', trim($request->getContent()).$s, $s, false)) {
            return response()->json(['error' => 'Invalid signature'], 403);
        }

        if ($request->header('X-Jubelio-Forwarded-From')) {
            Log::info('Jubelio order webhook received via forward', [
                'from' => $request->header('X-Jubelio-Forwarded-From'),
                'invoice' => $request->input('salesorder_no'),
                'status' => $request->input('status'),
            ]);
        }

        $d = $request->all();

        $webhookStatus = strtoupper(trim((string) ($d['status'] ?? '')));
        if (in_array($webhookStatus, ['SHIPPED', 'COMPLETED'], true)) {
            $cutoff = config('services.jubelio.webhook_order_cutoff_date', '2025-03-06');
            $transactionDate = $d['transaction_date'] ?? null;
            if ($cutoff && is_string($transactionDate) && $transactionDate !== ''
                && Carbon::parse($transactionDate)->lt(Carbon::parse($cutoff))) {
                return response()->json(['status' => 'ok', 'message' => 'Before threshold.']);
            }
            $invoice = (string) $d['salesorder_no'];
            $resolver = app(JubelioOrderWarehouseResolver::class);

            $scannedOrder = Jubelioorder::query()
                ->where('type', 'SELL')
                ->where('invoice', $invoice)
                ->first();

            $shopeePlaceholderReady = $scannedOrder !== null
                && (int) $scannedOrder->source === Jubelioorder::SOURCE_SHOPEE_PUSH
                && \App\Services\Marketplace\ShopeeJubelioQueuePrecreator::isPlaceholderJubelioOrderId($scannedOrder->jubelio_order_id)
                && JubelioOrderReadyToShip::isReadyToShipStatus($scannedOrder->order_status);

            if ($scannedOrder !== null && JubelioOrderReadyToShip::isReadyToShipStatus($scannedOrder->order_status)) {
                $payload = $d;
                if (! Jubeliosync::hasMappedStoreLocationPair(
                    (int) ($d['store_id'] ?? 0),
                    (int) ($d['location_id'] ?? 0),
                )) {
                    $apiPayload = app(JubelioService::class)->fetchSalesOrder((string) ($d['salesorder_id'] ?? ''));
                    if (is_array($apiPayload)) {
                        $payload = array_merge($d, $apiPayload);
                    }
                }

                if ($shopeePlaceholderReady) {
                    $queueEligibility = app(JubelioOrderQueueEligibility::class);
                    if (! $queueEligibility->isEligibleApiOrder($payload)) {
                        return response()->json([
                            'status' => 'ok',
                            'message' => 'Outside catch-up window or ineligible Jubelio status.',
                        ]);
                    }
                }

                $warehouseColumns = $resolver->sellWarehouseColumnsFromPayload($payload);
                $webhookStatus = strtoupper(trim((string) ($d['status'] ?? 'SHIPPED')));

                $scannedOrder->update([
                    'jubelio_order_id' => (string) ($d['salesorder_id'] ?? $scannedOrder->jubelio_order_id),
                    'order_status' => $webhookStatus === 'COMPLETED' ? 'COMPLETED' : 'SHIPPED',
                    'jubelio_store_id' => $warehouseColumns['jubelio_store_id'],
                    'jubelio_location_id' => $warehouseColumns['jubelio_location_id'],
                    'warehouse_id' => $warehouseColumns['warehouse_id'],
                ]);

                $message = $shopeePlaceholderReady
                    ? 'Shopee placeholder promoted from webhook'
                    : 'Scanned order promoted to shipped';

                return response()->json(['status' => 'ok', 'message' => $message]);
            }

            $invoiceGuard = app(JubelioSellInvoiceGuard::class);
            if ($invoiceGuard->sellInvoiceTaken($invoice)) {
                return response()->json([
                    'status' => 'ok',
                    'message' => $invoiceGuard->sellInvoiceInTransactions($invoice)
                        ? 'Invoice sudah ada'
                        : 'Already exists',
                ]);
            }

            $payload = $d;
            if (! Jubeliosync::hasMappedStoreLocationPair(
                (int) ($d['store_id'] ?? 0),
                (int) ($d['location_id'] ?? 0),
            )) {
                $apiPayload = app(JubelioService::class)->fetchSalesOrder((string) ($d['salesorder_id'] ?? ''));
                if (is_array($apiPayload)) {
                    $payload = array_merge($d, $apiPayload);
                }
            }

            $queueEligibility = app(JubelioOrderQueueEligibility::class);
            if (! $queueEligibility->isEligibleApiOrder($payload)) {
                return response()->json([
                    'status' => 'ok',
                    'message' => 'Outside catch-up window or ineligible Jubelio status.',
                ]);
            }

            $warehouseColumns = $resolver->sellWarehouseColumnsFromPayload($payload);

            $order = Jubelioorder::create([
                'jubelio_order_id' => $d['salesorder_id'],
                'source' => 1,
                'invoice' => $d['salesorder_no'],
                'type' => 'SELL',
                'order_status' => $d['status'],
                'run_count' => 0,
                'jubelio_store_id' => $warehouseColumns['jubelio_store_id'],
                'jubelio_location_id' => $warehouseColumns['jubelio_location_id'],
                'warehouse_id' => $warehouseColumns['warehouse_id'],
                'status' => 0,
            ]);

            return response()->json(['status' => 'ok', 'message' => 'Saved']);
        }
        if (($d['status'] ?? '') === 'CANCELED') {
            $t = Transaction::where('type', Transaction::TYPE_SELL)->where('invoice', $d['salesorder_no'])->first();
            if (! $t) {
                return response()->json(['status' => 'ok', 'message' => 'Not found']);
            }
            if ((int) $t->jubelio_return > 0) {
                return response()->json(['status' => 'ok', 'message' => 'Transaksi sudah return']);
            }
            if (Jubelioreturn::where('order_id', $d['salesorder_id'])->exists()) {
                return response()->json(['status' => 'ok', 'message' => 'Return exists']);
            }
            Jubelioreturn::create([
                'order_id' => $d['salesorder_id'],
                'transaction_id' => $t->id,
                'method_pay' => $d['payment_method'] ?? null,
                'invoice' => $d['salesorder_no'],
                'pesan' => $d['cancel_reason_detail'] ?? null,
                'location_name' => $d['location_name'] ?? null,
                'store_name' => $d['source_name'] ?? null,
                'status' => 0,
                'confirmed_by' => 0,
            ]);

            return response()->json(['status' => 'ok', 'message' => 'Cancel saved']);
        }

        return response()->json(['status' => 'ok', 'message' => 'Status '.($d['status'] ?? 'unknown')]);
    }

    public function confirmSyncWarning(Request $request, Transaction $transaction): RedirectResponse
    {
        Transaction::authorizeJubelioTransactionSync();

        $validated = $request->validate([
            'side' => ['required', 'in:1,2'],
            'reference_id' => ['required', 'string', 'max:255'],
        ]);

        $side = (int) $validated['side'];

        if ($side === 1) {
            if (! $transaction->hasSyncWarningA()) {
                return back()->with('errorMessage', 'Tidak ada peringatan sinkronisasi untuk Side A.');
            }
            $transaction->update([
                'a_submit_by' => auth()->id(),
                'a_reference_id' => $validated['reference_id'] ?? null,
            ]);
        } else {
            if (! $transaction->hasSyncWarningB()) {
                return back()->with('errorMessage', 'Tidak ada peringatan sinkronisasi untuk Side B.');
            }
            $transaction->update([
                'b_submit_by' => auth()->id(),
                'b_reference_id' => $validated['reference_id'] ?? null,
            ]);
        }

        return back()->with('success', 'Sinkronisasi dikonfirmasi berhasil.');
    }

    public function clearSyncWarning(Request $request, Transaction $transaction): RedirectResponse
    {
        Transaction::authorizeJubelioTransactionSync();

        $validated = $request->validate([
            'side' => ['required', 'in:1,2'],
        ]);

        $side = (int) $validated['side'];

        if ($side === 1) {
            if (! $transaction->hasSyncWarningA()) {
                return back()->with('errorMessage', 'Tidak ada peringatan sinkronisasi untuk Side A.');
            }
            $transaction->update(['submit_a_count' => 0]);
        } else {
            if (! $transaction->hasSyncWarningB()) {
                return back()->with('errorMessage', 'Tidak ada peringatan sinkronisasi untuk Side B.');
            }
            $transaction->update(['submit_b_count' => 0]);
        }

        return back()->with('success', 'Peringatan sinkronisasi dihapus. Anda dapat mencoba push ulang.');
    }

    public function transactionSync(Request $request): View
    {
        Gate::authorize(Jubelio::getPermissions()['sync']);
        $types = [Transaction::TYPE_SELL => 'SELL', Transaction::TYPE_RETURN_SUPPLIER => 'RETURN SUPPLIER', Transaction::TYPE_BUY => 'BUY', Transaction::TYPE_RETURN => 'RETURN', Transaction::TYPE_MOVE => 'MOVE'];
        $q = Transaction::with(['sender', 'receiver'])
            ->where('submit_type', Transaction::SUBMIT_TYPE_MANUAL)
            ->when($request->display, fn ($q) => $q->where('sync_hide', $request->display), fn ($q) => $q->where('sync_hide', 'N'))->when($request->date, fn ($q) => $q->whereDate('date', '=', $request->date))->when($request->invoice, fn ($q) => $q->where('invoice', 'like', "%$request->invoice%"))->when($request->type, fn ($q) => $q->where('type', $request->type));
        if (! $request->invoice) {
            $q->where(fn ($q) => $q->where(fn ($q) => $q->whereIn('type', [Transaction::TYPE_SELL, Transaction::TYPE_RETURN_SUPPLIER])->whereNull('a_submit_by')->whereIn('sender_id', fn ($s) => $s->select('warehouse_id')->from('jubeliosyncs')))->orWhere(fn ($q) => $q->whereIn('type', [Transaction::TYPE_BUY, Transaction::TYPE_RETURN])->whereNull('b_submit_by')->whereIn('receiver_id', fn ($s) => $s->select('warehouse_id')->from('jubeliosyncs')))->orWhere(fn ($q) => $q->where('type', Transaction::TYPE_MOVE)->where(fn ($q) => $q->where(fn ($w) => $w->whereIn('sender_id', fn ($s) => $s->select('warehouse_id')->from('jubeliosyncs'))->whereNull('a_submit_by'))->orWhere(fn ($w) => $w->whereIn('receiver_id', fn ($s) => $s->select('warehouse_id')->from('jubeliosyncs'))->whereNull('b_submit_by')))));
        }
        $t = $q->orderBy('date', 'desc')->orderBy('id', 'desc')->paginate(200)->withQueryString();
        $presenter = app(JubelioTransactionSyncPresenter::class);
        $syncMap = $presenter->syncMap();
        $t->getCollection()->transform(function ($i) use ($presenter, $syncMap) {
            $i->sync_cek = $presenter->syncCekForList($i, $syncMap);
            $i->type_name = $i->getTypeLabel();
            $i->description = $i->description ?? $i->notes ?? '';

            return $i;
        });

        return view('jubelio.transaction-sync', ['transactions' => $t, 'types' => $types, 'filters' => $request->only(['date', 'invoice', 'type', 'display']), 'flash' => ['success' => session('success'), 'error' => session('error')]]);
    }

    public function detailJubelioSync(
        Transaction $transaction,
        JubelioTransactionSyncPresenter $presenter,
        WarehouseJubelioStockService $jubelioStockService,
    ): View {
        Transaction::authorizeJubelioTransactionSync();
        $transaction->load(['receiver', 'sender', 'user', 'submitByA', 'submitByB', 'details.item.group']);
        $sync = $presenter->present($transaction);
        $jubelioQty = $presenter->detailSyncJubelioQuantities($transaction, $sync, $jubelioStockService);
        $transaction->setAttribute('item_with_jubelio_count', $sync['mapping_missing']);

        return view('jubelio.detail-sync', [
            'data' => $transaction,
            'can_sync' => $sync['can_sync'],
            'show_ui' => $presenter->showSyncUi($sync),
            'JubelioA' => $sync['jubelio_a'],
            'JubelioB' => $sync['jubelio_b'],
            'adJustTypeA' => $sync['adjust_type_a'],
            'adJustTypeB' => $sync['adjust_type_b'],
            'whA' => 2,
            'whB' => 1,
            'whAName' => $sync['wh_a_name'],
            'whBName' => $sync['wh_b_name'],
            'locationIdA' => $sync['location_id_a'],
            'locationIdB' => $sync['location_id_b'],
            'binIdA' => $sync['bin_a'],
            'binIdB' => $sync['bin_b'],
            'warningA' => $sync['warning_a'],
            'warningB' => $sync['warning_b'],
            'showJubelioSenderQty' => $jubelioQty['show_jubelio_sender_qty'],
            'showJubelioReceiverQty' => $jubelioQty['show_jubelio_receiver_qty'],
            'jubelioQtySender' => $jubelioQty['jubelio_qty_sender'],
            'jubelioQtyReceiver' => $jubelioQty['jubelio_qty_receiver'],
            'jubelioQtyFetchFailed' => $jubelioQty['jubelio_qty_fetch_failed'],
            'flash' => [
                'success' => session('success'),
                'error' => session('errorMessage') ?? session('error'),
                'hint' => session('errorHint'),
            ],
        ]);
    }

    public function transactionSyncDisplay(Transaction $transaction): RedirectResponse
    {
        Gate::authorize(Jubelio::getPermissions()['sync']);
        $transaction->update(['sync_hide' => $transaction->sync_hide == 'N' ? 'Y' : 'N']);

        return back()->with('success', 'Updated.');
    }

    public function adjustStok(Request $r, $id, AdjustStock $a): RedirectResponse
    {
        Transaction::authorizeJubelioTransactionSync();
        $t = Transaction::with(['details.item'])->findOrFail($id);
        try {
            $res = $a->execute($t, (int) $r->side, (int) $r->adjustType, (int) $r->whType);

            if ($res['success']) {
                return back()->with('success', $res['message']);
            }

            return $this->flashAdjustFailure($res['message'], $res['hint'] ?? null);
        } catch (\RuntimeException $e) {
            return $this->flashAdjustFailure($e->getMessage());
        }
    }

    private function flashAdjustFailure(string $message, ?string $hint = null): RedirectResponse
    {
        $hint ??= JubelioAdjustmentHint::for($message);

        return back()
            ->with('error', $message)
            ->with('errorMessage', $message)
            ->with('errorHint', $hint);
    }
}
