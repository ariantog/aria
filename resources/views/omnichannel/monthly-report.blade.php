@extends('layouts.app')

@section('title', 'Omnichannel — Monthly order report')

@section('content')
@php
use App\Support\OmnichannelChannelOrderDetailUrl;
require resource_path('views/partials/form-control-class-vars.php');
$breadcrumbs = [
    ['title' => 'Omnichannel', 'href' => route('omnichannel.orders.index', ['view' => 'orders'])],
    ['title' => 'Monthly order report', 'href' => route('omnichannel.monthly-report.index')],
];
$th = 'px-2 py-2 text-[10px] font-semibold tracking-wide text-gray-500 uppercase whitespace-nowrap';
$td = 'px-2 py-2 align-top text-sm text-gray-900';
$dateFrom = $filters['date_from']->format('Y-m-d');
$dateTo = $filters['date_to']->format('Y-m-d');
$selectedStatuses = $filters['list_status_tokens'] ?? [];
$gudangPindahOnly = (bool) ($filters['gudang_pindah'] ?? false);
$queryForCsv = request()->query();
unset($queryForCsv['page']);
$queryAllOrders = $queryForCsv;
unset($queryAllOrders['gudang_pindah'], $queryAllOrders['page']);
$queryGudangPindah = array_merge($queryAllOrders, ['gudang_pindah' => '1']);
$btnPrimary = 'inline-flex h-9 shrink-0 items-center justify-center rounded-lg bg-blue-700 px-4 py-2 text-sm font-medium leading-none text-white hover:bg-blue-800';
$btnOutline = 'inline-flex h-9 shrink-0 items-center justify-center rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium leading-none text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700';
@endphp

