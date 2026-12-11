@extends('layouts.app')

@section('title', 'Omnichannel — Monthly order report')

@section('content')
@php
require resource_path('views/partials/form-control-class-vars.php');
$breadcrumbs = [
    ['title' => 'Omnichannel', 'href' => route('omnichannel.orders.index', ['view' => 'orders'])],
    ['title' => 'Monthly order report', 'href' => route('omnichannel.monthly-report.index')],
];
$th = 'px-2 py-2 text-[10px] font-semibold tracking-wide text-gray-500 uppercase whitespace-nowrap';
$td = 'px-2 py-2 align-top text-sm text-gray-900';
$monthInputValue = $filters['year_month'];
$queryForCsv = request()->query();
unset($queryForCsv['page']);
@endphp

<div class="flex flex-col gap-4 p-2 sm:gap-6 sm:p-4" data-testid="omnichannel-monthly-report-page">
    <div class="max-w-3xl">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-gray-100">Monthly order report</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
            One row per linked order line SKU — same order scope and financial allocation as
            <a href="{{ route('omnichannel.export-data.index') }}" class="text-blue-700 hover:underline dark:text-blue-400">Export order data</a>,
            filtered by marketplace order month (<code class="rounded bg-gray-100 px-1 text-xs dark:bg-gray-800">marketplace_ordered_at</code>).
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
              class="flex flex-wrap items-end gap-2 p-3"
              data-testid="omnichannel-monthly-report-filters">
            <label class="flex min-w-[9rem] flex-col gap-1">
                <span class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Month</span>
                <input type="month"
                       name="year_month"
                       id="year_month"
                       value="{{ $monthInputValue }}"
                       required
                       class="{{ $formControlClassSm }}"
                       data-testid="omnichannel-monthly-report-month">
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
            <button type="submit"
                    class="h-9 rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800"
                    data-testid="omnichannel-monthly-report-filter-submit">
                Apply
            </button>
            <a href="{{ route('omnichannel.monthly-report.index') }}"
               class="h-9 rounded-lg border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700">
                Reset
            </a>
            @if($tableReady)
            <a href="{{ route('omnichannel.monthly-report.download', $queryForCsv) }}"
               class="h-9 rounded-lg border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
               data-testid="omnichannel-monthly-report-csv-link">
                Download CSV
            </a>
            @endif
        </form>
        <p class="px-3 pb-3 text-[10px] text-gray-500 dark:text-gray-400">
            Table pagination is by order ({{ $filters['per_page'] }} orders per page); multi-SKU orders expand to several rows.
            CSV includes all matching rows for the selected month.
        </p>
    </div>

    @if($tableReady)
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
                    <th class="{{ $th }}">Kurir</th>
                    <th class="{{ $th }}">Status</th>
                    <th class="{{ $th }} text-right">Qty</th>
                    <th class="{{ $th }} text-right">Total baris</th>
                    <th class="{{ $th }} text-right">Grand total</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                @forelse($lineRows as $row)
                @php
                $detailUrl = route('omnichannel.orders.show', ['channel' => $row['channel_slug'], 'orderRef' => $row['order_ref']]);
                @endphp
                <tr>
                    <td class="{{ $td }} whitespace-nowrap text-gray-600">{{ $row['ordered_at']->format('Y-m-d H:i') }}</td>
                    <td class="{{ $td }} font-mono text-xs">{{ $row['invoice'] !== '' ? $row['invoice'] : '—' }}</td>
                    <td class="{{ $td }}">
                        <a href="{{ $detailUrl }}" class="font-mono text-xs text-blue-700 hover:underline dark:text-blue-400">{{ $row['order_ref'] }}</a>
                    </td>
                    <td class="{{ $td }} font-mono text-xs">{{ $row['sku'] }}</td>
                    <td class="{{ $td }}">{{ $row['channel'] }}</td>
                    <td class="{{ $td }}">{{ $row['gudang'] !== '' ? $row['gudang'] : '—' }}</td>
                    <td class="{{ $td }}">{{ $row['kurir'] !== '' ? $row['kurir'] : '—' }}</td>
                    <td class="{{ $td }}">{{ $row['status'] }}</td>
                    <td class="{{ $td }} text-right tabular-nums">{{ number_format((float) $row['qty'], 0, ',', '.') }}</td>
                    <td class="{{ $td }} text-right tabular-nums">{{ is_numeric($row['line_total']) ? number_format((float) $row['line_total'], 0, ',', '.') : '—' }}</td>
                    <td class="{{ $td }} text-right tabular-nums">{{ is_numeric($row['order_grand_total']) ? number_format((float) $row['order_grand_total'], 0, ',', '.') : '—' }}</td>
                </tr>
                @empty
                <tr>
                    <td colspan="11" class="px-4 py-8 text-center text-sm text-gray-500">No linked line rows for this month and filter.</td>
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