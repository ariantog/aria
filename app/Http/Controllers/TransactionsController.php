<?php

namespace App\Http\Controllers;

use App\Actions\Transactions\CreateAdjustTransaction;
use App\Actions\Transactions\CreateCashInFromSell;
use App\Actions\Transactions\CreateCashTransaction;
use App\Actions\Transactions\CreateItemTransaction;
use App\Actions\Transactions\CreateTransferTransaction;
use App\Http\Requests\StoreAdjustRequest;
use App\Http\Requests\StoreCashTransactionRequest;
use App\Http\Requests\StoreItemTransactionRequest;
use App\Http\Requests\StoreSellCashInRequest;
use App\Http\Requests\StoreTransferRequest;
use App\Models\Addrbook;
use App\Models\DeletedTransaction;
use App\Models\DeletedTransactionDetail;
use App\Models\Item;
use App\Models\Omnichannel;
use App\Models\Transaction;
use App\Services\BookClosingService;
use App\Services\Jubelio\JubelioStockSync;
use App\Services\Jubelio\JubelioTransactionSyncPresenter;
use App\Services\Marketplace\MarketplaceTransactionListingSyncPresenter;
use App\Services\Marketplace\TransactionMarketplaceListingPush;
use App\Services\Marketplace\TransactionMarketplaceOrderLink;
use App\Services\Reporting\ReportingSummaryRecorder;
use App\Services\SellCashInPresenter;
use App\Services\StandaloneInvoiceSettlement;
use App\Services\TransactionInvoiceService;
use App\Services\TransactionListExportService;
use App\Services\TransactionListFilterService;
use App\Services\TransactionReturnDraftService;
use App\Services\TransactionService;
use App\Services\UserPreferenceService;
use App\Services\WarehouseItemStatsRecorder;
use App\Services\WarehouseJubelioStockService;
use App\Support\PpnAmounts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class TransactionsController extends Controller
{
    public function __construct(
        protected TransactionListFilterService $listFilter,
    ) {}

    public function index(Request $request)
    {
        Gate::authorize(Transaction::getPermissions()['view']);
        $sort = $request->input('sort', 'date');
        $direction = $request->input('direction', 'desc');
        $perPage = $this->listFilter->resolvePerPage($request);
        $transactions = $this->listFilter->filteredTransactionsQuery($request, Auth::user());
        if (in_array($sort, ['date', 'invoice', 'type', 'total', 'total_items'], true)) {
            $transactions->orderBy($sort, $direction)->orderBy('id', 'desc');
        } else {
            $transactions->orderBy('date', 'desc')->orderBy('id', 'desc');
        }
        $filters = $request->only(['from', 'to', 'sort', 'direction', 'type', 'invoice', 'total', 'per_page', 'submit_source']);
        $can = $this->transactionPermissions();
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json($transactions->paginate($perPage)->withQueryString());
        }

        $rows = $transactions->paginate($perPage)->withQueryString();

        return view('transactions.index', compact('rows', 'filters', 'can', 'sort', 'direction', 'perPage'));
    }

    public function export(Request $request, TransactionListExportService $exportService)
    {
        Gate::authorize(Transaction::getPermissions()['view']);
        $sort = $request->input('sort', 'date');
        $direction = $request->input('direction', 'desc');
        $perPage = $this->listFilter->resolvePerPage($request);
        $transactions = $this->listFilter->filteredTransactionsQuery($request, Auth::user());
        if (in_array($sort, ['date', 'invoice', 'type', 'total', 'total_items'], true)) {
            $transactions->orderBy($sort, $direction)->orderBy('id', 'desc');
        } else {
            $transactions->orderBy('date', 'desc')->orderBy('id', 'desc');
        }

        $page = max(1, (int) $request->input('page', 1));
        $rows = $transactions->paginate($perPage, ['*'], 'page', $page);
        $hideBank = ! Auth::user()->is_superadmin && Auth::user()->can('addrbook-bank-account-hidden-balance');

        return $exportService->download($rows, $hideBank);
    }

    public function create(string $type, Request $request, BookClosingService $bookClosingService, TransactionReturnDraftService $draftService, UserPreferenceService $userPreferences, JubelioTransactionSyncPresenter $jubelioSyncPresenter)
    {
        Transaction::authorizeTypeAccess($type);
        $config = config("transaction_rules.{$type}");
        if (! $config) {
            abort(404, "Transaction type '{$type}' not supported.");
        }
        if ($type === 'move') {
            $partyTypes = Transaction::movePartyAddrbookTypeIds(Auth::user());
            $config['sender_type'] = $partyTypes;
            $config['receiver_type'] = $partyTypes;
        }
        $config['sender_route'] = route('transactions.lookup', ['type' => $type, 'role' => 'sender', 'addrbook_type' => $config['sender_type'] ?? null]);
        $config['receiver_route'] = route('transactions.lookup', ['type' => $type, 'role' => 'receiver', 'addrbook_type' => $config['receiver_type'] ?? null]);
        $getLabel = function ($role) use ($config) {
            if (isset($config[$role.'_type'])) {
                $types = collect(\App\Models\Addrbook::getTypes());
                $typeIds = (array) $config[$role.'_type'];
                $names = $types->whereIn('id', $typeIds)->pluck('name')->toArray();

                return ! empty($names) ? implode(' / ', $names) : 'Contact';
            }

            return 'Contact';
        };
        $config['sender_label'] = $getLabel('sender');
        $config['receiver_label'] = $getLabel('receiver');

        return view('transactions.create', [
            'type' => $type,
            'config' => $config,
            'ppn_rate' => (float) \App\Models\Setting::getValue('ppn_rate', 11),
            'min_date' => $bookClosingService->getMinAllowedDate()->toDateString(),
            'prefill' => $this->resolveCreatePrefill($type, $request, $draftService, $userPreferences),
            'jubelio_sync' => $jubelioSyncPresenter->createFormSyncConfig(),
            'jubelio_active' => (bool) config('services.jubelio.active'),
            'can_submit_jubelio_unlinked' => \App\Services\Jubelio\JubelioUnlinkedSubmitGuard::userMaySubmitWithUnlinked(Auth::user()),
            'sellCashIn' => $type === 'sell' ? app(SellCashInPresenter::class)->formData(Auth::user()) : null,
            'ppn_included_system_default' => Addrbook::defaultPpnIncluded(),
        ]);
    }

    /**
     * Resolve a scanned barcode (= item id) for the line-item rows.
     * Covers both regular items and asset lancar.
     */
    public function itemById(string $type, Request $request)
    {
        Transaction::authorizeTypeAccess($type);

        $validated = $request->validate([
            'id' => ['required', 'integer', 'min:1'],
        ]);

        $item = \App\Models\Item::with(['warehouseItems', 'group', 'tags'])->find($validated['id']);
        if (! $item) {
            return response()->json(['item' => null]);
        }

        return response()->json([
            'item' => $this->itemLookupPayload($item),
        ]);
    }

    /**
     * Resolve a typed SKU for line-item rows (legacy_code, then code, then name).
     */
    public function itemByCode(string $type, Request $request)
    {
        Transaction::authorizeTypeAccess($type);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:255'],
        ]);

        $item = \App\Models\Item::findBySkuOrName($validated['code']);
        if ($item) {
            $item->loadMissing('warehouseItems');
        }

        return response()->json([
            'item' => $item ? $this->itemLookupPayload($item) : null,
        ]);
    }

    /**
     * Live Jubelio on-hand / available / on-order for transaction create (sell + mapped warehouse).
     */
    public function jubelioStockPreview(string $type, Request $request, WarehouseJubelioStockService $jubelioStockService)
    {
        Transaction::authorizeTypeAccess($type);

        if (! config('services.jubelio.active')) {
            return response()->json([
                'stocks' => [],
                'fetch_failed' => false,
                'inactive' => true,
            ]);
        }

        $validated = $request->validate([
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'item_ids' => ['required', 'array', 'max:100'],
            'item_ids.*' => ['integer', 'min:1'],
        ]);

        $sync = $jubelioStockService->syncForWarehouse((int) $validated['warehouse_id']);
        if (! $sync) {
            return response()->json([
                'stocks' => [],
                'fetch_failed' => false,
                'warehouse_unmapped' => true,
            ]);
        }

        $itemIds = array_values(array_unique(array_map('intval', $validated['item_ids'])));
        $items = Item::query()->whereIn('id', $itemIds)->get(['id', 'jubelio_item_id']);

        $data = $jubelioStockService->jubelioQuantitiesForItems($sync, $items);

        return response()->json([
            'stocks' => $data['stocks'],
            'fetch_failed' => $data['fetch_failed'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function itemLookupPayload(\App\Models\Item $item): array
    {
        $item->loadMissing(['warehouseItems', 'group', 'tags']);

        return [
            'id' => $item->id,
            'code' => $item->getItemCode(),
            'name' => $item->effectiveDisplayName(),
            'type' => $item->type->value,
            'price' => $item->effectivePrice(),
            'reseller_sell_price' => $item->resellerSellPrice(),
            'cost' => $item->effectiveCost(),
            'jubelio_item_id' => (int) ($item->jubelio_item_id ?? 0),
            'track_inventory' => $item->tracksInventory() && (bool) ($item->track_inventory ?? true),
            'allow_decimal_quantity' => $item->allowsDecimalQuantity(),
            'warehouse_item' => $item->warehouseItems->map(fn ($wi) => [
                'warehouse_id' => (string) $wi->warehouse_id,
                'quantity' => (float) $wi->quantity,
            ])->values()->all(),
        ];
    }

    public function store(StoreItemTransactionRequest $request, CreateItemTransaction $action, BookClosingService $bookClosingService)
    {
        $this->authorizeTransactionType($request->input('type'));
        $bookClosingService->validateDate($request->validated('date'));
        if ($request->wantsCashIn()) {
            Gate::authorize(Transaction::getPermissions()['type-cash-in']);
            $bookClosingService->validateDate(
                $request->validated('cash_in_date') ?: now()->toDateString(),
                'cash_in_date'
            );
        }
        $transaction = $action->execute($request);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'redirect' => route('transactions.show', $transaction, absolute: false),
            ], 201);
        }

        return redirect()->route('transactions.show', $transaction)->with('success', 'Transaction created.');
    }

    public function cashIn(BookClosingService $bookClosingService, UserPreferenceService $userPreferences)
    {
        Gate::authorize(Transaction::getPermissions()['type-cash-in']);

        return view('transactions.cash', [
            'bankList' => \App\Models\Addrbook::where('type', \App\Models\Addrbook::TYPE_BANK)->orderBy('name')->get(),
            'ppn_rate' => (float) \App\Models\Setting::getValue('ppn_rate', 11),
            'pph_rate' => (float) config('reporting.pph_withholding_rate', 10),
            'pkpBankIds' => \App\Models\ReportingEntity::activePkpBankIds(),
            'min_date' => $bookClosingService->getMinAllowedDate()->toDateString(),
            'type' => 'in',
            'defaultAccount' => $userPreferences->defaultCashAccount(Auth::user(), true),
        ]);
    }

    public function storeCashIn(StoreCashTransactionRequest $request, CreateCashTransaction $action, BookClosingService $bookClosingService)
    {
        Gate::authorize(Transaction::getPermissions()['type-cash-in']);
        $bookClosingService->validateDate($request->validated('date'));
        $ids = $action->execute($request, isCashIn: true);

        return redirect()->route('transactions.show', end($ids))->with('success', 'Cash In records created.');
    }

    public function storeSellCashIn(
        StoreSellCashInRequest $request,
        Transaction $transaction,
        CreateCashInFromSell $action,
        BookClosingService $bookClosingService
    ) {
        $this->authorizeTransactionView($transaction);
        Gate::authorize(Transaction::getPermissions()['type-cash-in']);
        abort_unless((int) $transaction->type === Transaction::TYPE_SELL, 422, 'Cash in can only be created from a sell.');
        abort_unless((int) $transaction->status !== Transaction::STATUS_CANCELLED, 422, 'Cash in cannot be created from a cancelled sell.');

        $date = $request->validated('date') ?: now()->toDateString();
        $bookClosingService->validateDate($date);

        $sellCashInPresenter = app(SellCashInPresenter::class);
        $invoiceSettlement = app(StandaloneInvoiceSettlement::class)->snapshotForTransaction($transaction);
        $formContext = $sellCashInPresenter->forSell($transaction, Auth::user(), $invoiceSettlement);
        $sellRemaining = (float) ($formContext['remaining'] ?? $transaction->displayGrandTotal());

        $result = $action->execute($transaction, [
            'date' => $date,
            'account_id' => (int) $request->validated('account_id'),
            'amount' => (float) $request->validated('amount'),
            'shipping_amount' => $request->boolean('create_shipping_cash_in')
                ? (float) $request->validated('shipping_amount')
                : 0,
            'create_fee_adjust' => $request->boolean('create_fee_adjust'),
            'sell_remaining' => $sellRemaining,
            'variance_expense_addrbook_id' => $request->validated('variance_expense_addrbook_id'),
            'variance_record_ppn' => $request->boolean('variance_record_ppn'),
            'variance_record_pph' => $request->boolean('variance_record_pph'),
            'variance_ppn_dpp' => $request->validated('variance_ppn_dpp'),
            'variance_ppn' => $request->validated('variance_ppn'),
            'variance_pph' => $request->validated('variance_pph'),
        ]);

        $message = 'Cash In created.';
        $cashInCount = count($result['cash_ins']);
        if ($cashInCount > 1 && $result['variance']) {
            $message = 'Cash In records and fee adjustment created.';
        } elseif ($cashInCount > 1) {
            $message = 'Cash In records created (invoice + shipping).';
        } elseif ($result['variance'] && $cashInCount === 0) {
            $message = 'Fee adjustment (selisih) created.';
        } elseif ($result['variance']) {
            $message = 'Cash In and fee adjustment created.';
        }

        $returnInvoiceId = $request->validated('return_invoice_id');
        if ($returnInvoiceId) {
            return redirect()
                ->route('invoice-maker.show', (int) $returnInvoiceId)
                ->with('success', $message);
        }

        return redirect()
            ->route('transactions.show', $transaction)
            ->with('success', $message);
    }

    public function cashOut(BookClosingService $bookClosingService, UserPreferenceService $userPreferences)
    {
        Gate::authorize(Transaction::getPermissions()['type-cash-out']);

        return view('transactions.cash', [
            'bankList' => \App\Models\Addrbook::where('type', \App\Models\Addrbook::TYPE_BANK)->orderBy('name')->get(),
            'ppn_rate' => (float) \App\Models\Setting::getValue('ppn_rate', 11),
            'pph_rate' => (float) config('reporting.pph_withholding_rate', 10),
            'pkpBankIds' => \App\Models\ReportingEntity::activePkpBankIds(),
            'min_date' => $bookClosingService->getMinAllowedDate()->toDateString(),
            'type' => 'out',
            'defaultAccount' => $userPreferences->defaultCashAccount(Auth::user(), false),
        ]);
    }

    public function storeCashOut(StoreCashTransactionRequest $request, CreateCashTransaction $action, BookClosingService $bookClosingService)
    {
        Gate::authorize(Transaction::getPermissions()['type-cash-out']);
        $bookClosingService->validateDate($request->validated('date'));
        $ids = $action->execute($request, isCashIn: false);

        return redirect()->route('transactions.show', end($ids))->with('success', 'Cash Out records created.');
    }

    public function transfer(BookClosingService $bookClosingService, UserPreferenceService $userPreferences)
    {
        Gate::authorize(Transaction::getPermissions()['type-transfer']);

        return view('transactions.transfer', [
            'bankList' => \App\Models\Addrbook::query()
                ->whereIn('type', \App\Models\Addrbook::transferAccountTypes())
                ->orderBy('name')
                ->get(),
            'min_date' => $bookClosingService->getMinAllowedDate()->toDateString(),
            'defaultAccounts' => $userPreferences->defaultTransferAccounts(Auth::user()),
        ]);
    }

    public function storeTransfer(StoreTransferRequest $request, CreateTransferTransaction $action, BookClosingService $bookClosingService)
    {
        Gate::authorize(Transaction::getPermissions()['type-transfer']);
        $bookClosingService->validateDate($request->validated('date'));
        $transaction = $action->execute($request);

        return redirect()->route('transactions.show', $transaction)->with('success', 'Transfer created.');
    }

    public function adjust(BookClosingService $bookClosingService)
    {
        Gate::authorize(Transaction::getPermissions()['type-adjust']);

        return view('transactions.adjust', ['min_date' => $bookClosingService->getMinAllowedDate()->toDateString()]);
    }

    public function storeAdjust(StoreAdjustRequest $request, CreateAdjustTransaction $action, BookClosingService $bookClosingService)
    {
        Gate::authorize(Transaction::getPermissions()['type-adjust']);
        $bookClosingService->validateDate($request->validated('date'));
        $transaction = $action->execute($request);

        return redirect()->route('transactions.show', $transaction)->with('success', 'Adjustment created.');
    }

    public function show(
        Transaction $transaction,
        JubelioTransactionSyncPresenter $jubelioSyncPresenter,
        MarketplaceTransactionListingSyncPresenter $marketplaceListingSyncPresenter,
        TransactionMarketplaceOrderLink $marketplaceOrderLink,
    ) {
        Gate::authorize(Transaction::getPermissions()['show']);
        abort_unless(
            app(\App\Services\LocationAccessService::class)->canAccessTransaction(Auth::user(), $transaction),
            403
        );
        $transaction->load(['details.item.group', 'sender', 'receiver', 'user', 'submitByA', 'submitByB']);
        $transaction->sortDetailsBySku();
        $typeSlug = $this->resolveTypeSlug($transaction);
        $config = config("transaction_rules.{$typeSlug}");
        $getLabel = function ($role) use ($config) {
            if (isset($config[$role.'_type'])) {
                $types = collect(\App\Models\Addrbook::getTypes());
                $type = $types->firstWhere('id', $config[$role.'_type']);

                return $type ? $type['name'] : 'Contact';
            }

            return 'Contact';
        };
        $jubelioSync = $jubelioSyncPresenter->applyToTransaction($transaction);
        $jubelioSync['show_ui'] = $jubelioSyncPresenter->showSyncUi($jubelioSync, Auth::user());
        $marketplaceListingSync = $marketplaceListingSyncPresenter->present($transaction);
        $marketplaceListingSync['show_ui'] = $marketplaceListingSyncPresenter->showSyncUi($marketplaceListingSync, Auth::user());
        $invoiceService = app(TransactionInvoiceService::class);
        $canDraftReturn = $this->canDraftReturn($transaction);
        $invoiceSettlement = app(StandaloneInvoiceSettlement::class)->snapshotForTransaction($transaction);
        $sellCashInPresenter = app(SellCashInPresenter::class);
        $sellCashIn = $sellCashInPresenter->forSell($transaction, Auth::user(), $invoiceSettlement);
        $invoiceLinked = match ((int) $transaction->type) {
            Transaction::TYPE_CASH_IN => $invoiceSettlement
                ? null
                : $sellCashInPresenter->forCashIn($transaction),
            Transaction::TYPE_CASH_OUT => $sellCashInPresenter->forCashOut($transaction),
            Transaction::TYPE_BUY => $sellCashInPresenter->forBuy($transaction),
            Transaction::TYPE_RETURN => $sellCashInPresenter->forReturn($transaction),
            default => null,
        };
        $cashBankId = match ((int) $transaction->type) {
            Transaction::TYPE_CASH_IN => (int) $transaction->receiver_id,
            Transaction::TYPE_CASH_OUT => (int) $transaction->sender_id,
            default => 0,
        };
        $cashReportingEntity = $cashBankId > 0
            ? \App\Models\ReportingEntity::findActiveForBank($cashBankId)
            : null;

        return view('transactions.show', [
            'transaction' => $transaction,
            'jubelioSync' => $jubelioSync,
            'marketplaceListingSync' => $marketplaceListingSync,
            // The order page needs the omnichannel orders permission, so no link without it.
            'marketplaceOrderLink' => Omnichannel::userCanOrders(Auth::user())
                ? $marketplaceOrderLink->forTransaction($transaction)
                : null,
            'config' => ['sender_label' => $getLabel('sender'), 'receiver_label' => $getLabel('receiver'), 'type_slug' => $typeSlug],
            'can' => [
                'delete_transaction' => Auth::user()->can(Transaction::getPermissions()['delete']),
                'edit_transaction' => Auth::user()->can(Transaction::getPermissions()['edit']),
                'edit_invoice' => Auth::user()->can(Transaction::getPermissions()['edit-invoice']),
                'bank_hidden_balance' => ! Auth::user()->is_superadmin && Auth::user()->can('addrbook-bank-account-hidden-balance'),
                'return_draft' => $canDraftReturn,
                'jubelio_transaction_sync' => Transaction::userCanJubelioTransactionSync(Auth::user()),
                'invoice_maker_view' => Auth::user()->can(\App\Models\StandaloneInvoice::getPermissions()['view']),
                'invoice_maker_edit' => Auth::user()->can(\App\Models\StandaloneInvoice::getPermissions()['edit']),
                'create_sell_cash_in' => (bool) ($sellCashIn['can_create'] ?? false),
            ],
            'invoiceSettlement' => $invoiceSettlement,
            'sellCashIn' => $sellCashIn,
            'invoiceLinked' => $invoiceLinked,
            'flash' => [
                'success' => session('success'),
                'error' => session('errorMessage') ?? session('error'),
                'hint' => session('errorHint'),
            ],
            'hasInvoicePdf' => $invoiceService->invoicePdfExists($transaction),
            'invoicePdfUrl' => $invoiceService->invoicePdfUrl($transaction),
            'canEditPpn' => Auth::user()->can(Transaction::getPermissions()['edit'])
                && in_array((int) $transaction->type, [Transaction::TYPE_CASH_IN, Transaction::TYPE_CASH_OUT], true)
                && ($cashReportingEntity?->is_pkp ?? false),
            'ppn_rate' => (float) \App\Models\Setting::getValue('ppn_rate', 11),
            'pph_rate' => (float) config('reporting.pph_withholding_rate', 10),
        ]);
    }

    public function pushMarketplaceListing(
        Request $request,
        Transaction $transaction,
        TransactionMarketplaceListingPush $listingPush,
    ): RedirectResponse {
        Gate::authorize(Transaction::getPermissions()['show']);
        Transaction::authorizeMarketplaceListingSync();
        abort_unless(
            app(\App\Services\LocationAccessService::class)->canAccessTransaction(Auth::user(), $transaction),
            403
        );

        $validated = $request->validate([
            'side' => ['required', 'integer', Rule::in([JubelioStockSync::SIDE_SENDER, JubelioStockSync::SIDE_RECEIVER])],
            'mode' => ['nullable', 'string', Rule::in([
                \App\Services\Marketplace\TransactionMarketplaceListingPush::MODE_ALL,
                \App\Services\Marketplace\TransactionMarketplaceListingPush::MODE_FAILED_ONLY,
            ])],
            'channel' => ['nullable', 'string', Rule::in(['shopee', 'tiktok'])],
        ]);

        $transaction->load(['details.item']);
        $mode = $validated['mode'] ?? \App\Services\Marketplace\TransactionMarketplaceListingPush::MODE_ALL;
        $channel = isset($validated['channel']) ? strtolower((string) $validated['channel']) : null;
        $stats = $listingPush->pushSide(
            $transaction,
            (int) $validated['side'],
            $mode,
            (int) Auth::id(),
            $channel,
        );

        return $this->flashMarketplaceListingPushResult($stats);
    }

    /**
     * @param  array{pushed: int, skipped: int, errors: list<string>, no_linked?: bool, summary_message?: string, skipped_unlinked?: list<array{item_id: int, item_code: string, reason: string}>}  $stats
     */
    private function flashMarketplaceListingPushResult(array $stats): RedirectResponse
    {
        if ($stats['no_linked'] ?? false) {
            $message = $stats['summary_message'] ?? 'Tidak ada baris SKU yang terhubung ke marketplace — tidak ada API yang dipanggil.';

            return back()->with('success', $message);
        }

        $pushed = (int) ($stats['pushed'] ?? 0);
        $skipped = (int) ($stats['skipped'] ?? 0);
        $errors = $stats['errors'] ?? [];
        $skippedUnlinked = $stats['skipped_unlinked'] ?? [];

        if ($pushed > 0 && $errors === []) {
            $message = 'Listing marketplace: '.$pushed.' lokasi ter-push (Shopee + TikTok).';
            if ($skipped > 0) {
                $message .= ' '.$skipped.' dilewati (belum link / idempoten).';
            }
            if ($skippedUnlinked !== []) {
                $codes = collect($skippedUnlinked)->pluck('item_code')->filter()->take(3)->implode(', ');
                if ($codes !== '') {
                    $message .= ' SKU dilewati: '.$codes.'.';
                }
            }

            return back()->with('success', $message);
        }

        if ($pushed > 0 && $errors !== []) {
            $message = 'Listing marketplace: sebagian berhasil ('.$pushed.' lokasi). '.implode(' ', array_slice($errors, 0, 2));

            return back()
                ->with('error', $message)
                ->with('errorMessage', $message);
        }

        if ($skipped > 0 && $errors === [] && $pushed === 0) {
            return back()->with(
                'success',
                'Listing marketplace: tidak ada push baru ('.$skipped.' dilewati — belum link atau idempoten).',
            );
        }

        $errorText = $errors !== [] ? implode(' ', array_slice($errors, 0, 3)) : 'Push listing gagal atau tidak ada target.';

        return back()
            ->with('error', $errorText)
            ->with('errorMessage', $errorText);
    }

    /**
     * Legacy entry point — redirects to the create form with ?from= (no session storage).
     * Kept so older cached transaction detail pages still work after deploy.
     */
    public function draftReturn(Transaction $transaction, TransactionReturnDraftService $draftService)
    {
        $this->authorizeTransactionView($transaction);
        $targetType = $draftService->targetTypeSlug($transaction);
        abort_unless($targetType, 422, 'This transaction type cannot be returned.');
        Transaction::authorizeTypeAccess($targetType);

        return redirect()->route('transactions.create', [
            'type' => $targetType,
            'from' => $transaction->id,
        ]);
    }

    public function showPdf(Transaction $transaction, TransactionInvoiceService $invoiceService)
    {
        $this->authorizeTransactionView($transaction);
        abort_unless($invoiceService->invoicePdfExists($transaction), 404);

        $fileName = $invoiceService->invoiceFileName($transaction);
        $filePath = $invoiceService->resolveInvoicePdfPath($transaction);

        return response()->file($filePath, array_merge($invoiceService->noStoreResponseHeaders(), [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$fileName.'"',
        ]));
    }

    public function storePdf(Request $request, Transaction $transaction, TransactionInvoiceService $invoiceService)
    {
        $this->authorizeTransactionView($transaction);
        $existed = $invoiceService->invoicePdfExists($transaction);
        $itemView = \App\Support\TransactionItemViewOptions::fromRequest($request);
        $itemSort = \App\Support\TransactionItemSortOptions::fromRequest($request);
        $transaction->loadMissing(['details.item.group', 'sender', 'receiver']);
        $transaction->sortDetails($itemSort['col'], $itemSort['dir']);
        $invoiceService->createInvoicePdf($transaction, regenerate: true, itemView: $itemView);

        return redirect()
            ->route('transactions.show', $transaction)
            ->with('success', $existed ? 'Invoice PDF regenerated.' : 'Invoice PDF saved.');
    }

    public function receipt(Transaction $transaction, TransactionInvoiceService $invoiceService)
    {
        $this->authorizeTransactionView($transaction);
        $invoiceService->createReceiptPdf($transaction);
        $fileName = $invoiceService->receiptFileName($transaction);
        $filePath = $invoiceService->invoiceDiskPath($fileName);

        return response()->file($filePath, array_merge($invoiceService->noStoreResponseHeaders(), [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$fileName.'"',
        ]));
    }

    public function printInvoice(Request $request, Transaction $transaction, \App\Services\InvoiceBrandingService $brandingService, TransactionInvoiceService $invoiceService)
    {
        $this->authorizeTransactionView($transaction);
        $transaction->load(['details.item.group', 'sender', 'receiver']);
        $itemSort = \App\Support\TransactionItemSortOptions::fromRequest($request);
        $transaction->sortDetails($itemSort['col'], $itemSort['dir']);
        $typeLabel = $transaction->getTypeLabel();
        $branding = $brandingService->forTransaction($transaction);
        $itemView = \App\Support\TransactionItemViewOptions::fromRequest($request);

        return response()
            ->view('transactions.print', compact('transaction', 'typeLabel', 'branding', 'itemView'))
            ->withHeaders($invoiceService->noStoreResponseHeaders());
    }

    public function sendWhatsapp(Request $request, Transaction $transaction, TransactionInvoiceService $invoiceService)
    {
        $this->authorizeTransactionView($transaction);
        $validated = $request->validate([
            'phone' => ['required', 'string', 'regex:/^[0-9]{8,15}$/'],
        ]);

        $fileUrl = $invoiceService->ensureInvoicePdf($transaction);
        $message = urlencode("Terimakasih telah belanja di CoreNation! Berikut invoice anda:\n\n{$fileUrl}");
        $phone = preg_replace('/\D/', '', $validated['phone']);
        $waLink = 'https://wa.me/'.$phone.'?text='.$message;

        return redirect()->away($waLink);
    }

    public function batchParse(Request $request)
    {
        $validated = $request->validate([
            'csv_file' => 'required|mimes:csv,txt|max:5120',
            'warehouse_id' => 'nullable|integer',
            'type' => 'nullable|string',
        ]);
        $file = $request->file('csv_file');
        $filePath = $file->getRealPath();
        $array = [];
        if (($handle = fopen($filePath, 'r')) !== false) {
            $firstLine = fgets($handle);
            rewind($handle);
            $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
            $first = true;
            $lineNumber = 0;
            while (($data = fgetcsv($handle, 1000, $delimiter)) !== false) {
                $lineNumber++;
                if (count($data) >= 3) {
                    if ($first && ! is_numeric(trim($data[1]))) {
                        $first = false;

                        continue;
                    }
                    $first = false;
                    $array[] = [
                        'line' => $lineNumber,
                        'code' => trim($data[0]),
                        'qty' => trim($data[1]),
                        'price' => trim($data[2]),
                    ];
                }
            }
            fclose($handle);
        }
        if (empty($array)) {
            return response()->json(['error' => 'Failed to parse CSV.'], 422);
        }
        $codes = collect($array)->pluck('code')->unique()->all();
        $whid = $request->warehouse_id;
        $itemsBySku = \App\Models\Item::findManyBySkus($codes);
        $itemIds = $itemsBySku->pluck('id')->unique()->values();
        $itemsQuery = \App\Models\Item::query()->whereIn('id', $itemIds);
        if ($whid) {
            $itemsQuery->with(['warehouseItems' => fn ($q) => $q->where('warehouse_id', $whid)]);
        }
        $items = $itemsQuery->with(['group', 'tags'])->get()->keyBy('id');
        $type = (string) ($validated['type'] ?? '');
        $priceSource = $type !== ''
            ? config('transaction_rules.'.$type.'.price_source', 'price')
            : 'price';
        $dataList = [];
        $unmatched = [];
        foreach ($array as $row) {
            $sku = trim($row['code']);
            if ($sku === '') {
                $unmatched[] = [
                    'line' => (int) $row['line'],
                    'code' => '',
                    'qty' => (float) $row['qty'],
                    'price' => (float) $row['price'],
                    'reason' => 'empty_sku',
                ];

                continue;
            }

            $resolved = $itemsBySku->get(strtoupper($sku));
            $item = $resolved ? ($items[$resolved->id] ?? $resolved) : null;
            if ($item) {
                $warehouseItem = [];
                $whQty = 0;
                if ($whid && $item->relationLoaded('warehouseItems')) {
                    $warehouseItem = $item->warehouseItems->map(fn ($wi) => [
                        'warehouse_id' => (string) $wi->warehouse_id,
                        'quantity' => (float) $wi->quantity,
                    ])->values()->all();
                    $whQty = $warehouseItem[0]['quantity'] ?? 0;
                }
                $csvPrice = (float) $row['price'];
                $catalogUnitPrice = $priceSource === 'cost'
                    ? $item->effectiveCost()
                    : $item->effectivePrice();
                $unitPrice = $type === 'move' ? $catalogUnitPrice : $csvPrice;
                $dataList[] = [
                    'id' => (string) $item->id,
                    'item_id' => (string) $item->id,
                    'code' => $item->code,
                    'name' => $item->name,
                    'jubelio_item_id' => (int) ($item->jubelio_item_id ?? 0),
                    'quantity' => (float) $row['qty'],
                    'warehouse_stock' => $whQty,
                    'warehouse_item' => $warehouseItem,
                    'warehouse_id' => $whid,
                    'price' => $unitPrice,
                    'cost' => $item->effectiveCost(),
                    'item_price' => $catalogUnitPrice,
                    'csv_price' => $csvPrice,
                    'discount' => 0,
                    'subtotal' => (float) $row['qty'] * $unitPrice,
                    'note' => '',
                ];

                continue;
            }

            $unmatched[] = [
                'line' => (int) $row['line'],
                'code' => $sku,
                'qty' => (float) $row['qty'],
                'price' => (float) $row['price'],
                'reason' => 'sku_not_found',
            ];
        }

        return response()->json([
            'data' => $dataList,
            'unmatched' => $unmatched,
            'summary' => [
                'parsed_lines' => count($array),
                'matched_lines' => count($dataList),
                'unmatched_lines' => count($unmatched),
            ],
            'totalQty' => collect($dataList)->sum('quantity'),
            'totalPrice' => collect($dataList)->sum('subtotal'),
        ]);
    }

    public function updateNote(Request $request, Transaction $transaction)
    {
        Gate::authorize(Transaction::getPermissions()['edit']);
        abort_unless(
            app(\App\Services\LocationAccessService::class)->canAccessTransaction(Auth::user(), $transaction),
            403
        );

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:5000'],
        ]);

        $note = trim($validated['note'] ?? '');
        $transaction->update([
            'notes' => $note !== '' ? $note : null,
            'description' => $note,
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'note' => $note !== '' ? $note : null,
                'display' => $note !== '' ? $note : '-',
            ]);
        }

        return back()->with('success', 'Transaction note updated.');
    }

    public function updateInvoice(Request $request, Transaction $transaction, TransactionInvoiceService $invoiceService)
    {
        Gate::authorize(Transaction::getPermissions()['edit-invoice']);
        abort_unless(
            app(\App\Services\LocationAccessService::class)->canAccessTransaction(Auth::user(), $transaction),
            403
        );

        $validated = $request->validate([
            'invoice' => ['nullable', 'string', 'max:50'],
        ]);

        $invoice = trim((string) ($validated['invoice'] ?? ''));
        if ($invoice === '') {
            $invoice = (string) $transaction->id;
        }

        $previous = (string) $transaction->invoice;
        $transaction->update(['invoice' => $invoice]);

        if ($previous !== $invoice) {
            $invoiceService->deleteInvoicePdf($transaction);
            app(StandaloneInvoiceSettlement::class)->reconcileByNumber($previous, Auth::user());
        }
        app(StandaloneInvoiceSettlement::class)->reconcileByNumber($invoice, Auth::user());

        if ($request->expectsJson()) {
            return response()->json([
                'invoice' => $invoice,
                'linked' => \App\Models\StandaloneInvoice::findByNumber($invoice) !== null,
            ]);
        }

        return back()->with('success', 'Invoice number updated.');
    }

    public function updatePpn(Request $request, Transaction $transaction, ReportingSummaryRecorder $recorder)
    {
        Gate::authorize(Transaction::getPermissions()['edit']);
        abort_unless(
            app(\App\Services\LocationAccessService::class)->canAccessTransaction(Auth::user(), $transaction),
            403
        );
        abort_unless(
            in_array((int) $transaction->type, [Transaction::TYPE_CASH_IN, Transaction::TYPE_CASH_OUT], true),
            422,
            'PPN can only be edited on cash in/out transactions.',
        );

        $bankId = (int) $transaction->type === Transaction::TYPE_CASH_IN
            ? (int) $transaction->receiver_id
            : (int) $transaction->sender_id;
        $entity = \App\Models\ReportingEntity::findActiveForBank($bankId);
        abort_unless($entity?->is_pkp, 422, 'This bank is not linked to a PKP reporting entity.');

        $validated = $request->validate([
            'record_ppn' => ['required', 'boolean'],
            'record_pph' => ['sometimes', 'boolean'],
            'ppn_dpp' => ['nullable', 'numeric', 'min:0'],
            'ppn' => ['nullable', 'numeric', 'min:0'],
            'pph' => ['nullable', 'numeric', 'min:0'],
        ]);

        $recordPpn = filter_var($validated['record_ppn'], FILTER_VALIDATE_BOOLEAN);
        $recordPph = filter_var($validated['record_pph'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $ppn = 0.0;
        $ppnDpp = null;
        $pph = null;
        if ($recordPpn) {
            $submittedPpn = (float) ($validated['ppn'] ?? 0);
            $submittedDpp = isset($validated['ppn_dpp']) ? (float) $validated['ppn_dpp'] : null;
            $submittedPph = (float) ($validated['pph'] ?? 0);

            $hasManual = $submittedPpn >= 0.01 && $submittedDpp !== null && $submittedDpp >= 0.01;
            if ($recordPph) {
                $hasManual = $hasManual && $submittedPph >= 0.01;
            }

            if ($hasManual) {
                $ppn = $submittedPpn;
                $ppnDpp = $submittedDpp;
                $pph = $recordPph ? $submittedPph : null;
            } else {
                $amounts = PpnAmounts::fromPayment((float) $transaction->total, $recordPph);
                $ppn = $amounts['ppn'];
                $ppnDpp = $amounts['dpp'];
                $pph = $amounts['pph'] > 0 ? $amounts['pph'] : null;
            }
        }

        $previousPpn = (float) $transaction->ppn;
        $previousPpnDpp = $transaction->ppn_dpp !== null ? (float) $transaction->ppn_dpp : null;

        $transaction->update([
            'ppn' => $ppn,
            'ppn_dpp' => $ppnDpp,
            'pph' => $pph,
        ]);

        $recorder->adjustCashTransactionTax($transaction->fresh(), $previousPpn, $previousPpnDpp);

        if ($request->expectsJson()) {
            return response()->json([
                'ppn' => (float) $transaction->ppn,
                'ppn_dpp' => $transaction->ppn_dpp !== null ? (float) $transaction->ppn_dpp : null,
                'pph' => $transaction->pph !== null ? (float) $transaction->pph : null,
                'record_ppn' => (float) $transaction->ppn > 0,
                'record_pph' => (float) ($transaction->pph ?? 0) > 0,
                'display_ppn' => format_amount($transaction->displaySignedPpn()),
                'display_dpp' => $transaction->ppn_dpp !== null ? format_amount($transaction->ppn_dpp) : '-',
                'display_pph' => $transaction->pph !== null ? format_amount($transaction->pph) : '-',
            ]);
        }

        return back()->with('success', 'Transaction PPN updated.');
    }

    public function destroy(Transaction $transaction, TransactionService $service, BookClosingService $bookClosingService)
    {
        Gate::authorize(Transaction::getPermissions()['delete']);

        $transactionId = (int) $transaction->id;
        $invoiceNumber = (string) $transaction->invoice;
        $bookClosingService->validateDate($transaction->date->format('Y-m-d'));

        $completed = false;

        DB::transaction(function () use ($transactionId, $service, &$completed) {
            $transaction = Transaction::query()
                ->whereKey($transactionId)
                ->lockForUpdate()
                ->with(['details', 'sender', 'receiver'])
                ->first();

            if ($transaction === null) {
                $completed = DeletedTransaction::query()->whereKey($transactionId)->exists();

                return;
            }

            $sender = $transaction->sender;
            $receiver = $transaction->receiver;

            $deletedColumns = array_flip(Schema::getColumnListing((new DeletedTransaction)->getTable()));
            $transactionData = $this->attributesForArchiveTable($transaction->getAttributes(), $deletedColumns);

            $deletedDetailColumns = array_flip(Schema::getColumnListing((new DeletedTransactionDetail)->getTable()));
            $detailRows = [];
            foreach ($transaction->details as $detail) {
                $detailRows[] = $this->attributesForArchiveTable($detail->getAttributes(), $deletedDetailColumns);
            }

            $service->revertTransaction($transaction);
            app(WarehouseItemStatsRecorder::class)->revertTransaction($transaction);

            app(\App\Services\Tax\FakturCashInLinkService::class)->unlinkDeletedCashIn($transaction);

            $this->archiveTransactionToDeleted($transactionData, $detailRows);

            $transaction->details()->delete();
            $transaction->delete();

            if ($sender instanceof \App\Models\Addrbook) {
                $service->syncStatFromLatestTransaction($sender);
            }
            if ($receiver instanceof \App\Models\Addrbook) {
                $service->syncStatFromLatestTransaction($receiver);
            }

            $completed = true;
        });

        if (! $completed) {
            return back()->with('error', 'Transaction could not be deleted.');
        }

        app(StandaloneInvoiceSettlement::class)->reconcileByNumber($invoiceNumber, Auth::user());

        return redirect()->route('transactions.index')->with('success', 'Transaction moved to deleted.');
    }

    /**
     * Copy a live transaction onto `deleted` / `deleted_details`, skipping rows
     * that were already archived (e.g. concurrent delete or a prior partial run).
     *
     * @param  array<string, mixed>  $transactionData
     * @param  array<int, array<string, mixed>>  $detailRows
     */
    private function archiveTransactionToDeleted(array $transactionData, array $detailRows): void
    {
        $transactionId = (int) $transactionData['id'];

        if (! DeletedTransaction::query()->whereKey($transactionId)->exists()) {
            DeletedTransaction::create($transactionData);
        }

        foreach ($detailRows as $detailData) {
            $detailId = (int) ($detailData['id'] ?? 0);
            if ($detailId > 0 && DeletedTransactionDetail::query()->whereKey($detailId)->exists()) {
                continue;
            }

            DeletedTransactionDetail::create($detailData);
        }
    }

    /**
     * Copy live transaction attributes onto `deleted` / `deleted_details`.
     *
     * Production archive tables match the live L10 shape: `deleted_details` has
     * no created_at, updated_at, or deleted_at. Only write columns that exist.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, int>  $columnMap
     * @return array<string, mixed>
     */
    private function attributesForArchiveTable(array $attributes, array $columnMap): array
    {
        if (array_key_exists('deleted_at', $columnMap)) {
            $attributes['deleted_at'] = now();
        }

        return array_intersect_key($attributes, $columnMap);
    }

    private function authorizeTransactionType(string $type): void
    {
        Transaction::authorizeTypeAccess($type);
    }

    private function authorizeTransactionView(Transaction $transaction): void
    {
        Gate::authorize(Transaction::getPermissions()['show']);
        abort_unless(
            app(\App\Services\LocationAccessService::class)->canAccessTransaction(Auth::user(), $transaction),
            403
        );
    }

    private function canDraftReturn(Transaction $transaction): bool
    {
        $user = Auth::user();
        $perms = Transaction::getPermissions();
        $type = (int) $transaction->type;

        return match ($type) {
            Transaction::TYPE_SELL => $user->can($perms['type-return']),
            Transaction::TYPE_BUY => $user->can($perms['type-return-supplier']),
            Transaction::TYPE_MOVE => $user->can($perms['type-move']),
            default => false,
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveCreatePrefill(string $type, Request $request, TransactionReturnDraftService $draftService, UserPreferenceService $userPreferences): ?array
    {
        if ($request->filled('from')) {
            return $this->buildReturnPrefillFromSource((int) $request->query('from'), $type, $draftService);
        }

        if ($type === 'move') {
            $sessionPrefill = session()->pull('transaction_move_prefill');
            if ($sessionPrefill) {
                return $sessionPrefill;
            }
        }

        if ($type === 'sell') {
            $sessionPrefill = session()->pull('transaction_sell_prefill');
            if ($sessionPrefill) {
                return $sessionPrefill;
            }
        }

        if ($type === 'return') {
            $sessionPrefill = session()->pull('transaction_omnichannel_return_prefill');
            if ($sessionPrefill) {
                return $sessionPrefill;
            }
        }

        return $userPreferences->transactionPrefill(Auth::user(), $type);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildReturnPrefillFromSource(int $sourceId, string $type, TransactionReturnDraftService $draftService): array
    {
        $transaction = Transaction::find($sourceId);
        abort_unless($transaction, 404);

        $this->authorizeTransactionView($transaction);

        $targetType = $draftService->targetTypeSlug($transaction);
        abort_unless($targetType === $type, 422, 'This transaction cannot be used for this form.');

        return $draftService->buildPrefill($transaction);
    }

    private function transactionPermissions(): array
    {
        $user = Auth::user();
        $perms = Transaction::getPermissions();

        return [
            'create_transaction' => $user->can($perms['create']),
            'edit_transaction' => $user->can($perms['edit']),
            'delete_transaction' => $user->can($perms['delete']),
            'bank_hidden_balance' => ! $user->is_superadmin && $user->can('addrbook-bank-account-hidden-balance'),
            'type_buy' => $user->can($perms['type-buy']), 'type_sell' => $user->can($perms['type-sell']),
            'type_move' => $user->can($perms['type-move']), 'cash_in' => $user->can($perms['type-cash-in']),
            'cash_out' => $user->can($perms['type-cash-out']), 'transfer' => $user->can($perms['type-transfer']),
            'adjust' => $user->can($perms['type-adjust']), 'return' => $user->can($perms['type-return']),
            'return_supplier' => $user->can($perms['type-return-supplier']),
        ];
    }

    private function resolveTypeSlug(Transaction $transaction): string
    {
        $typeKey = collect(config('transaction_rules'))->firstWhere('id', $transaction->type);

        return $typeKey ? array_search($typeKey, config('transaction_rules')) : 'adjust';
    }
}