<div class="flex flex-col gap-4 p-2 sm:gap-6 sm:p-4" data-testid="omnichannel-monthly-report-page">
    <div class="max-w-3xl">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-gray-100">Monthly order report</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
            One row per linked order line SKU — same order scope and financial allocation as
            <a href="{{ route('omnichannel.export-data.index') }}" class="text-blue-700 hover:underline dark:text-blue-400">Export order data</a>,
            filtered by marketplace order date range (<code class="rounded bg-gray-100 px-1 text-xs dark:bg-gray-800">marketplace_ordered_at</code>).
        </p>
    </div>

    @if(! $tableReady)
    <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/40">
        <code class="text-xs">marketplace_channel_orders</code> table is missing — report is unavailable.
    </div>
    @endif

    <div class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800/50" data-testid="omnichannel-monthly-report-filters-card">
        <div class="border-b border-gray-100 px-3 py-2.5 dark:border-gray-700">
            <span class="text-sm font-medium text-gray-700 dark:text-gray-200">Filter</span>
        </div>
        <form method="get"
              action="{{ route('omnichannel.monthly-report.index') }}"
              class="flex flex-wrap items-end gap-3 p-3"
              data-testid="omnichannel-monthly-report-filters">
            <label class="flex min-w-[9rem] flex-col gap-1">
                <span class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Date from</span>
                <input type="date"
                       name="date_from"
                       id="date_from"
                       value="{{ $dateFrom }}"
                       required
                       class="{{ $formControlClassSm }}"
                       data-testid="omnichannel-monthly-report-date-from">
            </label>
            <label class="flex min-w-[9rem] flex-col gap-1">
                <span class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Date to</span>
                <input type="date"
                       name="date_to"
                       id="date_to"
                       value="{{ $dateTo }}"
                       required
                       class="{{ $formControlClassSm }}"
                       data-testid="omnichannel-monthly-report-date-to">
            </label>
            <label class="flex min-w-[9rem] flex-col gap-1">
                <span class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Order ref</span>
                <input type="text"
                       name="order_ref"
                       id="order_ref"
                       value="{{ $filters['order_ref'] ?? '' }}"
                       placeholder="Partial match"
                       class="{{ $formControlClassSm }}"
                       data-testid="omnichannel-monthly-report-order-ref">
            </label>
            <label class="flex min-w-[9rem] flex-col gap-1">
                <span class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Item SKU</span>
                <input type="text"
                       name="item_sku"
                       id="item_sku"
                       value="{{ $filters['item_sku'] ?? '' }}"
                       placeholder="Aria items.code"
                       class="{{ $formControlClassSm }}"
                       data-testid="omnichannel-monthly-report-item-sku">
            </label>
            <label class="flex min-w-[8rem] flex-col gap-1">
                <span class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Channel</span>
                <select name="channel" id="channel" class="{{ $formControlClassSm }}">
                    <option value="all" @selected(($filters['channel'] ?? 'all') === 'all')>All</option>
                    <option value="shopee" @selected(($filters['channel'] ?? '') === 'shopee')>Shopee</option>
                    <option value="tiktok" @selected(($filters['channel'] ?? '') === 'tiktok')>TikTok Shop</option>
                    <option value="tokopedia" @selected(($filters['channel'] ?? '') === 'tokopedia')>Tokopedia</option>
                </select>
            </label>
            <label class="flex min-w-[10rem] flex-col gap-1">
                <span class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Gudang</span>
                <select name="warehouse_id" id="warehouse_id" class="{{ $formControlClassSm }}">
                    <option value="0">All warehouses</option>
                    @foreach($warehouseOptions as $id => $label)
                    <option value="{{ $id }}" @selected((int) ($filters['warehouse_id'] ?? 0) === (int) $id)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <div class="flex min-w-[12rem] flex-col gap-1"
                 x-data="{ open: false }">
                <span class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Status / bucket (optional)</span>
                <button type="button"
                        @click="open = !open"
                        class="{{ $formControlClassSm }} text-left"
                        data-testid="omnichannel-monthly-report-status-toggle">
                    {{ count($selectedStatuses) > 0 ? count($selectedStatuses).' selected' : 'All (no extra filter)' }}
                </button>
                <div x-show="open" x-cloak class="max-h-48 overflow-y-auto rounded-lg border border-gray-200 bg-white p-2 text-xs shadow-sm dark:border-gray-600 dark:bg-gray-900">
                    @foreach($statusOptions as $option)
                    <label class="flex items-center gap-2 py-0.5">
                        <input type="checkbox" name="status[]" value="{{ $option['value'] }}"
                               @checked(in_array($option['value'], $selectedStatuses, true))
                               class="rounded border-gray-300">
                        <span>{{ $option['label'] }}</span>
                    </label>
                    @endforeach
                </div>
            </div>
            <label class="flex h-9 shrink-0 items-center gap-2 self-end rounded-lg border border-gray-200 px-3 dark:border-gray-600">
                <input type="checkbox"
                       name="gudang_pindah"
                       value="1"
                       class="rounded border-gray-300 text-blue-700 focus:ring-blue-600"
                       @checked($gudangPindahOnly)
                       data-testid="omnichannel-monthly-report-gudang-pindah-filter">
                <span class="text-sm leading-none text-gray-700 dark:text-gray-200">Hanya gudang pindah</span>
            </label>
            <button type="submit"
                    class="{{ $btnPrimary }}"
                    data-testid="omnichannel-monthly-report-filter-submit">
                Apply
            </button>
            <a href="{{ route('omnichannel.monthly-report.index') }}"
               class="{{ $btnOutline }}">
                Reset
            </a>
            @if($tableReady)
            <a href="{{ route('omnichannel.monthly-report.download', $queryForCsv) }}"
               class="{{ $btnOutline }}"
               data-testid="omnichannel-monthly-report-csv-link">
                Download CSV
            </a>
            @endif
        </form>
        <p class="px-3 pb-3 text-[10px] text-gray-500 dark:text-gray-400">
            Table pagination is by order ({{ $filters['per_page'] }} orders per page); multi-SKU orders expand to several rows.
            When Item SKU is set, only matching line rows are shown. CSV includes all matching rows for the selected date range.
            Order ref search skips the date window (same as Current orders). Default range is the current calendar month.
        </p>
    </div>

    @if($tableReady)
    <div class="flex flex-wrap gap-2 text-sm" data-testid="omnichannel-monthly-report-view-tabs">
        <a href="{{ route('omnichannel.monthly-report.index', $queryAllOrders) }}"
           class="rounded-lg border px-3 py-1.5 font-medium {{ $gudangPindahOnly ? 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200' : 'border-blue-700 bg-blue-50 text-blue-800 dark:border-blue-500 dark:bg-blue-950/40 dark:text-blue-200' }}"
           data-testid="omnichannel-monthly-report-tab-all">
            Semua order
        </a>
        <a href="{{ route('omnichannel.monthly-report.index', $queryGudangPindah) }}"
           class="rounded-lg border px-3 py-1.5 font-medium {{ $gudangPindahOnly ? 'border-amber-600 bg-amber-50 text-amber-900 dark:border-amber-500 dark:bg-amber-950/40 dark:text-amber-100' : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200' }}"
           data-testid="omnichannel-monthly-report-tab-gudang-pindah">
            Gudang pindah saja
        </a>
    </div>
    <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800/50">
        <table class="w-full min-w-[64rem] text-left" data-testid="omnichannel-monthly-report-table">
            <thead class="border-b border-gray-100 bg-gray-50 dark:border-gray-700 dark:bg-gray-900/40">
                <tr>
                    <th class="{{ $th }}">Tanggal</th>
                    <th class="{{ $th }}">No pesanan</th>
                    <th class="{{ $th }}">REF</th>
                    <th class="{{ $th }}">SKU</th>
                    <th class="{{ $th }}">Channel</th>
                    <th class="{{ $th }}">Gudang</th>
                    <th class="{{ $th }}">Gudang pindah</th>
                    <th class="{{ $th }}">Kurir</th>
                    <th class="{{ $th }}">Status</th>
                    <th class="{{ $th }} text-right">Qty</th>
                    <th class="{{ $th }} text-right">Total baris</th>
                    <th class="{{ $th }} text-right">Total invoice (setelah diskon)</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                @forelse($lineRows as $row)
                @php
                $detailUrl = OmnichannelChannelOrderDetailUrl::pageUrl(
                    (string) ($row['channel_slug'] ?? ''),
                    (string) ($row['order_ref'] ?? ''),
                    $row['commerce_platform'] ?? null,
                );
                @endphp
                <tr class="{{ $detailUrl ? 'cursor-pointer transition-colors hover:bg-gray-50/80 dark:hover:bg-gray-800/60' : '' }}"
                    @if($detailUrl)
                    tabindex="0"
                    role="link"
                    data-href="{{ $detailUrl }}"
                    data-testid="omnichannel-monthly-report-row"
                    onclick="window.location='{{ $detailUrl }}'"
                    onkeydown="if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); window.location='{{ $detailUrl }}'; }"
                    aria-label="Order {{ $row['order_ref'] }}, SKU {{ $row['sku'] }}"
                    @endif
                    >
                    <td class="{{ $td }} whitespace-nowrap text-gray-600">{{ $row['ordered_at']->format('Y-m-d H:i') }}</td>
                    <td class="{{ $td }} font-mono text-xs">{{ $row['invoice'] !== '' ? $row['invoice'] : '—' }}</td>
                    <td class="{{ $td }}" onclick="event.stopPropagation()">
                        @if($detailUrl)
                        <a href="{{ $detailUrl }}" class="font-mono text-xs text-blue-700 hover:underline dark:text-blue-400">{{ $row['order_ref'] }}</a>
                        @else
                        <span class="font-mono text-xs">{{ $row['order_ref'] }}</span>
                        @endif
                    </td>
                    <td class="{{ $td }} font-mono text-xs">{{ $row['sku'] }}</td>
                    <td class="{{ $td }}">{{ $row['channel'] }}</td>
                    <td class="{{ $td }}">{{ $row['gudang'] !== '' ? $row['gudang'] : '—' }}</td>
                    <td class="{{ $td }}">
                        @if(!empty($row['gudang_pindah']))
                        <span class="inline-block rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium text-amber-900 dark:bg-amber-900/40 dark:text-amber-100"
                              data-testid="omnichannel-monthly-report-gudang-pindah-ya">Ya</span>
                        @if(filled($row['gudang_pindah_detail'] ?? null))
                        <span class="mt-0.5 block text-[10px] text-gray-600 dark:text-gray-400">{{ $row['gudang_pindah_detail'] }}</span>
                        @endif
                        @else
                        <span class="text-gray-400">Tidak</span>
                        @endif
                    </td>
                    <td class="{{ $td }}">{{ $row['kurir'] !== '' ? $row['kurir'] : '—' }}</td>
                    <td class="{{ $td }}">{{ $row['status'] }}</td>
                    <td class="{{ $td }} text-right tabular-nums">{{ number_format((float) $row['qty'], 0, ',', '.') }}</td>
                    <td class="{{ $td }} text-right tabular-nums">{{ is_numeric($row['line_total']) ? number_format((float) $row['line_total'], 0, ',', '.') : '—' }}</td>
                    <td class="{{ $td }} text-right tabular-nums">{{ is_numeric($row['invoice_final_paid'] ?? null) ? number_format((float) $row['invoice_final_paid'], 0, ',', '.') : '—' }}</td>
                </tr>
                @empty
                <tr>
                    <td colspan="12" class="px-4 py-8 text-center text-sm text-gray-500">No linked line rows for this date range and filter.</td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($orders !== null && $orders->hasPages())
    <div class="text-sm text-gray-600 dark:text-gray-400" data-testid="omnichannel-monthly-report-pagination">
        {{ $orders->links() }}
    </div>
    @endif
    @endif
</div>
@endsection