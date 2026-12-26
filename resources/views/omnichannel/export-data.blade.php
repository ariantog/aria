@extends('layouts.app')

@section('title', 'Omnichannel — Export order data')

@section('content')
@php
require resource_path('views/partials/form-control-class-vars.php');
$breadcrumbs = [
    ['title' => 'Omnichannel', 'href' => route('omnichannel.orders.index', ['view' => 'orders'])],
    ['title' => 'Export order data', 'href' => route('omnichannel.export-data.index')],
];
$dateFrom = request()->query('date_from', $filters['date_from']?->format('Y-m-d') ?? now()->subDays(7)->format('Y-m-d'));
$dateTo = request()->query('date_to', $filters['date_to']?->format('Y-m-d') ?? now()->format('Y-m-d'));
$selectedStatuses = $filters['list_status_tokens'] ?? [];
@endphp

<div class="flex flex-col gap-4 p-2 sm:gap-6 sm:p-4" data-testid="omnichannel-export-data-page">
    <div class="max-w-3xl">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-gray-100">Export order data (XLSX)</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
            Download one row per order line SKU (Aria <code class="rounded bg-gray-100 px-1 text-xs dark:bg-gray-800">items.code</code> when linked),
            matching the maintainer CTS spreadsheet layout (<strong>Data1</strong> sheet headers).
        </p>
        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
            <a href="{{ route('omnichannel.orders.index', ['view' => 'orders']) }}" class="text-blue-700 hover:underline dark:text-blue-400">Current orders</a>
        </p>
    </div>

    @if(! $ordersTableExists)
    <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/40">
        <code class="text-xs">marketplace_channel_orders</code> table is missing — export is unavailable.
    </div>
    @endif

    <div class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800/50" data-testid="omnichannel-export-data-form-card">
        <div class="border-b border-gray-100 px-3 py-2.5 dark:border-gray-700">
            <span class="text-sm font-medium text-gray-700 dark:text-gray-200">Filters</span>
        </div>
        <form method="get"
              action="{{ route('omnichannel.export-data.download') }}"
              class="p-3"
              data-testid="omnichannel-export-data-form">
            <input type="hidden" name="ops_bucket" value="all">
            <div class="flex flex-wrap items-end gap-2">
            <div class="flex flex-col gap-1">
                <label for="date_from" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Date from</label>
                <input type="date" name="date_from" id="date_from" value="{{ $dateFrom }}" required class="{{ $formControlClassSm }}" data-testid="omnichannel-export-data-date-from">
            </div>
            <div class="flex flex-col gap-1">
                <label for="date_to" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Date to</label>
                <input type="date" name="date_to" id="date_to" value="{{ $dateTo }}" required class="{{ $formControlClassSm }}" data-testid="omnichannel-export-data-date-to">
            </div>
            <div class="flex flex-col gap-1">
                <label for="channel" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Channel</label>
                <select name="channel" id="channel" class="{{ $formControlClassSm }}">
                    <option value="all" @selected(($filters['channel'] ?? 'all') === 'all')>All</option>
                    <option value="shopee" @selected(($filters['channel'] ?? '') === 'shopee')>Shopee</option>
                    <option value="tiktok" @selected(($filters['channel'] ?? '') === 'tiktok')>TikTok Shop</option>
                    <option value="tokopedia" @selected(($filters['channel'] ?? '') === 'tokopedia')>Tokopedia</option>
                </select>
            </div>
            <div class="flex flex-col gap-1">
                <label for="warehouse_id" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Gudang</label>
                <select name="warehouse_id" id="warehouse_id" class="{{ $formControlClassSm }}">
                    <option value="0">All warehouses</option>
                    @foreach($warehouseOptions as $id => $label)
                    <option value="{{ $id }}" @selected((int) ($filters['warehouse_id'] ?? 0) === (int) $id)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="flex min-w-[12rem] flex-col gap-1"
                 x-data="{ open: false }">
                <label class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Status / bucket (optional)</label>
                <button type="button"
                        @click="open = !open"
                        class="{{ $formControlClassSm }} text-left">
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
            <button type="submit"
                    class="h-9 rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800 disabled:opacity-50"
                    @disabled(! $ordersTableExists)
                    data-testid="omnichannel-export-data-submit">
                Download XLSX
            </button>
            </div>
            <p class="mt-2 text-[10px] text-gray-500 dark:text-gray-400">
                Uses the same order query as Current orders (date window on marketplace order time). Financial columns follow stored Shopee shadow / TikTok webhook JSON when present; see PR notes for approximations.
                For reliable download within gateway limits, keep the date range to about <strong>31 days</strong> or narrow channel/gudang filters; exports with more than 500 line rows still download but use fixed column widths instead of autosize.
            </p>
        </form>
    </div>
</div>
@endsection