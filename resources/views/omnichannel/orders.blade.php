@extends('layouts.app')

@php
$activeView = $filters['view'] ?? 'orders';
$isEventsView = $activeView === 'events';
$pageTitle = match ($activeView) {
    'orders' => 'Omnichannel — Orders',
    default => 'Omnichannel — Webhooks',
};
$crumbLabel = match ($activeView) {
    'orders' => 'Orders',
    default => 'Webhooks',
};
@endphp

@section('title', $pageTitle)

@section('content')
@php
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus;
use App\Services\Marketplace\MarketplaceOrderShippedEvidence;
use App\Services\Marketplace\MarketplaceOrderStatusCheck;
use App\Services\Marketplace\OmnichannelOrderFinishWarning;
use App\Services\Marketplace\OmnichannelOrderRowNextStep;
use App\Services\Marketplace\OmnichannelOrdersWorkflowBadgeCounts;
use App\Support\OmnichannelChannelOrderDetailUrl;
use Illuminate\Support\Facades\Schema;
$breadcrumbs = [
    ['title' => 'Omnichannel', 'href' => route('omnichannel.orders.index', ['view' => $filters['view'] ?? 'orders'])],
    ['title' => $crumbLabel, 'href' => route('omnichannel.orders.index', ['view' => $filters['view'] ?? 'orders'])],
];
$th = 'px-2 py-2 text-[10px] font-semibold uppercase tracking-wide text-gray-500';
$td = 'px-2 py-2 align-top text-xs text-gray-800';
$channelLabels = ['shopee' => 'Shopee', 'tiktok' => 'TikTok', 'tokopedia' => 'Tokopedia'];
$omnichannelChannelLabel = static function (object $row) use ($channelLabels): string {
    if (strtoupper((string) ($row->commerce_platform ?? '')) === 'TOKOPEDIA') {
        return 'Tokopedia';
    }

    return match ($row->channel ?? '') {
        'shopee' => 'Shopee',
        'tiktok' => 'TikTok',
        default => $channelLabels[$row->channel ?? ''] ?? (string) ($row->channel ?? '—'),
    };
};
$resetQuery = ['view' => $filters['view'] ?? 'orders'];
$eventsViewUrl = route('omnichannel.orders.index', array_merge(request()->query(), ['view' => 'events']));
$workflowBadgeCounts = $workflowBadgeCounts ?? [];
$currentOrdersUrl = route('omnichannel.orders.index', array_merge(request()->query(), ['view' => 'orders']));
$markFinishedService = app(\App\Services\Marketplace\OmnichannelMarkOrderFinishedService::class);
$readyToShipClearService = app(\App\Services\Marketplace\OmnichannelReadyToShipClearService::class);
$buyerCancellationService = app(\App\Services\Marketplace\OmnichannelBuyerCancellationResponseService::class);
$pageOrderRows = [];
// Per row, what its own buttons may do: the same answers the toolbar buttons use, so nothing is asked twice.
$rowActionFlags = [];
// Rows with their own "Tandai selesai" button, in every tab: orders with an error, and old orders that are still open.
$finishButtonRowIds = [];
$statusStaleBefore = now()->subDays(7);
// How long an order has waited for the scan, in the words of the row: minutes, then hours, then days.
$scanWaitText = static function (\Carbon\CarbonInterface $since): string {
    $minutes = max(0, (int) $since->diffInMinutes(now()));

    return match (true) {
        $minutes < 60 => max(1, $minutes).' menit',
        $minutes < 1440 => intdiv($minutes, 60).' jam',
        default => intdiv($minutes, 1440).' hari',
    };
};
$isErrorTab = in_array(MarketplaceChannelOrderOpsBucket::BUCKET_ERROR, $filters['list_status_tokens'] ?? [], true);
if (! $isEventsView && isset($rows) && $rows !== null) {
    foreach ($rows as $orderRow) {
        $markFinishedEligible = ($canMarkFinished ?? false) && $markFinishedService->canMarkFinished($orderRow);
        if ($markFinishedEligible
            && (filled($orderRow->error_status ?? null) || $markFinishedService->qualifiesForOldOrderFinish($orderRow))) {
            $finishButtonRowIds[(int) $orderRow->id] = true;
        }
        $pageOrderRows[] = [
            'channel' => (string) $orderRow->channel,
            'order_ref' => (string) $orderRow->order_ref,
            'shop_ref' => (string) ($orderRow->shop_ref ?? ''),
            'awb_printed' => filled($orderRow->awb_printed_at ?? null),
            'awb_ready' => filled($orderRow->awb_document_ready_at ?? null),
            'awb_pending' => filled($orderRow->awb_document_requested_at ?? null)
                && blank($orderRow->awb_document_ready_at ?? null),
            'awb_scanned' => filled($orderRow->awb_scanned_at ?? null),
            'awb_requested' => filled($orderRow->awb_document_requested_at ?? null)
                || filled($orderRow->awb_document_ready_at ?? null),
            'ready_to_ship_cleared' => filled($orderRow->ready_to_ship_cleared_at ?? null),
            'courier_handoff_eligible' => $readyToShipClearService->qualifiesForClear($orderRow),
            'legacy_courier_handoff_eligible' => $readyToShipClearService->qualifiesForLegacyCourierHandoff($orderRow),
            'commerce_platform' => strtoupper(trim((string) ($orderRow->commerce_platform ?? ''))),
            'ops_bucket_code' => (string) ($orderRow->ops_bucket_code ?? ''),
            'mark_finished_eligible' => $markFinishedEligible,
            'finish_mode' => $markFinishedEligible ? $markFinishedService->finishMode($orderRow) : null,
            // For the warning before "Tandai selesai": all three are on the row or already worked out for the SELL column.
            'cancelled' => $markFinishedService->isCancelled($orderRow),
            'has_sell' => (bool) (($postSellByOrderId ?? [])[$orderRow->id]['posted'] ?? false),
            'has_return' => (int) ($orderRow->posted_return_transaction_id ?? 0) > 0,
            'ops_manually_finished' => filled($orderRow->ops_manually_finished_at ?? null),
            'status_checkable' => MarketplaceOrderStatusCheck::isOpen($orderRow),
        ];
        $pageOrderRow = $pageOrderRows[array_key_last($pageOrderRows)];
        $pageOrderRows[array_key_last($pageOrderRows)]['finish_warning'] = $markFinishedEligible
            ? OmnichannelOrderFinishWarning::state($pageOrderRow['finish_mode'], $pageOrderRow['cancelled'], $pageOrderRow['has_sell'], $pageOrderRow['has_return'])
            : null;
        $rowActionFlags[(int) $orderRow->id] = [
            'handoff' => $pageOrderRow['courier_handoff_eligible'],
            'awb_requestable' => ($canReprintAwb ?? false) || ! $pageOrderRow['awb_printed'],
            'status_checkable' => $pageOrderRow['status_checkable'],
        ];
    }
}
$hasActiveFilters = collect(request()->query())
    ->only(['channel', 'view', 'date_from', 'date_to', 'order_ref', 'order_status', 'shop_ref', 'warehouse_id', 'per_page', 'ops_bucket', 'sell_post', 'shipping_agent', 'awb_state', 'tracking', 'status'])
    ->filter(fn ($value) => $value !== null && $value !== '')
    ->isNotEmpty();
$listStatusTokens = $filters['list_status_tokens'] ?? [];
$listStatusMode = $filters['list_status']['mode'] ?? 'default';
$postSellKpiQueryBase = array_filter(
    array_merge(request()->query(), ['view' => 'orders']),
    fn ($v) => $v !== null && $v !== '',
);
unset($postSellKpiQueryBase['sell_post'], $postSellKpiQueryBase['ops_bucket'], $postSellKpiQueryBase['status']);
$activeOpsBucket = $filters['ops_bucket'] ?? null;
$opsBucketService = $opsBucketService ?? null;
$showShopColumn = $showShopColumn ?? ($shopOptions->count() > 1 && blank($filters['shop_ref'] ?? ''));
$showListQtyPaymentColumns = ! $isEventsView
    && Schema::hasColumn('marketplace_channel_orders', 'order_line_qty_total')
    && Schema::hasColumn('marketplace_channel_orders', 'order_payment_received');
// Every tab has the same columns (ari, 2027-01-02): checkbox, Order, Status, Qty barang, Bayar pembeli, AWB / Kurir,
// SELL, Shop, Gudang, Langkah berikutnya. Only the Error tab differs: it swaps the two numbers for Masalah, because
// there the explanation is what staff read, and keeps the numbers under the order number.
$showProblemColumn = $isErrorTab;
$showQtyPaymentColumns = $showListQtyPaymentColumns && ! $isErrorTab;
$ordersTableColspan = 7 + ($showProblemColumn ? 1 : 0) + ($showQtyPaymentColumns ? 2 : 0) + ($showShopColumn ? 1 : 0);
// Tab names an order can be in once it is past "Siap proses": when the marketplace is already there, the row says so.
$laterStageTitles = [];
foreach ([
    MarketplaceChannelOrderOpsBucket::BUCKET_UNPAID,
    MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP,
    MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT,
    MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED,
    MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL,
    MarketplaceChannelOrderOpsBucket::BUCKET_CANCELLED,
] as $laterStageBucket) {
    $laterStageTitle = $opsBucketService?->cardTitle($laterStageBucket);
    if (filled($laterStageTitle)) {
        $laterStageTitles[(string) $laterStageTitle] = true;
    }
}
$showShippingAgentColumn = ! $isEventsView && Schema::hasColumn('marketplace_channel_orders', 'shipping_agent');
$showAwbStateFilter = ! $isEventsView && \App\Services\Marketplace\OmnichannelAwbStateOrderFilter::columnsAvailable();
$showTrackingNumberColumn = ! $isEventsView && Schema::hasColumn('marketplace_channel_orders', 'tracking_number');
$showTrackingFilter = $showTrackingNumberColumn;
$eventsTableColspan = $showShopColumn ? 10 : 9;
@endphp

