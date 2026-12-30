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
$pageOrderRows = [];
if (! $isEventsView && isset($rows) && $rows !== null) {
    foreach ($rows as $orderRow) {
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
            'mark_finished_eligible' => $markFinishedService->canMarkFinished($orderRow),
            'ops_manually_finished' => filled($orderRow->ops_manually_finished_at ?? null),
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
$listQtyPaymentExtraCols = $showListQtyPaymentColumns ? 2 : 0;
$ordersTableColspan = ($showShopColumn ? 13 : 12) + $listQtyPaymentExtraCols;
$showShippingAgentColumn = ! $isEventsView && Schema::hasColumn('marketplace_channel_orders', 'shipping_agent');
$showAwbStateFilter = ! $isEventsView && \App\Services\Marketplace\OmnichannelAwbStateOrderFilter::columnsAvailable();
$showTrackingNumberColumn = ! $isEventsView && Schema::hasColumn('marketplace_channel_orders', 'tracking_number');
$showTrackingFilter = $showTrackingNumberColumn;
$eventsTableColspan = $showShopColumn ? 10 : 9;
@endphp

<div class="flex flex-col gap-4 p-2 sm:gap-6 sm:p-4"
     data-testid="omnichannel-orders-page"
     x-data="{
         expandedKey: null,
         expandedId: null,
         detailHtml: {},
         loadingKey: null,
         warehouseById: @js($initialWarehouseLabels ?? []),
         warehouseLoadingIds: @js($pendingWarehouseIds ?? []),
         warehouseLabelsUrl: @js($warehouseLabelsUrl ?? ''),
         warehouseLabelsFetchInFlight: false,
         pageRows: @js($pageOrderRows),
         canReprintAwb: @js($canReprintAwb ?? false),
         canMarkFinished: @js($canMarkFinished ?? false),
         awbPrinting: false,
         awbRequesting: false,
         awbMarkingReady: false,
         awbClearingReadyToShip: false,
         markingOrderFinished: false,
         awbRequestSafetyTimer: null,
         selected: {},
         init() {
             this.resetAwbToolbarBusy();
             window.addEventListener('pageshow', () => {
                 this.resetAwbToolbarBusy();
             });
         },
         resetAwbToolbarBusy() {
             if (this.awbRequestSafetyTimer !== null) {
                 window.clearTimeout(this.awbRequestSafetyTimer);
                 this.awbRequestSafetyTimer = null;
             }
             this.awbRequesting = false;
             this.awbPrinting = false;
             this.awbMarkingReady = false;
             this.awbClearingReadyToShip = false;
             this.markingOrderFinished = false;
         },
         rowAwbSelectable(row) {
             return this.canReprintAwb || !row.awb_printed;
         },
         rowCourierHandoffEligible(row) {
             return !!row.courier_handoff_eligible;
         },
         rowBulkSelectable(row) {
             return this.rowAwbSelectable(row) || this.rowCourierHandoffEligible(row);
         },
         rowAwbDownloadable(row) {
             if (!row || !row.awb_ready) {
                 return false;
             }

             return this.canReprintAwb || !row.awb_printed;
         },
         awbDownloadableSelectedCount() {
             return Object.values(this.selected).filter((row) => this.rowAwbDownloadable(row)).length;
         },
         canSubmitAwbDownload() {
             return this.awbDownloadableSelectedCount() > 0;
         },
         rowCheckboxTitle(channel, orderRef) {
             const row = this.rowFromPage(channel, orderRef);
             if (!row || !row.awb_printed || this.canReprintAwb) {
                 return '';
             }
             if (this.rowCourierHandoffEligible(row)) {
                 return 'AWB sudah dicetak — masih bisa tandai diserahkan kurir';
             }

             return 'AWB sudah dicetak — hubungi admin untuk cetak ulang';
         },
         rowMarkReadyEligible(row) {
             return row.channel === 'shopee' && row.awb_requested && !row.awb_scanned;
         },
         rowClearReadyToShipEligible(row) {
             return this.rowCourierHandoffEligible(row);
         },
         rowMarkFinishedEligible(row) {
             return this.canMarkFinished && row.mark_finished_eligible && !row.ops_manually_finished;
         },
         rowKey(channel, orderRef) {
             return channel + ':' + orderRef;
         },
         selectionKey(row) {
             return row.channel + ':' + row.order_ref;
         },
         rowFromPage(channel, orderRef) {
             return this.pageRows.find((row) => row.channel === channel && row.order_ref === orderRef) ?? null;
         },
         isRowSelected(channel, orderRef) {
             const row = this.rowFromPage(channel, orderRef);
             return row ? !!this.selected[this.selectionKey(row)] : false;
         },
         toggleRowSelection(channel, orderRef) {
             const row = this.rowFromPage(channel, orderRef);
             if (!row || !this.rowBulkSelectable(row)) {
                 return;
             }
             const k = this.selectionKey(row);
             if (this.selected[k]) {
                 delete this.selected[k];
             } else {
                 this.selected[k] = row;
             }
         },
         selectedCount() {
             return Object.keys(this.selected).length;
         },
         selectablePageRows() {
             return this.pageRows.filter((row) => this.rowBulkSelectable(row));
         },
         allPageSelected() {
             const selectable = this.selectablePageRows();
             if (selectable.length === 0) {
                 return false;
             }
             return selectable.every((row) => this.isRowSelected(row.channel, row.order_ref));
         },
         toggleSelectAllPage() {
             const selectable = this.selectablePageRows();
             if (this.allPageSelected()) {
                 selectable.forEach((row) => delete this.selected[this.selectionKey(row)]);
             } else {
                 selectable.forEach((row) => { this.selected[this.selectionKey(row)] = row; });
             }
         },
         appendAwbRowsToForm(form, rowFilter) {
             form.querySelectorAll('[data-awb-dynamic]').forEach((el) => el.remove());
             let rows = Object.values(this.selected);
             if (typeof rowFilter === 'function') {
                 rows = rows.filter((row) => rowFilter(row));
             }
             rows = rows.sort((a, b) => {
                 const left = (a.channel ?? '') + ':' + (a.order_ref ?? '');
                 const right = (b.channel ?? '') + ':' + (b.order_ref ?? '');

                 return left.localeCompare(right);
             });
             if (rows.length === 0) {
                 alert('Pilih minimal satu baris order.');
                 return false;
             }
             rows.forEach((row, index) => {
                 ['channel', 'order_ref', 'shop_ref'].forEach((field) => {
                     const input = document.createElement('input');
                     input.type = 'hidden';
                     input.name = 'rows[' + index + '][' + field + ']';
                     input.value = row[field] ?? '';
                     input.setAttribute('data-awb-dynamic', '1');
                     form.appendChild(input);
                 });
             });
             return true;
         },
         submitAwbRequest(e) {
             e.preventDefault();
             const form = this.$refs.awbRequestForm;
             if (!form || !this.appendAwbRowsToForm(form)) {
                 return;
             }
             this.resetAwbToolbarBusy();
             this.awbRequesting = true;
             if (this.awbRequestSafetyTimer !== null) {
                 window.clearTimeout(this.awbRequestSafetyTimer);
             }
             this.awbRequestSafetyTimer = window.setTimeout(() => {
                 this.awbRequesting = false;
                 this.awbRequestSafetyTimer = null;
             }, 120000);
             form.submit();
         },
         parseContentDispositionFilename(disposition) {
             if (!disposition) {
                 return null;
             }
             const utfMatch = /filename\*=UTF-8''([^;]+)/i.exec(disposition);
             if (utfMatch && utfMatch[1]) {
                 try {
                     return decodeURIComponent(utfMatch[1].trim());
                 } catch (e) {
                     return utfMatch[1].trim();
                 }
             }
             const plainMatch = /filename="?([^";\n]+)"?/i.exec(disposition);
             return plainMatch && plainMatch[1] ? plainMatch[1].trim() : null;
         },
         triggerBlobDownload(blob, filename) {
             const url = URL.createObjectURL(blob);
             const link = document.createElement('a');
             link.href = url;
             link.download = filename;
             link.rel = 'noopener';
             document.body.appendChild(link);
             link.click();
             link.remove();
             window.setTimeout(() => URL.revokeObjectURL(url), 1000);
         },
         async submitAwbDownload(e) {
             e.preventDefault();
             const form = this.$refs.awbDownloadForm;
             const downloadable = (row) => this.rowAwbDownloadable(row);
             if (!form || !this.appendAwbRowsToForm(form, downloadable)) {
                 return;
             }
             const skipped = Object.values(this.selected).length - this.awbDownloadableSelectedCount();
             if (skipped > 0) {
                 const ok = confirm(
                     skipped + ' baris terpilih bukan unduhan AWB (belum siap / sudah cetak) — hanya yang bisa diunduh yang dikirim. Lanjut?',
                 );
                 if (!ok) {
                     return;
                 }
             }
             this.awbPrinting = true;
             try {
                 const res = await fetch(form.action, {
                     method: 'POST',
                     body: new FormData(form),
                     headers: {
                         'X-Requested-With': 'XMLHttpRequest',
                         'Accept': 'application/pdf, application/zip, application/octet-stream',
                     },
                     credentials: 'same-origin',
                     redirect: 'manual',
                 });
                 if (res.type === 'opaqueredirect' || (res.status >= 300 && res.status < 400)) {
                     const location = res.headers.get('Location');
                     window.location.href = location || window.location.href;
                     return;
                 }
                 const contentType = (res.headers.get('content-type') || '').toLowerCase();
                 const isFile = res.ok && (
                     contentType.includes('application/pdf')
                     || contentType.includes('application/zip')
                     || contentType.includes('application/octet-stream')
                 );
                 if (isFile) {
                     const blob = await res.blob();
                     let filename = this.parseContentDispositionFilename(res.headers.get('content-disposition'));
                     if (!filename) {
                         filename = contentType.includes('zip') ? 'omnichannel-awb.zip' : 'omnichannel-awb.pdf';
                     }
                     this.triggerBlobDownload(blob, filename);
                     window.location.reload();
                     return;
                 }
                 if (!res.ok) {
                     alert('Gagal mengunduh AWB. Coba lagi atau pilih lebih sedikit order.');
                     this.awbPrinting = false;
                     return;
                 }
                 window.location.reload();
             } catch (err) {
                 alert('Gagal mengunduh AWB. Coba lagi atau pilih lebih sedikit order.');
                 this.awbPrinting = false;
             }
         },
         submitMarkAwbReady(e) {
             e.preventDefault();
             const form = this.$refs.awbMarkReadyForm;
             if (!form || !this.appendAwbRowsToForm(form)) {
                 return;
             }
             const rows = Object.values(this.selected);
             const notEligible = rows.filter((row) => !this.rowMarkReadyEligible(row));
             if (notEligible.length > 0) {
                 const ok = confirm(
                     notEligible.length + ' order tidak memenuhi syarat (Shopee, sudah Minta AWB, belum discan) — akan dilewati. Lanjut?',
                 );
                 if (!ok) {
                     return;
                 }
             }
             if (!confirm('Lewati scan barcode dan pindahkan order terpilih ke Siap kirim?')) {
                 return;
             }
             this.awbMarkingReady = true;
             form.submit();
         },
         submitClearReadyToShip(e) {
             e.preventDefault();
             const form = this.$refs.awbClearReadyForm;
             if (!form || !this.appendAwbRowsToForm(form)) {
                 return;
             }
             const rows = Object.values(this.selected);
             const notEligible = rows.filter((row) => !this.rowClearReadyToShipEligible(row));
             if (notEligible.length > 0) {
                 const ok = confirm(
                     notEligible.length + ' order tidak didukung untuk penyerahan kurir (batal/belum bayar) — akan dilewati. Lanjut?',
                 );
                 if (!ok) {
                     return;
                 }
             }
             if (!confirm('Tandai terpilih sudah diserahkan kurir dan keluarkan dari Siap kirim?')) {
                 return;
             }
             this.awbClearingReadyToShip = true;
             form.submit();
         },
         submitMarkOrderFinished(e) {
             e.preventDefault();
             const form = this.$refs.markOrderFinishedForm;
             if (!form || !this.appendAwbRowsToForm(form)) {
                 return;
             }
             const rows = Object.values(this.selected);
             const notEligible = rows.filter((row) => !this.rowMarkFinishedEligible(row));
             if (notEligible.length > 0) {
                 const ok = confirm(
                     notEligible.length + ' order tidak memenuhi syarat tandai selesai — akan dilewati. Lanjut?',
                 );
                 if (!ok) {
                     return;
                 }
             }
             if (!confirm('Tandai terpilih selesai tanpa posting retur dan keluarkan dari antrian aktif?')) {
                 return;
             }
             this.markingOrderFinished = true;
             form.submit();
         },
         async toggleDetail(channel, orderRef, url) {
             const key = this.rowKey(channel, orderRef);
             if (this.expandedKey === key) {
                 this.expandedKey = null;
                 return;
             }
             this.expandedKey = key;
             if (this.detailHtml[key]) {
                 return;
             }
             this.loadingKey = key;
             try {
                 const res = await fetch(url, {
                     headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
                 });
                 if (!res.ok) {
                     this.detailHtml[key] = '<p class=\'p-3 text-xs text-red-600\'>Gagal memuat detail.</p>';
                     return;
                 }
                 this.detailHtml[key] = await res.text();
             } catch (e) {
                 this.detailHtml[key] = '<p class=\'p-3 text-xs text-red-600\'>Gagal memuat detail.</p>';
             } finally {
                 this.loadingKey = null;
             }
         },
         isExpanded(channel, orderRef) {
             return this.expandedKey === this.rowKey(channel, orderRef);
         },
         isLoading(channel, orderRef) {
             return this.loadingKey === this.rowKey(channel, orderRef);
         },
         detailFor(channel, orderRef) {
             return this.detailHtml[this.rowKey(channel, orderRef)] ?? '';
         },
         toggleRow(id) {
             this.expandedId = this.expandedId === id ? null : id;
         },
         isRowExpanded(id) {
             return this.expandedId === id;
         },
         warehouseLabel(orderId) {
             const key = String(orderId);
             return this.warehouseById[key] ?? this.warehouseById[orderId] ?? null;
         },
         warehouseIdMatches(storedId, orderId) {
             return Number(storedId) === Number(orderId);
         },
         warehousePending(orderId) {
             return this.warehouseLoadingIds.some((id) => this.warehouseIdMatches(id, orderId));
         },
         clearWarehouseLoadingForIds(batchIds) {
             const requested = new Set(batchIds.map((id) => String(id)));
             this.warehouseLoadingIds = this.warehouseLoadingIds.filter((id) => !requested.has(String(id)));
         },
         warehouseAriaName(orderId) {
             const row = this.warehouseLabel(orderId);
             return row && row.aria_name ? row.aria_name : null;
         },
         warehouseUnmapped(orderId) {
             const row = this.warehouseLabel(orderId);
             return row ? !!row.unmapped : false;
         },
         async hydrateWarehouseLabels() {
             if (@js($isEventsView) || this.warehouseLoadingIds.length === 0 || !this.warehouseLabelsUrl) {
                 return;
             }
             if (this.warehouseLabelsFetchInFlight) {
                 return;
             }
             const ids = this.warehouseLoadingIds.slice();
             this.warehouseLabelsFetchInFlight = true;
             try {
                 const res = await fetch(this.warehouseLabelsUrl, {
                     method: 'POST',
                     headers: {
                         'Content-Type': 'application/json',
                         'Accept': 'application/json',
                         'X-Requested-With': 'XMLHttpRequest',
                         'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.getAttribute('content') ?? '',
                     },
                     body: JSON.stringify({ ids }),
                 });
                 if (!res.ok) {
                     return;
                 }
                 const data = await res.json();
                 if (!data.labels || typeof data.labels !== 'object') {
                     return;
                 }
                 for (const [id, label] of Object.entries(data.labels)) {
                     this.warehouseById[String(id)] = label;
                 }
                 this.clearWarehouseLoadingForIds(ids);
             } catch (e) {
                 /* keep spinners; maintainer can refresh */
             } finally {
                 this.warehouseLabelsFetchInFlight = false;
             }
         }
     }"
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
        unset($pillQueryBase['ops_bucket'], $pillQueryBase['sell_post'], $pillQueryBase['status']);
        $pillActiveBucket = $activeOpsBucket;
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
                ['bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_ERROR, 'label' => 'Error', 'badge' => null],
                ['bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED, 'label' => 'Siap Proses', 'badge' => 'blue'],
                ['bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL, 'label' => 'Request Batal', 'badge' => 'red'],
                ['bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP, 'label' => 'Siap Kirim', 'badge' => null],
                ['bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT, 'label' => 'Dalam Pengiriman', 'badge' => null],
                ['bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED, 'label' => 'Selesai', 'badge' => null],
                ['bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_CANCELLED, 'label' => 'Dibatalkan', 'badge' => null],
            ] as $pill)
            @php
                $pillHref = route('omnichannel.orders.index', array_merge($pillQueryBase, ['ops_bucket' => $pill['bucket']]));
                $active = $pillIsActive($pill['bucket']);
                $countKey = MarketplaceChannelOrderOpsBucket::workflowBadgeCountKey($pill['bucket']);
            @endphp
            <a href="{{ $pillHref }}"
               data-testid="omnichannel-pill-{{ $pill['bucket'] }}"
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
                    'bg-gray-200 text-gray-800' => $pill['badge'] === 'gray',
                ])>{{ number_format($workflowBadgeCounts[$countKey] ?? 0) }}</span>
                @endif
            </a>
            @endforeach
        </div>
        <div class="flex shrink-0 flex-wrap items-center gap-2 text-xs text-gray-600">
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
            @if($canMarkFinished ?? false)
            <div class="border-t border-gray-200 pt-2" data-testid="omnichannel-mark-finished-toolbar">
                <p class="mb-2 text-xs text-gray-600">
                    <span class="font-medium text-gray-800">Tutup manual</span>
                    — retur/batal tanpa alur native (mis. Shopee TO_RETURN); tidak memposting stok.
                </p>
                <form method="post"
                      action="{{ route('omnichannel.orders.bulk-mark-finished') }}"
                      x-ref="markOrderFinishedForm">
                    @csrf
                    <button type="button"
                            @click="submitMarkOrderFinished($event)"
                            class="{{ $formControlClassSm }} border-gray-600 bg-gray-700 px-3 font-semibold text-white hover:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-50"
                            data-testid="omnichannel-mark-finished-button"
                            :disabled="selectedCount() === 0 || markingOrderFinished"
                            title="Status retur yang memblokir antrian — tanpa posting RETURN">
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
        <table class="w-full min-w-[50rem] text-left" data-testid="omnichannel-orders-table">
                <thead class="border-b border-gray-200 bg-gray-50">
                    <tr>
                        <th class="{{ $th }} w-10 text-center" data-testid="omnichannel-awb-select-all">
                            <input type="checkbox"
                                   class="h-4 w-4 rounded border-gray-300 text-blue-600 focus:ring-blue-500"
                                   :checked="allPageSelected()"
                                   @change="toggleSelectAllPage()"
                                   aria-label="Pilih semua di halaman ini">
                        </th>
                        <th class="{{ $th }} w-12"></th>
                        <th class="{{ $th }} w-24">channel</th>
                        <th class="{{ $th }}">order_ref</th>
                        @if($showListQtyPaymentColumns)
                        <th class="{{ $th }} w-16 text-right" data-testid="omnichannel-orders-qty-header">Qty barang</th>
                        <th class="{{ $th }} w-28 text-right" data-testid="omnichannel-orders-payment-header">Bayar pembeli</th>
                        @endif
                        <th class="{{ $th }} w-28">status</th>
                        <th class="{{ $th }} w-32">AWB</th>
                        @if($showShippingAgentColumn)
                        <th class="{{ $th }} w-24" data-testid="omnichannel-orders-kurir-header">Kurir</th>
                        @endif
                        <th class="{{ $th }} w-28">SELL</th>
                        @if($showShopColumn)
                        <th class="{{ $th }} w-32">Shop</th>
                        @endif
                        <th class="{{ $th }} w-36">Aria warehouse</th>
                        <th class="{{ $th }} w-36" title="Tanggal order di marketplace (bukan waktu webhook Aria)">Tgl order</th>
                        <th class="{{ $th }} w-36">last_event</th>
                        <th class="{{ $th }} w-36">first_received</th>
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
                        $awbRow = [
                            'channel' => (string) $row->channel,
                            'order_ref' => (string) $row->order_ref,
                            'shop_ref' => (string) ($row->shop_ref ?? ''),
                            'awb_printed' => filled($row->awb_printed_at ?? null),
                            'awb_ready' => filled($row->awb_document_ready_at ?? null),
                            'awb_pending' => filled($row->awb_document_requested_at ?? null)
                                && blank($row->awb_document_ready_at ?? null),
                            'awb_scanned' => filled($row->awb_scanned_at ?? null),
                            'awb_requested' => filled($row->awb_document_requested_at ?? null)
                                || filled($row->awb_document_ready_at ?? null),
                        ];
                        $awbAlreadyPrinted = filled($row->awb_printed_at ?? null);
                        $awbDocumentReady = filled($row->awb_document_ready_at ?? null);
                        $awbDocumentPending = filled($row->awb_document_requested_at ?? null) && ! $awbDocumentReady;
                    @endphp
                    <tr class="hover:bg-gray-50/80">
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
                            <button type="button"
                                    @click="toggleDetail(@js($row->channel), @js($row->order_ref), @js($detailUrl))"
                                    class="rounded-md border border-gray-300 bg-white px-2 py-1 text-[11px] font-medium text-gray-700 hover:bg-gray-50"
                                    data-testid="omnichannel-order-expand-{{ $row->id }}">
                                <span x-text="isExpanded(@js($row->channel), @js($row->order_ref)) ? 'Tutup' : 'Detail'">Detail</span>
                            </button>
                        </td>
                        <td class="{{ $td }}">{{ $channelLabel }}</td>
                        <td class="{{ $td }} font-mono text-[11px] break-all">
                            @if($channelDetailPageUrl)
                            <a href="{{ $channelDetailPageUrl }}"
                               class="font-medium text-blue-700 hover:underline"
                               data-testid="omnichannel-order-ref-link-{{ $row->id }}">{{ $row->order_ref }}</a>
                            @else
                            {{ $row->order_ref }}
                            @endif
                        </td>
                        @if($showListQtyPaymentColumns)
                        <td class="{{ $td }} text-right tabular-nums text-gray-800"
                            data-testid="omnichannel-order-line-qty-{{ $row->id }}">
                            {{ isset($row->order_line_qty_total) && $row->order_line_qty_total !== null ? (int) $row->order_line_qty_total : '—' }}
                        </td>
                        <td class="{{ $td }} text-right tabular-nums text-gray-800"
                            data-testid="omnichannel-order-payment-received-{{ $row->id }}">
                            @if(isset($row->order_payment_received) && $row->order_payment_received !== null)
                            {{ format_table_currency((float) $row->order_payment_received, 'Rp ', 0) }}
                            @else
                            —
                            @endif
                        </td>
                        @endif
                        <td class="{{ $td }}">
                            @php
                                $orderDisplayStatus = $statusPresenter->displayStatus($row->channel, $row->order_status);
                                $orderOpsBucketLabel = $opsBucketService?->rowOpsBucketChipLabel($row);
                            @endphp
                            <span class="text-gray-800">{{ $orderDisplayStatus }}</span>
                            @if(filled($row->workflow_status ?? null))
                            <span class="ml-1 inline-flex rounded-full bg-slate-100 px-1.5 py-0.5 text-[9px] font-medium text-slate-700"
                                  data-testid="omnichannel-order-workflow-chip-{{ $row->id }}">{{ MarketplaceChannelOrderWorkflowStatus::label((string) $row->workflow_status) }}</span>
                            @endif
                            @if($orderOpsBucketLabel && (! filled($row->workflow_status ?? null) || (string) $row->workflow_status === MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS))
                            <span class="ml-1 inline-flex rounded-full bg-gray-100 px-1.5 py-0.5 text-[9px] font-medium uppercase tracking-wide text-gray-500"
                                  title="Ops queue bucket"
                                  data-testid="omnichannel-order-ops-chip-{{ $row->id }}">{{ $orderOpsBucketLabel }}</span>
                            @endif
                            @if(filled($row->error_status ?? null))
                            <span class="ml-1 inline-flex rounded-full bg-amber-100 px-1.5 py-0.5 text-[9px] font-semibold text-amber-950"
                                  title="{{ $row->error_message ?? '' }}"
                                  data-testid="omnichannel-order-error-chip-{{ $row->id }}">{{ MarketplaceChannelOrderWorkflowStatus::errorLabel((string) $row->error_status) }}</span>
                            @endif
                            @php
                                $buyerCancelActive = app(\App\Services\Marketplace\OmnichannelBuyerCancellationResponseService::class)->qualifies($row);
                            @endphp
                            @if($buyerCancelActive)
                            <div class="mt-1.5 flex flex-wrap gap-1" data-testid="omnichannel-buyer-cancel-actions-{{ $row->id }}">
                                <form method="post" action="{{ route('omnichannel.orders.accept-buyer-cancellation', ['channel' => $row->channel, 'orderRef' => $row->order_ref]) }}"
                                      onsubmit="return confirm('Terima pembatalan pembeli untuk order ini?');">
                                    @csrf
                                    <button type="submit"
                                            class="rounded-md border border-red-200 bg-red-50 px-2 py-0.5 text-[10px] font-semibold text-red-900 hover:bg-red-100"
                                            data-testid="omnichannel-accept-buyer-cancel-{{ $row->id }}">
                                        Terima pembatalan
                                    </button>
                                </form>
                                <form method="post" action="{{ route('omnichannel.orders.reject-buyer-cancellation', ['channel' => $row->channel, 'orderRef' => $row->order_ref]) }}"
                                      onsubmit="return confirm('Tolak pembatalan dan lanjutkan proses order?');">
                                    @csrf
                                    <button type="submit"
                                            class="rounded-md border border-gray-300 bg-white px-2 py-0.5 text-[10px] font-semibold text-gray-800 hover:bg-gray-50"
                                            data-testid="omnichannel-reject-buyer-cancel-{{ $row->id }}">
                                        Tolak pembatalan
                                    </button>
                                </form>
                            </div>
                            @endif
                        </td>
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
                                AWB ready
                            </span>
                            @elseif($awbDocumentPending)
                            <span class="inline-flex rounded-full bg-amber-50 px-1.5 py-0.5 text-[10px] font-medium text-amber-900"
                                  data-testid="omnichannel-awb-badge-pending"
                                  title="Diminta {{ $row->awb_document_requested_at?->format('Y-m-d H:i:s') ?? '—' }}">
                                Menunggu label
                            </span>
                            @else
                            —
                            @endif
                            @if($showTrackingNumberColumn && filled($row->tracking_number ?? null))
                            <div class="mt-1 font-mono text-[10px] text-gray-700 break-all"
                                 data-testid="omnichannel-order-tracking-{{ $row->id }}"
                                 title="Nomor resi / tracking kurir">
                                {{ $row->tracking_number }}
                            </div>
                            @endif
                        </td>
                        @if($showShippingAgentColumn)
                        <td class="{{ $td }} text-[11px]" data-testid="omnichannel-order-shipping-agent-{{ $row->id }}">
                            @if(filled($row->shipping_agent ?? null))
                            <span class="inline-flex max-w-[6.5rem] truncate rounded-full bg-gray-100 px-1.5 py-0.5 text-[10px] font-medium text-gray-700"
                                  title="{{ $row->shipping_agent }}">{{ $row->shipping_agent }}</span>
                            @else
                            <span class="text-gray-400">—</span>
                            @endif
                        </td>
                        @endif
                        <td class="{{ $td }} text-[11px]" data-testid="omnichannel-order-sell-post-{{ $row->id }}">
                            @php
                                $sellState = $postSellRow['state'] ?? (empty($postSellRow['posted']) ? null : 'posted');
                                $sellTxnId = (int) ($postSellRow['posted_transaction_id'] ?? 0);
                                $sellInvoice = trim((string) ($postSellRow['invoice'] ?? ''));
                                $sellReject = $postSellRow['reject_reason']
                                    ?? (filled($row->post_sell_block_reason ?? null) ? (string) $row->post_sell_block_reason : null);
                                $sellTxnUrl = $sellTxnId > 0 ? route('transactions.show', $sellTxnId) : null;
                            @endphp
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
                            @elseif($sellState === 'blocked')
                            <span class="inline-flex rounded-full bg-amber-50 px-1.5 py-0.5 text-[10px] font-semibold text-amber-900"
                                  data-testid="omnichannel-order-sell-state-blocked-{{ $row->id }}"
                                  @if($sellReject) title="{{ $sellReject }}" @endif>Blocked</span>
                            @if($sellReject !== null && $sellReject !== '')
                            <span class="mt-0.5 block max-w-[14rem] break-all text-[10px] leading-snug text-amber-800"
                                  title="{{ $sellReject }}"
                                  data-testid="omnichannel-order-sell-block-reason-{{ $row->id }}">{{ $sellReject }}</span>
                            @endif
                            @else
                            <span class="text-gray-400">—</span>
                            @endif
                            @if(in_array($sellState, ['posted', 'linked', 'jubelio_queue'], true))
                            @if($sellInvoice !== '')
                            @if($sellTxnUrl)
                            <a href="{{ route('transactions.index', ['invoice' => $sellInvoice]) }}"
                               class="mt-0.5 block max-w-[7rem] truncate font-mono text-[10px] text-blue-700 hover:underline"
                               title="Invoice Aria: {{ $sellInvoice }}"
                               data-testid="omnichannel-order-sell-invoice-{{ $row->id }}">{{ $sellInvoice }}</a>
                            @else
                            <span class="mt-0.5 block max-w-[7rem] truncate font-mono text-[10px] text-gray-600"
                                  title="Invoice Aria (belum ada SELL): {{ $sellInvoice }}">{{ $sellInvoice }}</span>
                            @endif
                            @endif
                            @if(! empty($postSellRow['submit_type_label']))
                            <span class="mt-0.5 block text-[10px] text-gray-600">{{ $postSellRow['submit_type_label'] }}</span>
                            @endif
                            @if($sellTxnId > 0 && $sellTxnUrl)
                            <a href="{{ $sellTxnUrl }}"
                               class="mt-0.5 block text-[10px] font-medium text-blue-700 hover:underline"
                               data-testid="omnichannel-order-sell-txn-link-{{ $row->id }}">SELL #{{ $sellTxnId }}</a>
                            @endif
                            @endif
                        </td>
                        @if($showShopColumn)
                        <td class="{{ $td }} font-mono text-[11px] text-gray-600 break-all"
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
                        <td class="{{ $td }} whitespace-nowrap text-gray-600"
                            data-testid="omnichannel-order-ordered-at-{{ $row->id }}">
                            {{ $row->marketplace_ordered_at?->format('Y-m-d H:i:s') ?? '—' }}
                        </td>
                        <td class="{{ $td }} whitespace-nowrap text-gray-600">{{ $row->last_event_at?->format('Y-m-d H:i:s') ?? '—' }}</td>
                        <td class="{{ $td }} whitespace-nowrap text-gray-600">{{ $row->first_received_at?->format('Y-m-d H:i:s') ?? '—' }}</td>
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
</div>
@endsection