@php
$omnichannelOrdersAlpineConfig = [
    'pageRows' => $pageOrderRows,
    'canReprintAwb' => $canReprintAwb ?? false,
    'canMarkFinished' => $canMarkFinished ?? false,
    'isEventsView' => $isEventsView,
    'finishWarningTexts' => OmnichannelOrderFinishWarning::texts(),
];
@endphp

<div class="flex flex-col gap-4 p-2 sm:gap-6 sm:p-4"
     data-testid="omnichannel-orders-page"
     x-data="omnichannelOrdersPage(@js($omnichannelOrdersAlpineConfig))"
     >
    <div class="flex flex-col justify-between gap-3 md:flex-row md:items-end">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">{{ $pageTitle }}</h1>
            @if($isEventsView)
            <p class="mt-1 max-w-3xl text-sm text-gray-600">
                Webhook inbox — tanpa API marketplace pada render daftar.
            </p>
            @else
            <p class="mt-1 text-sm text-gray-600">Current orders — data dari DB; cron mengisi detail order di belakang layar. <strong>Ambil data</strong> memuat ulang hanya baris yang belum lengkap di halaman ini (gudang / kurir / baris SKU).</p>
            <div class="mt-2 flex flex-wrap gap-2">
                <a href="{{ route('omnichannel.orders.stock-post-panduan-pdf') }}"
                   class="inline-flex items-center rounded-lg border border-blue-200 bg-blue-50 px-3 py-1.5 text-xs font-medium text-blue-900 hover:bg-blue-100"
                   data-testid="omnichannel-orders-download-stock-post-panduan-pdf">Unduh panduan Stock &amp; post (PDF)</a>
                <a href="{{ route('omnichannel.orders.errors-panduan-pdf') }}"
                   class="inline-flex items-center rounded-lg border border-amber-200 bg-amber-50 px-3 py-1.5 text-xs font-medium text-amber-950 hover:bg-amber-100"
                   data-testid="omnichannel-orders-download-errors-panduan-pdf">Unduh panduan error SKU &amp; stok (PDF)</a>
            </div>
            @endif
        </div>
        @if($isEventsView)
        <a href="{{ $currentOrdersUrl }}" class="inline-flex h-9 items-center rounded-lg border border-blue-200 bg-white px-3 text-sm font-medium text-blue-800 hover:bg-blue-50" data-testid="omnichannel-events-current-orders-callout">
            Current orders →
        </a>
        @endif
    </div>

    @if(! $isEventsView && $opsBucketService !== null && ($ordersTableExists ?? true))
    @php
        $pillQueryBase = array_filter(
            array_merge(request()->query(), ['view' => 'orders']),
            fn ($v) => $v !== null && $v !== '',
        );
        // A tab link starts at the first page (ari, 2027-01-02): page 7 of a tab with 300 orders does not
        // exist once the tab has 22, and the list then shows nothing under "Total 22".
        unset($pillQueryBase['ops_bucket'], $pillQueryBase['sell_post'], $pillQueryBase['status'], $pillQueryBase['page']);
        $pillActiveBucket = $activeOpsBucket;
        // Waiting for the scan usually lasts a day: the number turns amber once an order has waited longer.
        $scanLateCount = (int) ($workflowBadgeCounts[OmnichannelOrdersWorkflowBadgeCounts::KEY_WAITING_FOR_SCAN_LATE] ?? 0);
        $pillIsActive = static function (string $bucket) use ($listStatusTokens, $listStatusMode, $pillActiveBucket): bool {
            if (in_array($bucket, $listStatusTokens, true)) {
                return true;
            }
            if ($listStatusMode === 'union') {
                return false;
            }
            if ($bucket === MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED
                && $listStatusMode === 'default'
                && ! request()->query->has('ops_bucket')
                && ! request()->query->has('status')) {
                return true;
            }

            return $pillActiveBucket === $bucket;
        };
    @endphp
    <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between"
         data-testid="omnichannel-orders-pill-bar">
        <div class="flex min-w-0 flex-wrap items-center gap-1.5">
            @foreach([
                ['bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_ALL, 'label' => 'Semua', 'badge' => null],
                ['bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_UNPAID, 'label' => 'Belum Dibayar', 'badge' => null],
                ['bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_ERROR, 'label' => 'Error', 'badge' => 'red'],
                ['bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED, 'label' => 'Siap Proses', 'badge' => 'blue'],
                [
                    'bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_NEED_AWB_PRINT,
                    'label' => 'Perlu Scan',
                    'badge' => $scanLateCount > 0 ? 'amber' : 'gray',
                    'title' => $scanLateCount > 0
                        ? number_format($scanLateCount).' order sudah lebih dari 1 hari menunggu scan. Yang paling lama ada di atas.'
                        : 'Order yang sudah Minta AWB dan menunggu scan. Order ini juga masih ada di Siap Proses.',
                ],
                ['bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL, 'label' => 'Request Batal', 'badge' => 'red'],
                ['bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP, 'label' => 'Siap Kirim', 'badge' => null],
                ['bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT, 'label' => 'Dalam Pengiriman', 'badge' => null],
                ['bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED, 'label' => 'Selesai', 'badge' => null],
                ['bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_CANCELLED, 'label' => 'Dibatalkan', 'badge' => null],
            ] as $pill)
            @php
                $pillHref = route('omnichannel.orders.index', array_merge($pillQueryBase, ['ops_bucket' => $pill['bucket']]));
                $active = $pillIsActive($pill['bucket']);
                $countKey = OmnichannelOrdersWorkflowBadgeCounts::keyForBucket($pill['bucket']);
            @endphp
            <a href="{{ $pillHref }}"
               data-testid="omnichannel-pill-{{ $pill['bucket'] }}"
               @if(filled($pill['title'] ?? null)) title="{{ $pill['title'] }}" @endif
               @class([
                   'inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-medium transition-colors',
                   'border-blue-600 bg-blue-50 text-blue-900' => $active && $pill['bucket'] === MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED,
                   'border-gray-900 bg-gray-900 text-white' => $active && $pill['bucket'] !== MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED,
                   'border-gray-200 bg-white text-gray-700 hover:bg-gray-50' => ! $active,
               ])>
                <span>{{ $pill['label'] }}</span>
                @if($countKey !== null)
                <span @class([
                    'min-w-[1.25rem] rounded-full px-1.5 py-0.5 text-center text-[10px] font-bold leading-none',
                    'bg-blue-600 text-white' => $pill['badge'] === 'blue',
                    'bg-red-600 text-white' => $pill['badge'] === 'red',
                    'bg-amber-500 text-white' => $pill['badge'] === 'amber',
                    'bg-gray-200 text-gray-800' => $pill['badge'] === 'gray',
                ]) data-testid="omnichannel-pill-count-{{ $pill['bucket'] }}">{{ number_format($workflowBadgeCounts[$countKey] ?? 0) }}</span>
                @endif
            </a>
            @endforeach
        </div>
        <div class="flex shrink-0 flex-wrap items-center gap-2 text-xs text-gray-600">
            @if($isErrorTab)
            {{-- The cron does this check every few minutes; the button is for a user who sees an order here that is no error any more. --}}
            <form method="post"
                  action="{{ route('omnichannel.orders.recheck-errors') }}"
                  onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').textContent = 'Mengecek…';"
                  data-testid="omnichannel-recheck-errors-form">
                @csrf
                <button type="submit"
                        class="rounded-lg border border-indigo-600 bg-white px-2.5 py-1.5 font-semibold text-indigo-700 hover:bg-indigo-50 disabled:cursor-not-allowed disabled:opacity-50"
                        title="Cek lagi semua order di tab Error. Order yang sudah tidak bermasalah keluar dari tab ini. Tidak memposting SELL dan tidak mengubah stok."
                        data-testid="omnichannel-recheck-errors-button">Cek ulang error</button>
            </form>
            @endif
            <a href="{{ $eventsViewUrl }}"
               class="rounded-lg border border-gray-200 px-2.5 py-1.5 font-medium text-gray-700 hover:bg-gray-50"
               data-testid="omnichannel-orders-webhook-events-link">Webhook events</a>
            <a href="{{ request()->fullUrl() }}"
               class="inline-flex items-center rounded-lg border border-gray-200 px-2.5 py-1.5 font-medium text-gray-700 hover:bg-gray-50"
               data-testid="omnichannel-orders-refresh-page"
               title="Muat ulang halaman">Refresh</a>
            @if(isset($rows) && $rows !== null)
            <span class="font-semibold text-gray-900" data-testid="omnichannel-orders-paginator-total">Total {{ number_format($rows->total()) }}</span>
            @endif
        </div>
    </div>
    @if($ordersTableExists ?? true)
    @php
        $siapProsesExportQuery = array_filter(
            array_merge(request()->query(), ['view' => 'orders']),
            fn ($v) => $v !== null && $v !== '',
        );
        $showPostSellKpi = isset($postSellDashboardCounts) || isset($nativePostedCount);
    @endphp
    <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2" data-testid="omnichannel-orders-post-sell-toolbar">
        <div class="min-w-0 flex-1">
            @if($showPostSellKpi)
            @include('omnichannel.partials.post-sell-stats', [
                'nativePostedCount' => $nativePostedCount ?? null,
                'postSellDashboardCounts' => $postSellDashboardCounts ?? null,
                'kpiQueryBase' => $postSellKpiQueryBase,
                'activeSellPost' => $filters['sell_post'] ?? null,
            ])
            @endif
        </div>
        <div class="flex flex-wrap items-center justify-end gap-2 sm:shrink-0" data-testid="omnichannel-siap-proses-export-toolbar">
            @php
                $incompleteRefreshOrderIds = array_map('intval', $incompleteRefreshOrderIds ?? []);
                $incompleteRefreshIdSet = array_fill_keys($incompleteRefreshOrderIds, true);
            @endphp
            @if(isset($rows) && $rows !== null && $rows->isNotEmpty())
            <form method="POST" action="{{ $refreshDataUrl ?? route('omnichannel.orders.refresh-data') }}" class="inline-flex flex-wrap items-center gap-2" data-testid="omnichannel-orders-refresh-data-form" x-data="{ forceRefreshAll: false }">
                @csrf
                @foreach(request()->query() as $queryKey => $queryValue)
                    @if(is_array($queryValue))
                        @foreach($queryValue as $nestedKey => $nestedValue)
                            <input type="hidden" name="redirect[{{ $queryKey }}][{{ $nestedKey }}]" value="{{ $nestedValue }}">
                        @endforeach
                    @else
                        <input type="hidden" name="redirect[{{ $queryKey }}]" value="{{ $queryValue }}">
                    @endif
                @endforeach
                @foreach($rows as $pageOrder)
                    <input type="hidden" name="ids[]" value="{{ $pageOrder->id }}" @if(! isset($incompleteRefreshIdSet[(int) $pageOrder->id])) data-refresh-complete="1" @endif>
                @endforeach
                <label class="inline-flex items-center gap-1.5 text-[11px] text-gray-600 dark:text-gray-400">
                    <input type="checkbox" name="refresh_all" value="1" x-model="forceRefreshAll" class="rounded border-gray-300 text-indigo-700 focus:ring-indigo-500" data-testid="omnichannel-orders-refresh-all">
                    Semua baris halaman
                </label>
                <button type="submit"
                        class="inline-flex h-9 items-center rounded-lg border border-indigo-300 bg-indigo-50 px-4 text-sm font-medium text-indigo-900 shadow-sm hover:bg-indigo-100 disabled:cursor-not-allowed disabled:opacity-50 dark:border-indigo-700 dark:bg-indigo-950/40 dark:text-indigo-100"
                        data-testid="omnichannel-orders-refresh-data"
                        :disabled="!forceRefreshAll && @js($incompleteRefreshOrderIds === [])">
                    Ambil data
                </button>
            </form>
            @endif
            <a href="{{ route('omnichannel.orders.export-siap-proses', $siapProsesExportQuery) }}"
               class="inline-flex h-9 items-center rounded-lg border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-sm hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800/50 dark:text-gray-200"
               data-testid="omnichannel-siap-proses-export">
                Export (CSV)
            </a>
            <p class="hidden max-w-xs text-[10px] text-gray-500 sm:block dark:text-gray-400">Ambil data: hanya baris belum lengkap (centang untuk paksa semua baris halaman) · Export: semua baris yang cocok filter halaman ini (bukan hanya halaman saat ini).</p>
        </div>
    </div>
    @endif
    @endif

    @include('omnichannel.partials.orders-filters', [
        'filters' => $filters,
        'statusOptions' => $statusOptions,
        'warehouseOptions' => $warehouseOptions,
        'shopOptions' => $shopOptions,
        'showShopFilter' => $showShopFilter ?? false,
        'resetQuery' => $resetQuery,
        'defaultOpen' => $hasActiveFilters,
        'shippingAgentOptions' => $shippingAgentOptions ?? [],
        'showShippingAgentFilter' => ! $isEventsView && ($showShippingAgentColumn ?? false),
        'showAwbStateFilter' => $showAwbStateFilter ?? false,
        'showTrackingFilter' => $showTrackingFilter ?? false,
        'listStatusTokens' => $listStatusTokens,
        'listStatusOptions' => \App\Services\Marketplace\OmnichannelOrdersListStatusFilter::filterSelectOptions(),
    ])

    @if(session('error'))
    <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" data-testid="omnichannel-awb-flash-error">{{ session('error') }}</div>
    @endif
    @if(session('warning'))
    <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-testid="omnichannel-awb-flash-warning">{{ session('warning') }}</div>
    @endif
    @if(session('success'))
    <div class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-900" data-testid="omnichannel-awb-flash-success">{{ session('success') }}</div>
    @endif
    @if(session('orderStatusResults'))
    @include('omnichannel.partials.order-status-results', ['results' => session('orderStatusResults')])
    @endif
    @if(session('cancelRejectReasonChoice'))
    @include('omnichannel.partials.cancel-reject-reason', ['choice' => session('cancelRejectReasonChoice')])
    @endif

    @php
    $missingTable = match (true) {
        $isEventsView => ! $eventsTableExists,
        default => ! $ordersTableExists,
    };
    @endphp

    @if($missingTable)
    <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-6 text-sm text-amber-900" data-testid="omnichannel-orders-missing-migration">
        <p class="font-medium">Tabel belum ada</p>
        <p class="mt-1">Jalankan migrasi unified storage:</p>
        <pre class="mt-2 overflow-x-auto rounded-md bg-white/80 px-3 py-2 font-mono text-xs text-gray-800">php artisan migrate --path=database/migrations/2026_11_21_150000_create_marketplace_webhook_events_table.php
php artisan migrate --path=database/migrations/2026_11_21_151000_create_marketplace_channel_orders_table.php</pre>
    </div>
    @elseif($rows === null || $rows->isEmpty())
    <div class="rounded-lg border border-gray-200 bg-white px-4 py-8 text-center text-sm text-gray-600 shadow-sm dark:border-gray-700 dark:bg-gray-800/50 dark:text-gray-300" data-testid="omnichannel-orders-empty">
        Tidak ada data untuk filter ini.
        @if($isEventsView)
        Aktifkan <code>MARKETPLACE_WEBHOOK_UNIFIED_STORAGE</code> atau jalankan
        <code class="text-xs">php artisan marketplace:backfill-webhook-events</code>.
        @endif
    </div>
    @else
    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800/50">
        @if(! $isEventsView)
        @php
            require resource_path('views/partials/form-control-class-vars.php');
        @endphp
        <div class="border-b border-gray-100 bg-gray-50 px-3 py-2 space-y-2" data-testid="omnichannel-awb-toolbar">
            <p class="text-xs text-gray-600">
                <span class="font-medium text-gray-800">AWB marketplace (2 langkah)</span>
                — <strong>Minta AWB</strong> lalu <strong>Unduh AWB</strong> (PDF). Shopee + TikTok/Tokopedia.
                <span class="text-gray-500" x-show="selectedCount() > 0" x-cloak>
                    · <span x-text="selectedCount()"></span> terpilih
                </span>
            </p>
            <div class="flex flex-wrap gap-2">
                <form method="post"
                      action="{{ route('omnichannel.orders.shipping-documents.request') }}"
                      x-ref="awbRequestForm">
                    @csrf
                    <button type="button"
                            @click="submitAwbRequest($event)"
                            class="{{ $formControlClassSm }} border-indigo-600 bg-indigo-600 px-3 font-semibold text-white hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-50"
                            data-testid="omnichannel-awb-request-button"
                            :disabled="selectedCount() === 0 || awbRequesting"
                            x-text="awbRequesting ? 'Memproses…' : 'Minta AWB'">
                    </button>
                </form>
                <form method="post"
                      action="{{ route('omnichannel.orders.shipping-documents') }}"
                      x-ref="awbDownloadForm">
                    @csrf
                    <button type="button"
                            @click="submitAwbDownload($event)"
                            class="{{ $formControlClassSm }} border-blue-600 bg-blue-600 px-3 font-semibold text-white hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-50"
                            data-testid="omnichannel-awb-download-button"
                            :disabled="!canSubmitAwbDownload() || awbPrinting">
                        <span x-show="awbPrinting" x-cloak>Mengunduh…</span>
                        <span x-show="!awbPrinting" x-cloak>Unduh AWB</span>
                    </button>
                </form>
                <form method="post"
                      action="{{ route('omnichannel.orders.bulk-mark-awb-ready') }}"
                      x-ref="awbMarkReadyForm">
                    @csrf
                    <button type="button"
                            @click="submitMarkAwbReady($event)"
                            class="{{ $formControlClassSm }} border-teal-600 bg-teal-600 px-3 font-semibold text-white hover:bg-teal-700 disabled:cursor-not-allowed disabled:opacity-50"
                            data-testid="omnichannel-mark-awb-ready-button"
                            :disabled="selectedCount() === 0 || awbMarkingReady"
                            title="Shopee — sudah Minta AWB, belum discan">
                        <span x-show="awbMarkingReady" x-cloak>Memproses…</span>
                        <span x-show="!awbMarkingReady" x-cloak>Lewati scan → Siap kirim</span>
                    </button>
                </form>
                <form method="post"
                      action="{{ route('omnichannel.orders.bulk-clear-ready-to-ship') }}"
                      x-ref="awbClearReadyForm">
                    @csrf
                    <button type="button"
                            @click="submitClearReadyToShip($event)"
                            class="{{ $formControlClassSm }} border-indigo-600 bg-white px-3 font-semibold text-indigo-700 hover:bg-indigo-50 disabled:cursor-not-allowed disabled:opacity-50"
                            data-testid="omnichannel-clear-ready-to-ship-button"
                            :disabled="selectedCount() === 0 || awbClearingReadyToShip"
                            title="Shopee / TikTok / Tokopedia — tandai diserahkan kurir (tanpa syarat AWB)">
                        <span x-show="awbClearingReadyToShip" x-cloak>Memproses…</span>
                        <span x-show="!awbClearingReadyToShip" x-cloak>Sudah diserahkan kurir</span>
                    </button>
                </form>
            </div>
            <div class="border-t border-gray-200 pt-2" data-testid="omnichannel-refresh-status-toolbar">
                <p class="mb-2 text-xs text-gray-600">
                    <span class="font-medium text-gray-800">Status dari marketplace</span>
                    — tanya Shopee / TikTok / Tokopedia apa status order terpilih sekarang. Hasilnya tampil per order. Order yang sudah batal langsung pindah ke Dibatalkan dan stoknya kembali.
                </p>
                <form method="post"
                      action="{{ route('omnichannel.orders.refresh-status') }}"
                      x-ref="refreshStatusForm">
                    @csrf
                    <button type="button"
                            @click="submitRefreshStatus($event)"
                            class="{{ $formControlClassSm }} border-indigo-600 bg-white px-3 font-semibold text-indigo-700 hover:bg-indigo-50 disabled:cursor-not-allowed disabled:opacity-50"
                            data-testid="omnichannel-refresh-status-button"
                            :disabled="statusCheckableSelectedCount() === 0 || refreshingStatus">
                        <span x-show="refreshingStatus" x-cloak>Mengecek…</span>
                        <span x-show="!refreshingStatus" x-cloak>Ambil status terbaru</span>
                    </button>
                </form>
            </div>
            @if($canMarkFinished ?? false)
            <div class="border-t border-gray-200 pt-2" data-testid="omnichannel-mark-finished-toolbar">
                <p class="mb-2 text-xs text-gray-600">
                    <span class="font-medium text-gray-800">Tutup manual</span>
                    — bersihkan error atau order lama yang tidak perlu dicek lagi, satu atau banyak sekaligus. Tidak memposting SELL / retur.
                    Order yang belum dikirim dicek dulu ke marketplace: kalau sudah batal, error hilang dan stoknya kembali; kalau masih aktif, order tidak ditutup.
                </p>
                <form method="post"
                      action="{{ route('omnichannel.orders.bulk-mark-finished') }}"
                      x-ref="markOrderFinishedForm">
                    @csrf
                    <div x-show="finishWithoutSellCount() > 0"
                         x-cloak
                         class="mb-2 max-w-3xl rounded border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-950"
                         data-testid="omnichannel-finish-without-sell-warning">
                        <p>
                            <strong><span x-text="finishWithoutSellCount()"></span> order terpilih belum punya SELL.</strong>
                            Kalau barangnya sudah keluar, jangan ditutup: selesaikan errornya (stok, SKU atau gudang), SELL lalu diposting otomatis.
                        </p>
                        <label class="mt-1.5 flex items-start gap-2">
                            <input type="checkbox"
                                   name="without_sell"
                                   value="1"
                                   x-model="finishWithoutSell"
                                   :disabled="finishWithoutSellCount() === 0"
                                   class="mt-0.5 h-4 w-4 rounded border-gray-300"
                                   data-testid="omnichannel-finish-without-sell-checkbox">
                            <span><strong>Tutup tanpa SELL.</strong> Penjualannya tidak akan tercatat otomatis, dan unitnya tetap di on order.</span>
                        </label>
                    </div>
                    <button type="button"
                            @click="submitMarkOrderFinished($event)"
                            class="{{ $formControlClassSm }} border-gray-600 bg-gray-700 px-3 font-semibold text-white hover:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-50"
                            data-testid="omnichannel-mark-finished-button"
                            :disabled="selectedCount() === 0 || markingOrderFinished"
                            title="Bersihkan error / order lama dari daftar, tanpa posting SELL / RETURN">
                        <span x-show="markingOrderFinished" x-cloak>Memproses…</span>
                        <span x-show="!markingOrderFinished" x-cloak>Tandai selesai</span>
                    </button>
                </form>
            </div>
            @endif
        </div>
        @endif
        <div class="border-b border-gray-100 px-3 py-2 text-xs text-gray-500">
            {{ number_format($rows->total()) }} baris — halaman {{ $rows->currentPage() }} / {{ $rows->lastPage() }}
            · {{ $isEventsView ? 'marketplace_webhook_events' : 'marketplace_channel_orders' }}
        </div>
        <div class="min-w-0 overflow-x-auto">
            @if($isEventsView)
            <table class="w-full min-w-[52rem] text-left" data-testid="omnichannel-events-table">
                <thead class="border-b border-gray-200 bg-gray-50">
                    <tr>
                        <th class="{{ $th }} w-14">ID</th>
                        <th class="{{ $th }} w-36">received_at</th>
                        <th class="{{ $th }} w-24">channel</th>
                        <th class="{{ $th }} w-16">event</th>
                        <th class="{{ $th }}">order_ref</th>
                        <th class="{{ $th }} w-28">order_status</th>
                        @if($showShopColumn)
                        <th class="{{ $th }} w-32">Shop</th>
                        @endif
                        <th class="{{ $th }} w-36">Aria warehouse</th>
                        <th class="{{ $th }} w-20 text-center">sign OK</th>
                        <th class="{{ $th }} w-24 text-right">payload</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($rows as $row)
                    @php
                        $gudangName = $shopResolver->warehouseNameForListRow($row, $shopRefToWarehouse, $warehouseNames);
                        $gudangUnmapped = filled($row->shop_ref) && $gudangName === null;
                        $payloadJson = json_encode($row->payload ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                        $payloadPreview = \Illuminate\Support\Str::limit($payloadJson, 80, '…');
                        $channelLabel = $omnichannelChannelLabel($row);
                        $eventDetailPageUrl = filled($row->order_ref ?? null)
                            ? OmnichannelChannelOrderDetailUrl::pageUrl(
                                (string) $row->channel,
                                (string) $row->order_ref,
                                $row->commerce_platform ?? null,
                            )
                            : null;
                    @endphp
                    <tr class="hover:bg-gray-50/80">
                        <td class="{{ $td }} font-mono text-[11px]">{{ $row->id }}</td>
                        <td class="{{ $td }} whitespace-nowrap text-gray-600">{{ $row->received_at?->format('Y-m-d H:i:s') ?? '—' }}</td>
                        <td class="{{ $td }}">{{ $channelLabel }}</td>
                        <td class="{{ $td }} text-[11px] text-gray-700">{{ $statusPresenter->eventTypeLabel($row->channel, $row->event_type) }}</td>
                        <td class="{{ $td }} font-mono text-[11px] break-all">
                            @if($eventDetailPageUrl)
                            <a href="{{ $eventDetailPageUrl }}"
                               class="font-medium text-blue-700 hover:underline"
                               data-testid="omnichannel-order-ref-link-{{ $row->id }}">{{ $row->order_ref }}</a>
                            @else
                            {{ $row->order_ref ?? '—' }}
                            @endif
                        </td>
                        <td class="{{ $td }}">
                            @php
                                $displayStatus = $statusPresenter->displayStatus($row->channel, $row->order_status);
                                $statusBucket = $statusPresenter->normalizeBucket($row->channel, $row->commerce_platform ?? null, $row->order_status);
                                $bucketLabel = $statusPresenter->bucketChipLabel($statusBucket);
                            @endphp
                            <span class="text-gray-800">{{ $displayStatus }}</span>
                            @if($bucketLabel)
                            <span class="ml-1 inline-flex rounded-full bg-gray-100 px-1.5 py-0.5 text-[9px] font-medium uppercase tracking-wide text-gray-500">{{ $bucketLabel }}</span>
                            @endif
                        </td>
                        @if($showShopColumn)
                        <td class="{{ $td }} font-mono text-[11px] text-gray-600 break-all"
                            data-testid="omnichannel-event-shop-ref-{{ $row->id }}">
                            {{ filled($row->shop_ref) ? $row->shop_ref : '—' }}
                        </td>
                        @endif
                        <td class="{{ $td }} text-gray-800"
                            data-testid="omnichannel-event-gudang-{{ $row->id }}">
                            @if($gudangName)
                            <span class="font-medium">{{ $gudangName }}</span>
                            @elseif($gudangUnmapped)
                            <span title="Not mapped to an Aria warehouse">—</span>
                            <span class="block text-[10px] text-gray-400">Not mapped</span>
                            @else
                            —
                            @endif
                        </td>
                        <td class="{{ $td }} text-center">
                            @if($row->signature_ok)
                            <span class="inline-flex rounded-full bg-green-100 px-2 py-0.5 text-[10px] font-semibold text-green-800">ya</span>
                            @else
                            <span class="inline-flex rounded-full bg-red-100 px-2 py-0.5 text-[10px] font-semibold text-red-800">tidak</span>
                            @endif
                        </td>
                        <td class="{{ $td }} text-right">
                            <button type="button"
                                    @click="toggleRow(@js($row->id))"
                                    class="rounded-md border border-gray-300 bg-white px-2 py-1 text-[11px] font-medium text-gray-700 hover:bg-gray-50"
                                    data-testid="omnichannel-event-expand-{{ $row->id }}"
                                    x-text="isRowExpanded(@js($row->id)) ? 'Tutup' : 'Lihat'">
                                Lihat
                            </button>
                        </td>
                    </tr>
                    <tr x-show="isRowExpanded(@js($row->id))" x-cloak class="bg-gray-50">
                        <td colspan="{{ $eventsTableColspan }}" class="px-3 py-3">
                            @if(filled($row->order_ref))
                            @php
                                $eventToOrdersUrl = route('omnichannel.orders.index', array_merge(request()->query(), [
                                    'view' => 'orders',
                                    'order_ref' => $row->order_ref,
                                ]));
                            @endphp
                            <p class="mb-2 text-[11px] text-gray-600" data-testid="omnichannel-event-current-orders-hint">
                                @if($row->channel === 'tiktok')
                                Baris order (SKU × qty) dari TikTok API:
                                @else
                                Detail per order (expand baris):
                                @endif
                                <a href="{{ $eventToOrdersUrl }}" class="font-medium text-blue-700 underline">Current orders</a>
                                @if($row->channel === 'tiktok')
                                untuk order <span class="font-mono">{{ $row->order_ref }}</span>.
                                @else
                                — filter order <span class="font-mono">{{ $row->order_ref }}</span>.
                                @endif
                            </p>
                            @endif
                            <p class="mb-1 text-[10px] font-semibold uppercase tracking-wide text-gray-500">Raw payload (read-only)</p>
                            <p class="mb-2 font-mono text-[11px] text-gray-500 lg:hidden">{{ $payloadPreview }}</p>
                            <pre class="max-h-64 overflow-auto rounded-lg border border-gray-200 bg-white p-3 font-mono text-[11px] leading-relaxed text-gray-800 whitespace-pre-wrap break-all">{{ json_encode($row->payload ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
            @else
            <div class="overflow-x-auto">
        <table class="w-full min-w-[62rem] text-left" data-testid="omnichannel-orders-table">
                <thead class="border-b border-gray-200 bg-gray-50">
                    <tr>
                        <th class="{{ $th }} w-10 text-center" data-testid="omnichannel-awb-select-all">
                            <input type="checkbox"
                                   class="h-4 w-4 rounded border-gray-300 text-blue-600 focus:ring-blue-500"
                                   :checked="allPageSelected()"
                                   @change="toggleSelectAllPage()"
                                   aria-label="Pilih semua di halaman ini">
                        </th>
                        <th class="{{ $th }} w-52">Order</th>
                        <th class="{{ $th }} w-36">Status</th>
                        @if($showProblemColumn)
                        <th class="{{ $th }}">Masalah</th>
                        @endif
                        @if($showQtyPaymentColumns)
                        <th class="{{ $th }} w-20 text-right" data-testid="omnichannel-orders-qty-header">Qty barang</th>
                        <th class="{{ $th }} w-28 text-right" data-testid="omnichannel-orders-payment-header">Bayar pembeli</th>
                        @endif
                        <th class="{{ $th }} w-44">AWB @if($showShippingAgentColumn)<span data-testid="omnichannel-orders-kurir-header">/ Kurir</span>@endif</th>
                        <th class="{{ $th }} w-28">SELL</th>
                        @if($showShopColumn)
                        <th class="{{ $th }} w-32">Shop</th>
                        @endif
                        <th class="{{ $th }} w-40">Gudang</th>
                        <th class="{{ $th }} w-48 text-right">Langkah berikutnya</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($rows as $row)
                    @php
                        $warehouseDisplay = $shopResolver->warehouseDisplayForRow($row, $shopRefToWarehouse, $warehouseNames);
                        $gudangName = $warehouseDisplay['aria_name'];
                        $platformWhLabel = $warehouseDisplay['platform_label'];
                        $gudangUnmapped = $warehouseDisplay['unmapped'];
                        $warehouseRelocationChip = $warehouseRelocationChipsByOrderId[(int) $row->id] ?? null;
                        $detailUrl = route('omnichannel.orders.show', ['channel' => $row->channel, 'orderRef' => $row->order_ref]);
                        $channelDetailPageUrl = OmnichannelChannelOrderDetailUrl::pageUrl(
                            (string) $row->channel,
                            (string) $row->order_ref,
                            $row->commerce_platform ?? null,
                        );
                        $channelLabel = $omnichannelChannelLabel($row);
                        $postSellRow = $postSellByOrderId[$row->id] ?? null;
                        $awbDocumentReady = filled($row->awb_document_ready_at ?? null);
                        $awbDocumentPending = filled($row->awb_document_requested_at ?? null) && ! $awbDocumentReady;

                        // One status per row, in the words of the tabs. Aria's own stage wins, except while it still
                        // says "Siap proses": then the marketplace may already be further (shipped without a scan).
                        $orderDisplayStatus = $statusPresenter->displayStatus($row->channel, $row->order_status);
                        $rowWorkflowStatus = (string) ($row->workflow_status ?? '');
                        $rowWorkflowLabel = $rowWorkflowStatus !== '' ? MarketplaceChannelOrderWorkflowStatus::label($rowWorkflowStatus) : null;
                        // An order that waits for payment already holds its stock: its label stands out in every tab.
                        $rowWaitsForPayment = $rowWorkflowStatus === MarketplaceChannelOrderWorkflowStatus::UNPAID;
                        $rowStatusLabel = $rowWorkflowLabel;
                        $rowStatusFromOps = false;
                        $rowSubStageLabel = null;
                        if ($rowWorkflowStatus === '' || $rowWorkflowStatus === MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS) {
                            $orderOpsBucketLabel = $opsBucketService?->rowOpsBucketChipLabel($row);
                            if (filled($orderOpsBucketLabel) && ($rowWorkflowLabel === null || isset($laterStageTitles[$orderOpsBucketLabel]))) {
                                $rowStatusLabel = $orderOpsBucketLabel;
                                $rowStatusFromOps = true;
                            } elseif (filled($orderOpsBucketLabel) && $orderOpsBucketLabel !== $rowWorkflowLabel) {
                                $rowSubStageLabel = $orderOpsBucketLabel;
                            }
                        }
                        // TikTok / Tokopedia stay in the Siap proses queue until the scan, also after the courier has the
                        // parcel: the row then says where the parcel is, and the problem says what Aria still misses.
                        if (! $rowStatusFromOps
                            && ($rowWorkflowStatus === '' || $rowWorkflowStatus === MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS)
                            && MarketplaceOrderShippedEvidence::statusIsShipped((string) $row->channel, $row->order_status)) {
                            $rowStatusKey = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($row->order_status);
                            $shippedStageTitle = $rowStatusKey === 'TO_RETURN' ? null : $opsBucketService?->cardTitle(
                                $rowStatusKey === 'COMPLETED'
                                    ? MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED
                                    : MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT,
                            );
                            if (filled($shippedStageTitle)) {
                                $rowStatusLabel = $shippedStageTitle;
                                $rowStatusFromOps = true;
                                $rowSubStageLabel = null;
                            }
                        }
                        $rowStatusTestId = match (true) {
                            $rowStatusFromOps => 'omnichannel-order-ops-chip',
                            $rowStatusLabel !== null => 'omnichannel-order-workflow-chip',
                            default => 'omnichannel-order-status',
                        };
                        $rowStatusLabel ??= $orderDisplayStatus;
                        // The AWB column already says "AWB ready" / "Menunggu label": no second copy under the status, and
                        // no "Perlu scan AWB" while the first label is still on its way.
                        $awbChipLabel = match (true) {
                            (int) ($row->awb_printed_by ?? 0) > 0 => null,
                            $awbDocumentReady => 'AWB ready',
                            $awbDocumentPending => 'Menunggu label',
                            default => null,
                        };
                        $awbLabelNeverPrinted = $awbChipLabel === 'Menunggu label' && blank($row->awb_printed_at ?? null);
                        if ($rowSubStageLabel !== null && ($rowSubStageLabel === $awbChipLabel || $awbLabelNeverPrinted)) {
                            $rowSubStageLabel = null;
                        }
                        // Waiting for the scan usually lasts a day (ari, 2027-01-02): the row says how long, amber after that.
                        $rowScanWaitSince = $opsBucketService?->waitingForScanSince($row);
                        $rowScanWaitLate = $rowScanWaitSince !== null && MarketplaceChannelOrderOpsBucket::waitingForScanIsLate($rowScanWaitSince);
                        $rowScanWaitTitle = $rowScanWaitSince === null ? '' : ($rowScanWaitLate
                            ? 'Sudah lebih dari 1 hari menunggu scan. Cek paketnya: masih di gudang, sudah diambil kurir, atau dibatalkan? '
                            : '').'Menunggu scan sejak '.$rowScanWaitSince->format('d/m/Y H:i').'.';
                        // A status is only as good as its date: an order that went quiet may be long cancelled.
                        $statusHeardAt = MarketplaceOrderStatusCheck::isOpen($row) ? $row->lastHeardAt() : null;

                        $sellState = $postSellRow['state'] ?? (empty($postSellRow['posted']) ? null : 'posted');
                        $sellTxnId = (int) ($postSellRow['posted_transaction_id'] ?? 0);
                        $sellInvoice = trim((string) ($postSellRow['invoice'] ?? ''));
                        $sellReject = $postSellRow['reject_reason']
                            ?? (filled($row->post_sell_block_reason ?? null) ? (string) $row->post_sell_block_reason : null);
                        $sellTxnUrl = $sellTxnId > 0 ? route('transactions.show', $sellTxnId) : null;
                        $sellHasRecord = in_array($sellState, ['posted', 'linked', 'jubelio_queue'], true);

                        $rowErrorMessage = filled($row->error_status ?? null) ? trim((string) ($row->error_message ?? '')) : '';
                        $rowFlags = $rowActionFlags[(int) $row->id] ?? [];
                        $rowFinishOffered = isset($finishButtonRowIds[(int) $row->id]);
                        $buyerCancelActive = $buyerCancellationService->qualifies($row);
                        $rowNextStep = $buyerCancelActive ? null : OmnichannelOrderRowNextStep::for(
                            $row->error_status ?? null,
                            (bool) ($rowFlags['handoff'] ?? false),
                            (bool) ($rowFlags['awb_requestable'] ?? false),
                            $rowFinishOffered,
                        );
                        // "Tandai selesai" is always on the row: as its main button when nothing else applies, otherwise under it.
                        $rowFinishUnderStep = $rowFinishOffered && ($rowNextStep['action'] ?? null) !== OmnichannelOrderRowNextStep::FINISH;
                        $rowQuietButtonClass = 'rounded-md border border-gray-200 bg-white px-2 py-0.5 text-[10px] font-medium text-gray-600 hover:bg-gray-50 hover:text-gray-900 disabled:cursor-not-allowed disabled:opacity-50';
                        $rowPrimaryButtonClass = 'rounded-md border border-indigo-600 bg-indigo-600 px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-50';
                        $rowSecondaryButtonClass = 'rounded-md border border-gray-300 bg-white px-2.5 py-1 text-[11px] font-semibold text-gray-800 hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-50';
                        $rowInfoLabelClass = 'text-[10px] font-semibold uppercase tracking-wide text-gray-500';
                    @endphp
                    <tr class="hover:bg-gray-50/80" data-testid="omnichannel-order-row-{{ $row->id }}">
                        <td class="{{ $td }} text-center">
                            <input type="checkbox"
                                   class="h-4 w-4 rounded border-gray-300 text-blue-600 focus:ring-blue-500 disabled:cursor-not-allowed disabled:opacity-40"
                                   data-testid="omnichannel-awb-row-{{ $row->id }}"
                                   :checked="isRowSelected(@js($row->channel), @js($row->order_ref))"
                                   @change="toggleRowSelection(@js($row->channel), @js($row->order_ref))"
                                   x-bind:disabled="!rowBulkSelectable(rowFromPage(@js($row->channel), @js($row->order_ref)))"
                                   x-bind:title="rowCheckboxTitle(@js($row->channel), @js($row->order_ref))"
                                   aria-label="Pilih order {{ $row->order_ref }}">
                        </td>
                        <td class="{{ $td }}">
                            <div class="flex items-start gap-2">
                                <button type="button"
                                        @click="toggleRowInfo(@js($row->channel), @js($row->order_ref))"
                                        class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-md border border-gray-300 bg-white text-gray-600 hover:bg-gray-50"
                                        :class="isRowInfoOpen(@js($row->channel), @js($row->order_ref)) ? 'bg-gray-100 text-gray-900' : ''"
                                        :aria-expanded="isRowInfoOpen(@js($row->channel), @js($row->order_ref)) ? 'true' : 'false'"
                                        aria-label="Penjelasan order {{ $row->order_ref }}"
                                        title="Penjelasan, waktu dan aksi lain"
                                        data-testid="omnichannel-order-info-toggle-{{ $row->id }}">
                                    <svg class="h-3.5 w-3.5 transition-transform"
                                         :class="isRowInfoOpen(@js($row->channel), @js($row->order_ref)) ? 'rotate-90' : ''"
                                         viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 4l4 4-4 4"/></svg>
                                </button>
                                <div class="min-w-0">
                                    <div class="break-all text-[11px] font-semibold">
                                        @if($channelDetailPageUrl)
                                        <a href="{{ $channelDetailPageUrl }}"
                                           class="text-blue-700 hover:underline"
                                           data-testid="omnichannel-order-ref-link-{{ $row->id }}">{{ $row->order_ref }}</a>
                                        @else
                                        {{ $row->order_ref }}
                                        @endif
                                    </div>
                                    <div class="text-[10px] leading-snug text-gray-500">
                                        {{ $channelLabel }}@if($row->marketplace_ordered_at) · <span title="Tanggal order di marketplace (bukan waktu webhook Aria)">{{ $row->marketplace_ordered_at->format('d/m/Y') }}</span>@endif
                                    </div>
                                    @if($showListQtyPaymentColumns && ! $showQtyPaymentColumns && (($row->order_line_qty_total ?? null) !== null || ($row->order_payment_received ?? null) !== null))
                                    <div class="text-[10px] leading-snug text-gray-600">
                                        @if(($row->order_line_qty_total ?? null) !== null)
                                        <span class="tabular-nums" title="Qty barang" data-testid="omnichannel-order-line-qty-{{ $row->id }}">{{ (int) $row->order_line_qty_total }} barang</span>
                                        @endif
                                        @if(($row->order_payment_received ?? null) !== null)
                                        @if(($row->order_line_qty_total ?? null) !== null) · @endif
                                        <span class="tabular-nums" title="Bayar pembeli" data-testid="omnichannel-order-payment-received-{{ $row->id }}">{{ format_table_currency((float) $row->order_payment_received, 'Rp ', 0) }}</span>
                                        @endif
                                    </div>
                                    @endif
                                </div>
                            </div>
                        </td>
                        <td class="{{ $td }}">
                            <span @class([
                                      'rounded-full bg-fuchsia-100 px-1.5 py-0.5 text-[10px] font-semibold text-fuchsia-900' => $rowWaitsForPayment,
                                      'font-semibold text-gray-900' => ! $rowWaitsForPayment,
                                  ])
                                  @if($rowWaitsForPayment) title="Menunggu pembayaran pembeli. Stok yang dipesan order ini ada di On-order items, filter Belum dibayar."
                                  @else title="Status di marketplace: {{ $orderDisplayStatus }}" @endif
                                  data-testid="{{ $rowStatusTestId }}-{{ $row->id }}">{{ $rowStatusLabel }}</span>
                            @if($opsBucketService?->shopeeReturnWithPostedSell($row))
                            <a href="{{ route('omnichannel.returns.index', ['order_ref' => $row->order_ref]) }}"
                               class="ml-1 inline-flex rounded-full bg-orange-100 px-1.5 py-0.5 text-[9px] font-semibold text-orange-900 hover:bg-orange-200"
                               title="Paket dikembalikan pembeli. Verifikasi di halaman Returns saat barang sampai di gudang."
                               data-testid="omnichannel-order-return-chip-{{ $row->id }}">Retur</a>
                            @endif
                            @if($rowSubStageLabel !== null)
                            <div @class([
                                     'text-[10px] leading-snug',
                                     'text-gray-600' => ! $rowScanWaitLate,
                                     'font-semibold text-amber-800' => $rowScanWaitLate,
                                 ])
                                 title="{{ $rowScanWaitSince !== null ? $rowScanWaitTitle : 'Langkah AWB di Siap proses' }}"
                                 data-testid="omnichannel-order-ops-chip-{{ $row->id }}">{{ $rowSubStageLabel }}@if($rowScanWaitSince !== null) · <span data-testid="omnichannel-order-scan-wait-{{ $row->id }}">{{ $scanWaitText($rowScanWaitSince) }}</span>@endif</div>
                            @elseif($rowScanWaitSince !== null)
                            {{-- The label above or the AWB column already names the step: only the wait is added. --}}
                            <div @class([
                                     'text-[10px] leading-snug',
                                     'text-gray-600' => ! $rowScanWaitLate,
                                     'font-semibold text-amber-800' => $rowScanWaitLate,
                                 ])
                                 title="{{ $rowScanWaitTitle }}"
                                 data-testid="omnichannel-order-scan-wait-{{ $row->id }}">Menunggu {{ $scanWaitText($rowScanWaitSince) }}</div>
                            @endif
                            @if(! $showProblemColumn && filled($row->error_status ?? null))
                            {{-- Outside the Error tab the problem is a chip under the status; its text is behind the arrow. --}}
                            <div>
                                <span class="inline-flex rounded-full bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold text-amber-950"
                                      title="{{ $row->error_message ?? '' }}"
                                      data-testid="omnichannel-order-error-chip-{{ $row->id }}">{{ MarketplaceChannelOrderWorkflowStatus::errorLabel((string) $row->error_status) }}</span>
                            </div>
                            @endif
                            @if($statusHeardAt !== null)
                            <div @class([
                                     'text-[10px] leading-snug',
                                     'text-gray-500' => $statusHeardAt->gte($statusStaleBefore),
                                     'font-semibold text-amber-800' => $statusHeardAt->lt($statusStaleBefore),
                                 ])
                                 title="Terakhir kali marketplace memberi kabar tentang order ini. Pilih order lalu klik Ambil status terbaru untuk menanyakan lagi."
                                 data-testid="omnichannel-order-status-heard-{{ $row->id }}">per {{ $statusHeardAt->format('d/m/Y H:i') }}@if($statusHeardAt->lt($statusStaleBefore)) · {{ (int) $statusHeardAt->diffInDays(now()) }} hari lalu @endif</div>
                            @elseif($row->last_event_at)
                            <div class="text-[10px] leading-snug text-gray-500" title="Update terakhir dari marketplace">per {{ $row->last_event_at->format('d/m/Y H:i') }}</div>
                            @endif
                        </td>
                        @if($showProblemColumn)
                        <td class="{{ $td }}">
                            @if(filled($row->error_status ?? null))
                            <span class="inline-flex rounded-full bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold text-amber-950"
                                  title="{{ $row->error_message ?? '' }}"
                                  data-testid="omnichannel-order-error-chip-{{ $row->id }}">{{ MarketplaceChannelOrderWorkflowStatus::errorLabel((string) $row->error_status) }}</span>
                            @if($rowErrorMessage !== '')
                            <div class="mt-0.5 max-w-2xl line-clamp-2 text-[10px] leading-snug text-amber-900"
                                 title="{{ $rowErrorMessage }}"
                                 data-testid="omnichannel-order-error-message-{{ $row->id }}">{{ $rowErrorMessage }}</div>
                            @endif
                            @endif
                        </td>
                        @endif
                        @if($showQtyPaymentColumns)
                        <td class="{{ $td }} text-right text-[11px] tabular-nums text-gray-800"
                            data-testid="omnichannel-order-line-qty-{{ $row->id }}">
                            {{ ($row->order_line_qty_total ?? null) !== null ? (int) $row->order_line_qty_total : '—' }}
                        </td>
                        <td class="{{ $td }} whitespace-nowrap text-right text-[11px] tabular-nums text-gray-800"
                            data-testid="omnichannel-order-payment-received-{{ $row->id }}">
                            @if(($row->order_payment_received ?? null) !== null)
                            {{ format_table_currency((float) $row->order_payment_received, 'Rp ', 0) }}
                            @else
                            —
                            @endif
                        </td>
                        @endif
                        <td class="{{ $td }} text-[11px] text-gray-600"
                            data-testid="omnichannel-order-awb-status-{{ $row->id }}">
                            @if((int) ($row->awb_printed_by ?? 0) > 0)
                            <span class="inline-flex rounded-full bg-sky-50 px-1.5 py-0.5 text-[10px] font-medium text-sky-900"
                                  title="AWB diunduh {{ $row->awb_printed_at?->format('Y-m-d H:i:s') ?? '—' }}">
                                Dicetak · {{ $row->awbPrintedBy?->username ?? 'user #'.$row->awb_printed_by }}
                            </span>
                            @elseif($awbDocumentReady)
                            <span class="inline-flex rounded-full bg-emerald-50 px-1.5 py-0.5 text-[10px] font-semibold text-emerald-900"
                                  data-testid="omnichannel-awb-badge-ready"
                                  title="Siap unduh {{ $row->awb_document_ready_at?->format('Y-m-d H:i:s') ?? '—' }}">
                                {{ $awbChipLabel }}
                            </span>
                            @elseif($awbDocumentPending)
                            <span class="inline-flex rounded-full bg-amber-50 px-1.5 py-0.5 text-[10px] font-medium text-amber-900"
                                  data-testid="omnichannel-awb-badge-pending"
                                  title="Diminta {{ $row->awb_document_requested_at?->format('Y-m-d H:i:s') ?? '—' }}">
                                {{ $awbChipLabel }}
                            </span>
                            @else
                            <span class="text-gray-400">—</span>
                            @endif
                            @if($showTrackingNumberColumn && filled($row->tracking_number ?? null))
                            <div class="mt-0.5 break-all text-[10px] text-gray-700"
                                 data-testid="omnichannel-order-tracking-{{ $row->id }}"
                                 title="Nomor resi / tracking kurir">
                                {{ $row->tracking_number }}
                            </div>
                            @endif
                            @if($showShippingAgentColumn && filled($row->shipping_agent ?? null))
                            <div class="mt-0.5 max-w-[10rem] truncate text-[10px] text-gray-500"
                                 title="Kurir: {{ $row->shipping_agent }}"
                                 data-testid="omnichannel-order-shipping-agent-{{ $row->id }}">{{ $row->shipping_agent }}</div>
                            @endif
                        </td>
                        <td class="{{ $td }} text-[11px]" data-testid="omnichannel-order-sell-post-{{ $row->id }}">
                            @if($sellState === 'posted')
                            @if($sellTxnUrl)
                            <a href="{{ $sellTxnUrl }}"
                               class="inline-flex rounded-full bg-emerald-50 px-1.5 py-0.5 text-[10px] font-semibold text-emerald-900 hover:bg-emerald-100"
                               data-testid="omnichannel-order-sell-state-posted-{{ $row->id }}"
                               title="Buka SELL #{{ $sellTxnId }}">Posted</a>
                            @else
                            <span class="inline-flex rounded-full bg-emerald-50 px-1.5 py-0.5 text-[10px] font-semibold text-emerald-900"
                                  data-testid="omnichannel-order-sell-state-posted-{{ $row->id }}">Posted</span>
                            @endif
                            @elseif($sellState === 'linked')
                            @if($sellTxnUrl)
                            <a href="{{ $sellTxnUrl }}"
                               class="inline-flex rounded-full bg-sky-50 px-1.5 py-0.5 text-[10px] font-semibold text-sky-900 hover:bg-sky-100"
                               data-testid="omnichannel-order-sell-state-linked-{{ $row->id }}"
                               title="SELL sudah ada di Aria — buka #{{ $sellTxnId }}">Linked</a>
                            @else
                            <span class="inline-flex rounded-full bg-sky-50 px-1.5 py-0.5 text-[10px] font-semibold text-sky-900"
                                  data-testid="omnichannel-order-sell-state-linked-{{ $row->id }}">Linked</span>
                            @endif
                            @elseif($sellState === 'jubelio_queue')
                            <span class="inline-flex rounded-full bg-violet-50 px-1.5 py-0.5 text-[10px] font-semibold text-violet-900"
                                  data-testid="omnichannel-order-sell-state-jubelio-{{ $row->id }}"
                                  title="Ada di antrian Jubelio, belum ada SELL di transactions">Jubelio queue</span>
                            @elseif($sellState === 'eligible')
                            <span class="inline-flex rounded-full bg-green-50 px-1.5 py-0.5 text-[10px] font-semibold text-green-800"
                                  data-testid="omnichannel-order-sell-state-eligible-{{ $row->id }}">Eligible</span>
                            @elseif($sellState === 'waiting')
                            <span class="inline-flex rounded-full bg-sky-50 px-1.5 py-0.5 text-[10px] font-semibold text-sky-900"
                                  @if($sellReject) title="{{ $sellReject }}" @endif
                                  data-testid="omnichannel-order-sell-state-waiting-{{ $row->id }}">Menunggu</span>
                            @elseif($sellState === 'blocked')
                            <span class="inline-flex rounded-full bg-gray-100 px-1.5 py-0.5 text-[10px] font-semibold text-gray-700"
                                  data-testid="omnichannel-order-sell-state-blocked-{{ $row->id }}"
                                  @if($sellReject) title="{{ $sellReject }}" @endif>Belum ada</span>
                            @else
                            <span class="text-gray-400">—</span>
                            @endif
                            @if($sellHasRecord && $sellInvoice !== '')
                            @if($sellTxnUrl)
                            <a href="{{ route('transactions.index', ['invoice' => $sellInvoice]) }}"
                               class="mt-0.5 block max-w-[7rem] truncate text-[10px] text-blue-700 hover:underline"
                               title="Invoice Aria: {{ $sellInvoice }}"
                               data-testid="omnichannel-order-sell-invoice-{{ $row->id }}">{{ $sellInvoice }}</a>
                            @else
                            <span class="mt-0.5 block max-w-[7rem] truncate text-[10px] text-gray-600"
                                  title="Invoice Aria (belum ada SELL): {{ $sellInvoice }}">{{ $sellInvoice }}</span>
                            @endif
                            @endif
                        </td>
                        @if($showShopColumn)
                        <td class="{{ $td }} text-[11px] text-gray-600 break-all"
                            data-testid="omnichannel-order-shop-ref-{{ $row->id }}">
                            {{ filled($row->shop_ref) ? $row->shop_ref : '—' }}
                        </td>
                        @endif
                        <td class="{{ $td }} text-gray-800"
                            data-testid="omnichannel-order-gudang-{{ $row->id }}">
                            @if($gudangName)
                            <span class="font-medium">{{ $gudangName }}</span>
                            @if(filled($platformWhLabel))
                            <span class="block text-[10px] text-gray-500">{{ $platformWhLabel }}</span>
                            @endif
                            @if(!empty($warehouseRelocationChip['show_chip']))
                            <span class="mt-0.5 inline-block rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium text-amber-900"
                                  title="{{ $warehouseRelocationChip['title'] ?? '' }}"
                                  data-testid="omnichannel-order-gudang-moved-{{ $row->id }}">Gudang pindah</span>
                            @endif
                            @elseif($gudangUnmapped)
                            <span title="Pickup/location belum terpetakan ke gudang Aria">—</span>
                            <span class="block text-[10px] text-gray-400">Not mapped</span>
                            @else
                            <span class="text-gray-500" title="Klik Ambil data atau tunggu cron enrich untuk muat gudang dari detail order">—</span>
                            @endif
                        </td>
                        <td class="{{ $td }} text-right" data-testid="omnichannel-order-next-step-{{ $row->id }}">
                            @if($buyerCancelActive)
                            <div class="flex flex-wrap justify-end gap-1" data-testid="omnichannel-buyer-cancel-actions-{{ $row->id }}">
                                <form method="post" action="{{ route('omnichannel.orders.accept-buyer-cancellation', ['channel' => $row->channel, 'orderRef' => $row->order_ref]) }}"
                                      onsubmit="return confirm('Terima pembatalan pembeli untuk order ini?');">
                                    @csrf
                                    <button type="submit"
                                            class="rounded-md border border-red-200 bg-red-50 px-2 py-1 text-[11px] font-semibold text-red-900 hover:bg-red-100"
                                            data-testid="omnichannel-accept-buyer-cancel-{{ $row->id }}">
                                        Terima pembatalan
                                    </button>
                                </form>
                                <form method="post" action="{{ route('omnichannel.orders.reject-buyer-cancellation', ['channel' => $row->channel, 'orderRef' => $row->order_ref]) }}"
                                      onsubmit="return confirm('Tolak pembatalan dan lanjutkan proses order?');">
                                    @csrf
                                    <button type="submit"
                                            class="rounded-md border border-gray-300 bg-white px-2 py-1 text-[11px] font-semibold text-gray-800 hover:bg-gray-50"
                                            data-testid="omnichannel-reject-buyer-cancel-{{ $row->id }}">
                                        Tolak pembatalan
                                    </button>
                                </form>
                            </div>
                            @elseif($rowNextStep !== null && $rowNextStep['action'] === OmnichannelOrderRowNextStep::FINISH)
                            <button type="button"
                                    @click="finishOneOrder(@js($row->channel), @js($row->order_ref))"
                                    :disabled="markingOrderFinished"
                                    class="{{ $rowSecondaryButtonClass }}"
                                    data-testid="omnichannel-order-finish-{{ $row->id }}">Tandai selesai</button>
                            @elseif($rowNextStep !== null && $rowNextStep['action'] === OmnichannelOrderRowNextStep::DETAIL)
                            <button type="button"
                                    @click="openRowDetail(@js($row->channel), @js($row->order_ref), @js($detailUrl))"
                                    class="{{ $rowSecondaryButtonClass }}"
                                    title="Buka detail order: SKU, stok dan posting manual ada di sana"
                                    data-testid="omnichannel-order-next-step-button-{{ $row->id }}">{{ $rowNextStep['label'] }}</button>
                            @elseif($rowNextStep !== null)
                            <button type="button"
                                    @click="runRowAction(@js($rowNextStep['action']), @js($row->channel), @js($row->order_ref))"
                                    :disabled="rowActionBusy()"
                                    class="{{ $rowNextStep['primary'] ? $rowPrimaryButtonClass : $rowSecondaryButtonClass }}"
                                    data-testid="omnichannel-order-next-step-button-{{ $row->id }}">{{ $rowNextStep['label'] }}</button>
                            @endif
                            @if($rowFinishUnderStep)
                            <div class="mt-1">
                                <button type="button"
                                        @click="finishOneOrder(@js($row->channel), @js($row->order_ref))"
                                        :disabled="markingOrderFinished"
                                        class="{{ $rowQuietButtonClass }}"
                                        title="Lewati semua langkah dan tandai order ini selesai. Aria bertanya dulu."
                                        data-testid="omnichannel-order-finish-{{ $row->id }}">Tandai selesai</button>
                            </div>
                            @endif
                        </td>
                    </tr>
                    {{-- What the row no longer shows: all of it is already loaded with the row, so opening costs no request. --}}
                    <tr x-show="isRowInfoOpen(@js($row->channel), @js($row->order_ref))" x-cloak class="bg-gray-50"
                        data-testid="omnichannel-order-info-{{ $row->id }}">
                        <td colspan="{{ $ordersTableColspan }}" class="px-3 py-3">
                            <div class="flex flex-wrap items-start gap-x-8 gap-y-3 pl-8 text-xs text-gray-800">
                                @if($rowErrorMessage !== '')
                                <div class="min-w-0 max-w-xl flex-1 basis-80">
                                    <p class="{{ $rowInfoLabelClass }}">Kenapa perlu dicek</p>
                                    <p class="mt-0.5 leading-snug">{{ $rowErrorMessage }}</p>
                                </div>
                                @endif
                                @if($sellState !== null)
                                <div class="min-w-0 max-w-sm flex-1 basis-56">
                                    <p class="{{ $rowInfoLabelClass }}">SELL</p>
                                    @if($sellState === 'waiting')
                                    <p class="mt-0.5 leading-snug text-sky-900"
                                       data-testid="omnichannel-order-sell-waiting-reason-{{ $row->id }}">{{ $sellReject }}</p>
                                    @elseif($sellState === 'blocked')
                                    <p class="mt-0.5 break-words leading-snug"
                                       data-testid="omnichannel-order-sell-block-reason-{{ $row->id }}">{{ filled($sellReject) ? $sellReject : 'Belum ada SELL.' }}</p>
                                    @elseif($sellState === 'eligible')
                                    <p class="mt-0.5 leading-snug">Siap diposting.</p>
                                    @endif
                                    @if($sellHasRecord)
                                    @if(! empty($postSellRow['submit_type_label']))
                                    <p class="mt-0.5 leading-snug text-gray-600">{{ $postSellRow['submit_type_label'] }}</p>
                                    @endif
                                    @if($sellTxnId > 0 && $sellTxnUrl)
                                    <a href="{{ $sellTxnUrl }}"
                                       class="mt-0.5 block font-medium text-blue-700 hover:underline"
                                       data-testid="omnichannel-order-sell-txn-link-{{ $row->id }}">SELL #{{ $sellTxnId }}</a>
                                    @elseif($sellState === 'jubelio_queue')
                                    <p class="mt-0.5 leading-snug">Ada di antrian Jubelio, belum ada SELL di transactions.</p>
                                    @endif
                                    @endif
                                </div>
                                @endif
                                <div class="min-w-0">
                                    <p class="{{ $rowInfoLabelClass }}">Status di marketplace</p>
                                    <p class="mt-0.5 leading-snug">{{ $orderDisplayStatus }}</p>
                                    @if($rowWorkflowLabel !== null && $rowStatusFromOps)
                                    <p class="mt-0.5 leading-snug text-gray-600">Tahap di Aria: {{ $rowWorkflowLabel }}</p>
                                    @endif
                                </div>
                                <div class="min-w-0">
                                    <p class="{{ $rowInfoLabelClass }}">Waktu</p>
                                    <p class="mt-0.5 whitespace-nowrap leading-snug" title="Tanggal order di marketplace (bukan waktu webhook Aria)">
                                        <span class="text-gray-500">Tgl order</span>
                                        <span data-testid="omnichannel-order-ordered-at-{{ $row->id }}">{{ $row->marketplace_ordered_at?->format('Y-m-d H:i:s') ?? '—' }}</span>
                                    </p>
                                    <p class="whitespace-nowrap leading-snug"><span class="text-gray-500">Update terakhir</span> {{ $row->last_event_at?->format('Y-m-d H:i:s') ?? '—' }}</p>
                                    <p class="whitespace-nowrap leading-snug"><span class="text-gray-500">Pertama diterima</span> {{ $row->first_received_at?->format('Y-m-d H:i:s') ?? '—' }}</p>
                                    @if($rowScanWaitSince !== null)
                                    <p class="whitespace-nowrap leading-snug"><span class="text-gray-500">Menunggu scan sejak</span> {{ $rowScanWaitSince->format('Y-m-d H:i:s') }}</p>
                                    @endif
                                </div>
                                <div class="flex basis-full flex-wrap gap-2">
                                    <button type="button"
                                            @click="toggleDetail(@js($row->channel), @js($row->order_ref), @js($detailUrl))"
                                            class="{{ $rowSecondaryButtonClass }}"
                                            data-testid="omnichannel-order-expand-{{ $row->id }}">
                                        <span x-text="isExpanded(@js($row->channel), @js($row->order_ref)) ? 'Tutup detail' : 'Detail lengkap'">Detail lengkap</span>
                                    </button>
                                    @if($rowFlags['status_checkable'] ?? false)
                                    <button type="button"
                                            @click="runRowAction('status', @js($row->channel), @js($row->order_ref))"
                                            :disabled="rowActionBusy()"
                                            class="{{ $rowSecondaryButtonClass }}"
                                            title="Tanya marketplace apa status order ini sekarang"
                                            data-testid="omnichannel-order-refresh-status-{{ $row->id }}">Ambil status terbaru</button>
                                    @endif
                                </div>
                            </div>
                        </td>
                    </tr>
                    <tr x-show="isExpanded(@js($row->channel), @js($row->order_ref))" x-cloak class="bg-gray-50">
                        <td colspan="{{ $ordersTableColspan }}" class="p-0">
                            <template x-if="isLoading(@js($row->channel), @js($row->order_ref))">
                                <p class="p-4 text-xs text-gray-500">Memuat detail…</p>
                            </template>
                            <div x-show="!isLoading(@js($row->channel), @js($row->order_ref))"
                                 x-html="detailFor(@js($row->channel), @js($row->order_ref))"></div>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
            @endif
        </div>
        @if($rows->hasPages())
        <div class="border-t border-gray-100 px-3 py-3">
            {{ $rows->links() }}
        </div>
        @endif
    </div>
    @endif

    @if(! $isEventsView && ($canMarkFinished ?? false))
    {{-- One dialog for the page: "Tandai selesai" on a row opens it for that order. --}}
    <div x-show="finishDialogOpen()" x-cloak
         class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
         @click.self="closeFinishDialog()"
         @keydown.escape.window="closeFinishDialog()"
         data-testid="omnichannel-finish-dialog">
        <div class="w-full max-w-lg rounded-xl border border-gray-200 bg-white p-5 shadow-xl"
             role="dialog" aria-modal="true" aria-labelledby="omnichannel-finish-dialog-title">
            <h2 id="omnichannel-finish-dialog-title" class="text-base font-semibold text-gray-900">
                Tandai selesai: order <span class="break-all" x-text="finishDialogOrderRef()" data-testid="omnichannel-finish-dialog-order"></span>
            </h2>
            <p class="mt-1 text-sm text-gray-600">
                Semua langkah dilewati dan order dianggap selesai. Aria tidak memposting SELL atau retur.
            </p>
            <p class="mt-4 text-[10px] font-semibold uppercase tracking-wide text-gray-500">Pastikan salah satu ini benar</p>
            <ul class="mt-1.5 space-y-1.5 text-sm">
                <li class="flex items-center justify-between gap-3 rounded-lg border px-3 py-2"
                    :class="finishDialogCheckClass(finishDialogCancelled())"
                    data-testid="omnichannel-finish-dialog-check-cancelled">
                    <span>1. Order sudah batal</span>
                    <span class="shrink-0 text-xs font-semibold" x-text="finishDialogCancelledText()"></span>
                </li>
                <li class="flex items-center justify-between gap-3 rounded-lg border px-3 py-2"
                    :class="finishDialogCheckClass(finishDialogRecorded())"
                    data-testid="omnichannel-finish-dialog-check-recorded">
                    <span>2. SELL dan/atau retur sudah ada</span>
                    <span class="shrink-0 text-xs font-semibold" x-text="finishDialogRecordedText()"></span>
                </li>
            </ul>
            <p class="mt-3 rounded-lg border px-3 py-2 text-sm leading-snug"
               :class="finishDialogNoteClass()"
               x-text="finishDialogText().note"
               data-testid="omnichannel-finish-dialog-note"></p>
            <div class="mt-4 flex flex-wrap justify-end gap-2">
                <button type="button"
                        x-ref="finishDialogCancel"
                        @click="closeFinishDialog()"
                        class="h-9 rounded-lg border border-gray-300 bg-white px-4 text-sm font-medium text-gray-800 hover:bg-gray-50"
                        data-testid="omnichannel-finish-dialog-cancel">Batal</button>
                <button type="button"
                        @click="confirmFinishDialog()"
                        :disabled="markingOrderFinished"
                        class="h-9 rounded-lg px-4 text-sm font-medium text-white disabled:cursor-not-allowed disabled:opacity-50"
                        :class="finishDialogConfirmClass()"
                        x-text="finishDialogText().confirm"
                        data-testid="omnichannel-finish-dialog-confirm"></button>
            </div>
        </div>
    </div>
    @endif
</div>

@push('scripts')
@include('omnichannel.partials.orders-page-scripts')
@endpush
@endsection