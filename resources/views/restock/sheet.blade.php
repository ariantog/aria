@extends('layouts.app')

@push('head-css')
<link href="{{ asset('vendor/tabulator/tabulator.min.css') }}" rel="stylesheet">
<style>
    /* Native horizontal scroll on the wrapper — whole grid (header + rows) moves together. */
    .restock-grid-wrap {
        overflow-x: scroll;
        overflow-y: visible;
        max-width: 100%;
        min-width: 0;
        background: transparent;
        -webkit-overflow-scrolling: touch;
        overscroll-behavior-x: contain;
        padding-bottom: 6px;
        scrollbar-width: auto;
        scrollbar-color: #94a3b8 #e5e7eb;
    }
    .restock-grid-wrap::-webkit-scrollbar {
        height: 14px;
    }
    .restock-grid-wrap::-webkit-scrollbar-track {
        background: #e5e7eb;
        border-radius: 7px;
    }
    .restock-grid-wrap::-webkit-scrollbar-thumb {
        background: #94a3b8;
        border-radius: 7px;
        border: 2px solid #e5e7eb;
    }
    .restock-grid-wrap::-webkit-scrollbar-thumb:hover {
        background: #64748b;
    }
    html.dark .restock-grid-wrap {
        scrollbar-color: #64748b #374151;
    }
    html.dark .restock-grid-wrap::-webkit-scrollbar-track {
        background: #374151;
    }
    html.dark .restock-grid-wrap::-webkit-scrollbar-thumb {
        background: #64748b;
        border-color: #374151;
    }
    html.dark .restock-grid-wrap::-webkit-scrollbar-thumb:hover {
        background: #94a3b8;
    }
    .restock-grid-wrap .tabulator {
        display: inline-block;
        vertical-align: top;
        font-size: 13px;
        border-radius: 0.375rem;
        width: max-content;
        max-width: none;
        overflow: visible !important;
        background: transparent;
    }
    .restock-grid-wrap .tabulator .tabulator-header,
    .restock-grid-wrap .tabulator .tabulator-header .tabulator-header-contents,
    .restock-grid-wrap .tabulator .tabulator-tableholder {
        overflow: visible !important;
        height: auto !important;
        max-height: none !important;
    }
    .restock-grid-wrap .tabulator .tabulator-tableholder,
    .restock-grid-wrap .tabulator .tabulator-header,
    .restock-grid-wrap .tabulator .tabulator-table,
    .restock-grid-wrap .tabulator .tabulator-row {
        background: transparent;
    }
    /* Light pipeline headers: tied to Appearance (restock-pipeline-light), not only html.dark. */
    .restock-grid-wrap.restock-pipeline-light .tabulator .tabulator-header .tabulator-col.tabulator-col-group-restock,
    .restock-grid-wrap.restock-pipeline-light .tabulator .tabulator-header .tabulator-col.tabulator-col-group.tabulator-col-group-restock,
    .restock-grid-wrap.restock-pipeline-light.restock-grid-flat .tabulator .tabulator-header .tabulator-col.restock-col-restock,
    html:not(.dark) .restock-grid-wrap .tabulator .tabulator-header .tabulator-col.tabulator-col-group-restock,
    html:not(.dark) .restock-grid-wrap .tabulator .tabulator-header .tabulator-col.tabulator-col-group.tabulator-col-group-restock,
    html:not(.dark) .restock-grid-flat .tabulator .tabulator-header .tabulator-col.restock-col-restock {
        background-color: #dbeafe !important;
        color: #1e3a8a !important;
        border-bottom: 1px solid #93c5fd !important;
    }
    .restock-grid-wrap.restock-pipeline-light .tabulator .tabulator-header .tabulator-col.tabulator-col-group-production,
    .restock-grid-wrap.restock-pipeline-light .tabulator .tabulator-header .tabulator-col.tabulator-col-group.tabulator-col-group-production,
    .restock-grid-wrap.restock-pipeline-light.restock-grid-flat .tabulator .tabulator-header .tabulator-col.restock-col-production,
    html:not(.dark) .restock-grid-wrap .tabulator .tabulator-header .tabulator-col.tabulator-col-group-production,
    html:not(.dark) .restock-grid-wrap .tabulator .tabulator-header .tabulator-col.tabulator-col-group.tabulator-col-group-production,
    html:not(.dark) .restock-grid-flat .tabulator .tabulator-header .tabulator-col.restock-col-production {
        background-color: #fef3c7 !important;
        color: #92400e !important;
        border-bottom: 1px solid #fcd34d !important;
    }
    .restock-grid-wrap.restock-pipeline-light .tabulator .tabulator-header .tabulator-col.tabulator-col-group-shipped,
    .restock-grid-wrap.restock-pipeline-light .tabulator .tabulator-header .tabulator-col.tabulator-col-group.tabulator-col-group-shipped,
    .restock-grid-wrap.restock-pipeline-light.restock-grid-flat .tabulator .tabulator-header .tabulator-col.restock-col-shipped,
    html:not(.dark) .restock-grid-wrap .tabulator .tabulator-header .tabulator-col.tabulator-col-group-shipped,
    html:not(.dark) .restock-grid-wrap .tabulator .tabulator-header .tabulator-col.tabulator-col-group.tabulator-col-group-shipped,
    html:not(.dark) .restock-grid-flat .tabulator .tabulator-header .tabulator-col.restock-col-shipped {
        background-color: #f3f4f6 !important;
        color: #1f2937 !important;
        border-bottom: 1px solid #d1d5db !important;
    }
    .restock-grid-wrap.restock-pipeline-light .tabulator .tabulator-header .tabulator-col.tabulator-col-group-stock,
    .restock-grid-wrap.restock-pipeline-light .tabulator .tabulator-header .tabulator-col.tabulator-col-group.tabulator-col-group-stock,
    .restock-grid-wrap.restock-pipeline-light.restock-grid-flat .tabulator .tabulator-header .tabulator-col.restock-col-stock,
    html:not(.dark) .restock-grid-wrap .tabulator .tabulator-header .tabulator-col.tabulator-col-group-stock,
    html:not(.dark) .restock-grid-wrap .tabulator .tabulator-header .tabulator-col.tabulator-col-group.tabulator-col-group-stock,
    html:not(.dark) .restock-grid-flat .tabulator .tabulator-header .tabulator-col.restock-col-stock {
        background-color: #d1fae5 !important;
        color: #065f46 !important;
        border-bottom: 1px solid #6ee7b7 !important;
    }
    .restock-grid-wrap.restock-pipeline-light .tabulator .tabulator-header .tabulator-col[class*="tabulator-col-group-"] .tabulator-col-title,
    .restock-grid-wrap.restock-pipeline-light .tabulator .tabulator-header .tabulator-col[class*="restock-col-"] .tabulator-col-title,
    html:not(.dark) .restock-grid-wrap .tabulator .tabulator-header .tabulator-col[class*="tabulator-col-group-"] .tabulator-col-title,
    html:not(.dark) .restock-grid-flat .tabulator .tabulator-header .tabulator-col[class*="restock-col-"] .tabulator-col-title {
        color: inherit !important;
        font-weight: 700;
    }
    /* Light appearance overrides sitewide dark class for pipeline headers only. */
    html.dark .restock-grid-wrap.restock-pipeline-light .tabulator .tabulator-header .tabulator-col.tabulator-col-group-restock,
    html.dark .restock-grid-wrap.restock-pipeline-light .tabulator .tabulator-header .tabulator-col.tabulator-col-group.tabulator-col-group-restock { background-color: #dbeafe !important; color: #1e3a8a !important; border-bottom: 1px solid #93c5fd !important; }
    html.dark .restock-grid-wrap.restock-pipeline-light .tabulator .tabulator-header .tabulator-col.tabulator-col-group-production,
    html.dark .restock-grid-wrap.restock-pipeline-light .tabulator .tabulator-header .tabulator-col.tabulator-col-group.tabulator-col-group-production { background-color: #fef3c7 !important; color: #92400e !important; border-bottom: 1px solid #fcd34d !important; }
    html.dark .restock-grid-wrap.restock-pipeline-light .tabulator .tabulator-header .tabulator-col.tabulator-col-group-shipped,
    html.dark .restock-grid-wrap.restock-pipeline-light .tabulator .tabulator-header .tabulator-col.tabulator-col-group.tabulator-col-group-shipped { background-color: #f3f4f6 !important; color: #1f2937 !important; border-bottom: 1px solid #d1d5db !important; }
    html.dark .restock-grid-wrap.restock-pipeline-light .tabulator .tabulator-header .tabulator-col.tabulator-col-group-stock,
    html.dark .restock-grid-wrap.restock-pipeline-light .tabulator .tabulator-header .tabulator-col.tabulator-col-group.tabulator-col-group-stock { background-color: #d1fae5 !important; color: #065f46 !important; border-bottom: 1px solid #6ee7b7 !important; }
    .restock-grid-matrix .tabulator .tabulator-header .tabulator-col.restock-col-restock:not(.tabulator-col-group),
    .restock-grid-matrix .tabulator .tabulator-header .tabulator-col.restock-col-production:not(.tabulator-col-group),
    .restock-grid-matrix .tabulator .tabulator-header .tabulator-col.restock-col-shipped:not(.tabulator-col-group),
    .restock-grid-matrix .tabulator .tabulator-header .tabulator-col.restock-col-stock:not(.tabulator-col-group) {
        background: transparent !important;
    }

    /* Matrix: hide nested sub-col headers (Tabulator 6 col-group-cols); keep inline-flex layout */
    .restock-grid-matrix .tabulator-header .tabulator-col.tabulator-col-group .tabulator-col-group-cols {
        display: none !important;
        height: 0 !important;
        min-height: 0 !important;
        border: none !important;
        margin: 0 !important;
        overflow: hidden !important;
    }
    .restock-grid-matrix .tabulator-header .tabulator-col.tabulator-col-group {
        justify-content: center !important;
        vertical-align: middle;
    }
    .restock-grid-matrix .tabulator-header .tabulator-col.tabulator-col-group > .tabulator-col-content {
        display: flex !important;
        align-items: center !important;
        justify-content: center !important;
        height: 100%;
        min-height: 36px;
        box-sizing: border-box;
    }
    .restock-grid-matrix .tabulator-header .tabulator-col.tabulator-col-group .tabulator-col-title {
        text-align: center;
        width: 100%;
        padding: 8px 4px;
    }

    html.dark .restock-grid-wrap .tabulator .tabulator-header .tabulator-col.tabulator-col-group.tabulator-col-group-restock { background: #1e3a5f; }
    html.dark .restock-grid-wrap .tabulator .tabulator-header .tabulator-col.tabulator-col-group.tabulator-col-group-production { background: #5c4a14; }
    html.dark .restock-grid-wrap .tabulator .tabulator-header .tabulator-col.tabulator-col-group.tabulator-col-group-shipped { background: #374151; }
    html.dark .restock-grid-wrap .tabulator .tabulator-header .tabulator-col.tabulator-col-group.tabulator-col-group-stock { background: #14532d; }
    .restock-grid-wrap .tabulator-cell.tabulator-editing { border: 2px solid #2563eb !important; }

    .restock-grid-wrap .tabulator .tabulator-row.restock-data-row.tabulator-selected {
        background-color: #dbeafe;
    }
    .restock-grid-wrap .tabulator .tabulator-row.restock-data-row.tabulator-selected > .tabulator-cell {
        background-color: #dbeafe !important;
    }
    .restock-grid-wrap .tabulator .tabulator-row.restock-data-row.tabulator-selected > .tabulator-cell.restock-urgent-cell {
        background-color: #bfdbfe !important;
        color: #991b1b;
    }
    .restock-grid-wrap .tabulator .tabulator-row.restock-data-row.tabulator-selected > .tabulator-cell.restock-na-cell {
        background-color: #cbd5e1 !important;
        color: #64748b !important;
    }
    html.dark .restock-grid-wrap .tabulator .tabulator-row.restock-data-row.tabulator-selected {
        background-color: #1e3a5f;
    }
    html.dark .restock-grid-wrap .tabulator .tabulator-row.restock-data-row.tabulator-selected > .tabulator-cell {
        background-color: #1e3a5f !important;
    }
    html.dark .restock-grid-wrap .tabulator .tabulator-row.restock-data-row.tabulator-selected > .tabulator-cell.restock-urgent-cell {
        background-color: #1e40af !important;
        color: #fecaca;
    }
    html.dark .restock-grid-wrap .tabulator .tabulator-row.restock-data-row.tabulator-selected > .tabulator-cell.restock-na-cell {
        background-color: #334155 !important;
        color: #94a3b8 !important;
    }

    .restock-grid-wrap .tabulator .tabulator-row.restock-data-row .tabulator-cell {
        padding: 5px 8px;
    }
    .restock-grid-wrap .tabulator .tabulator-row.restock-section-row .tabulator-cell {
        padding: 6px 8px;
    }

    .restock-grid-wrap .tabulator .tabulator-row.restock-section-row .tabulator-cell.restock-size-label-cell {
        padding: 4px 6px !important;
        font-weight: 600;
        font-size: 12px;
        color: #6b7280;
        text-align: center;
        vertical-align: middle;
    }
    .restock-grid-wrap .tabulator .tabulator-row.restock-section-row .tabulator-cell.restock-col-restock,
    .restock-grid-wrap .tabulator .tabulator-row.restock-section-row .tabulator-cell.restock-col-production,
    .restock-grid-wrap .tabulator .tabulator-row.restock-section-row .tabulator-cell.restock-col-shipped,
    .restock-grid-wrap .tabulator .tabulator-row.restock-section-row .tabulator-cell.restock-col-stock {
        border-bottom: 1px solid rgba(107, 114, 128, 0.55) !important;
    }
    html.dark .restock-grid-wrap .tabulator .tabulator-row.restock-section-row .tabulator-cell.restock-size-label-cell {
        color: #9ca3af;
    }

    /* Group separator: border-top on every cell in the divider row. */
    .restock-grid-wrap .tabulator .tabulator-row.restock-section-divider > .tabulator-cell {
        border-top: 1px solid rgba(156, 163, 175, 0.55) !important;
        padding-top: 10px !important;
    }

    .restock-urgent-cell { background-color: #fef2f2 !important; color: #b91c1c; font-weight: 600; }
    .restock-na-cell {
        background-color: rgba(156, 163, 175, 0.22) !important;
        color: #9ca3af !important;
        cursor: default;
        user-select: none;
    }
    html.dark .restock-na-cell {
        background-color: rgba(17, 24, 39, 0.85) !important;
        color: #6b7280 !important;
    }
    .restock-section-title {
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }
    .restock-grid-wrap .tabulator .tabulator-row.restock-summary-row > .tabulator-cell {
        font-weight: 600;
        background-color: #f3f4f6 !important;
        border-top: 1px solid rgba(156, 163, 175, 0.55) !important;
        color: #374151;
    }
    html.dark .restock-grid-wrap .tabulator .tabulator-row.restock-summary-row > .tabulator-cell {
        background-color: #374151 !important;
        color: #e5e7eb;
    }
    .restock-section-image {
        cursor: pointer;
    }
    .restock-sheet-actions {
        position: sticky;
        top: 0;
        z-index: 20;
    }
</style>
@endpush

@section('title', $sheet->name.' — Restock')

@section('content')
@php
$restockPipelineLightHeaders = ($appearance ?? 'system') === 'light';
$breadcrumbs = [
    ['title' => 'Stuff', 'href' => '#'],
    ['title' => 'Restock', 'href' => route('restock.index')],
    ['title' => $sheet->typeTag->name, 'href' => route('restock.type.show', $sheet->typeTag)],
    ['title' => $sheet->name, 'href' => route('restock.sheets.show', $sheet)],
];
@endphp

<div x-data="restockSheetPage()" x-init="init()">
    <div class="flex flex-col gap-4 p-4 pb-0">
        @include('restock.partials.type-tabs', [
            'typeTags' => $typeTags,
            'activeTypeTag' => $sheet->typeTag,
        ])

        <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <div class="flex items-start gap-4">
                <img src="{{ $sheet->image_url }}" alt="" class="h-16 w-16 rounded-lg border border-gray-200 object-cover"
                     onerror="this.onerror=null;this.src='{{ asset('images/default-item.svg') }}'">
                <div>
                    <h1 class="text-2xl font-bold text-gray-900">{{ $sheet->name }}</h1>
                    <p class="text-sm text-gray-500">{{ count($grid['parents']) }} parent variant(s)</p>
                </div>
            </div>
        </div>

        <div class="rounded-xl border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-800">
            Select color row(s) with the checkboxes, then use move buttons to advance quantities through the pipeline, or <strong>Receive → Warehouse</strong> for shipped qty. Edit restock / production / shipped cells directly and click <strong>Save sheet</strong> for manual adjustments. <strong>Stock</strong> shows warehouse qty from settings ({{ $stockWarehouseLabel }}). Any receive shortfall is recorded on the <a href="{{ route('restock.type.missing', $sheet->typeTag) }}" class="font-medium underline">Missing SKUs</a> page.
            @unless($receiveReady)
                <span class="mt-1 block text-amber-800">Receive is disabled until defaults are configured in <a href="{{ route('restock.settings.edit') }}" class="font-medium underline">Restock settings</a>.</span>
            @endunless
        </div>
    </div>

    <div class="restock-sheet-actions border-b border-gray-200 bg-gray-50/95 px-4 py-2 shadow-sm backdrop-blur supports-[backdrop-filter]:bg-gray-50/90">
        <div class="flex flex-col gap-2">
            <div class="flex flex-wrap items-center gap-2">
                @can('restock-edit')
                <button type="button" @click="save()" :disabled="saving || !canEdit"
                        class="rounded-md bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700 disabled:opacity-50">
                    <span x-text="saving ? 'Saving…' : 'Save sheet'"></span>
                </button>
                <button type="button" @click="move('to_production')" :disabled="moving || !canEdit || selectionCount === 0"
                        class="rounded-md border border-amber-300 bg-amber-50 px-3 py-1.5 text-sm font-medium text-amber-900 hover:bg-amber-100 disabled:opacity-50">
                    Restock → Production
                </button>
                <button type="button" @click="move('to_shipped')" :disabled="moving || !canEdit || selectionCount === 0"
                        class="rounded-md border border-gray-300 bg-gray-100 px-3 py-1.5 text-sm font-medium text-gray-800 hover:bg-gray-200 disabled:opacity-50">
                    Production → Shipped
                </button>
                <button type="button" @click="openReceiveModal()" :disabled="receiving || !canEdit || !receiveReady || selectionCount === 0"
                        title="{{ $receiveReady ? 'Receive shipped qty into warehouse (Buy transaction)' : 'Configure supplier and receiver in Restock settings' }}"
                        class="rounded-md border border-green-300 bg-green-50 px-3 py-1.5 text-sm font-medium text-green-900 hover:bg-green-100 disabled:opacity-50">
                    Receive → Warehouse
                </button>
                <form method="POST" action="{{ route('restock.sheets.sync', $sheet) }}">
                    @csrf
                    <button type="submit" class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50">
                        Sync SKUs
                    </button>
                </form>
                @endcan
                @can('restock-export')
                <a href="{{ route('restock.sheets.export', $sheet) }}"
                   class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50">
                    Export Excel
                </a>
                @endcan
                @can('restock-history')
                <a href="{{ route('restock.sheets.history', $sheet) }}"
                   class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50"
                   data-testid="restock-sheet-history-link">
                    Change history
                </a>
                @endcan
                <a href="{{ route('restock.type.missing', $sheet->typeTag) }}"
                   class="rounded-md border border-red-200 bg-red-50 px-3 py-1.5 text-sm font-medium text-red-800 hover:bg-red-100">
                    Missing SKUs
                </a>
                <a href="{{ route('restock.type.show', $sheet->typeTag) }}"
                   class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50">
                    Back to list
                </a>
            </div>

            @if(session('success'))
                <div class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('success') }}</div>
            @endif

            <div x-show="flash" x-cloak class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800" x-text="flash"></div>
            <div x-show="error" x-cloak class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" x-text="error"></div>
        </div>
    </div>

    <div class="flex flex-col gap-4 p-4 pt-3">
    @forelse($grid['blocks'] as $block)
        <section class="min-w-0 rounded-xl border border-gray-200 bg-white shadow-sm">
            @if(count($grid['blocks']) > 1)
                <div class="border-b border-gray-100 bg-gray-50 px-4 py-2">
                    <h2 class="text-sm font-semibold text-gray-700">{{ $block['title'] }}</h2>
                </div>
            @endif
            <div class="restock-grid-wrap restock-grid-{{ $block['kind'] }} p-2 @if($restockPipelineLightHeaders) restock-pipeline-light @endif" data-testid="restock-grid-scroll-wrap">
                <div data-block-grid="{{ $block['id'] }}" data-block-kind="{{ $block['kind'] }}"></div>
            </div>
            <p class="border-t border-gray-100 px-4 py-1.5 text-xs text-gray-500">
                Wide sheet: drag the scrollbar below the grid, or use the mouse wheel over the grid to scroll columns left/right.
            </p>
        </section>
    @empty
        <div class="rounded-xl border border-gray-200 bg-white p-8 text-center text-gray-500">
            No cells seeded. Try Sync SKUs.
        </div>
    @endforelse
    </div>

    <div x-show="receiveModalOpen" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @click.self="receiveModalOpen = false">
        <div class="w-full max-w-2xl rounded-xl border border-gray-200 bg-white p-5 shadow-xl">
            <h3 class="text-lg font-semibold text-gray-900">Receive into warehouse</h3>
            <p class="mt-1 text-sm text-gray-500">Adjust received qty per SKU. Any shortfall vs shipped is recorded as missing.</p>
            <div class="mt-4 grid gap-3 sm:grid-cols-2">
                <div>
                    <label for="receive-date" class="block text-sm font-medium text-gray-700">Date</label>
                    <input id="receive-date" type="date" x-model="receiveForm.date"
                           class="mt-1 w-full rounded-md border border-gray-300 px-3 py-2 text-sm">
                </div>
                <div>
                    <label for="receive-invoice" class="block text-sm font-medium text-gray-700">Invoice (optional)</label>
                    <input id="receive-invoice" type="text" x-model="receiveForm.invoice" placeholder="Invoice number"
                           class="mt-1 w-full rounded-md border border-gray-300 px-3 py-2 text-sm">
                </div>
            </div>
            <div class="mt-4 max-h-72 overflow-y-auto rounded-lg border border-gray-200">
            <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="sticky top-0 bg-gray-50">
                        <tr>
                            <th class="px-3 py-2 text-left font-medium text-gray-600">SKU</th>
                            <th class="px-3 py-2 text-right font-medium text-gray-600">Shipped</th>
                            <th class="px-3 py-2 text-right font-medium text-gray-600">Receive</th>
                            <th class="px-3 py-2 text-right font-medium text-gray-600">Missing</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <template x-for="(line, idx) in receiveLines" :key="line.id">
                            <tr>
                                <td class="px-3 py-2 text-gray-900" x-text="line.label"></td>
                                <td class="px-3 py-2 text-right tabular-nums text-gray-600" x-text="line.shipped"></td>
                                <td class="px-3 py-2 text-right">
                                    <input type="number" min="0" x-model.number="receiveLines[idx].qty"
                                           class="w-20 rounded border border-gray-300 px-2 py-1 text-right text-sm tabular-nums">
                                </td>
                                <td class="px-3 py-2 text-right tabular-nums text-red-700" x-text="receiveShortfall(line)"></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
                </div>
            </div>
            <p x-show="receiveLines.length === 0" class="mt-4 text-sm text-gray-500">No shipped quantity on the selected row(s).</p>
            <div class="mt-5 flex justify-end gap-2">
                <button type="button" @click="receiveModalOpen = false"
                        class="rounded-md border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                    Cancel
                </button>
                <button type="button" @click="receive()" :disabled="receiving || receiveLines.length === 0 || !hasReceiveQty()"
                        class="rounded-md bg-green-600 px-4 py-2 text-sm font-medium text-white hover:bg-green-700 disabled:opacity-50">
                    <span x-text="receiving ? 'Receiving…' : 'Confirm receive'"></span>
                </button>
            </div>
        </div>
    </div>

    <div x-show="imagePreviewOpen" x-cloak data-testid="restock-image-preview-dialog"
         class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4"
         @click.self="closeSectionImagePreview()"
         @keydown.escape.window="imagePreviewOpen && closeSectionImagePreview()">
        <div class="relative max-h-[90vh] max-w-[min(90vw,42rem)] rounded-xl border border-gray-200 bg-white p-4 shadow-xl"
             role="dialog" aria-modal="true" :aria-label="imagePreviewTitle || 'Product image'">
            <button type="button" @click="closeSectionImagePreview()"
                    class="absolute right-3 top-3 rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50"
                    aria-label="Close image preview">
                Close
            </button>
            <p x-show="imagePreviewTitle" class="mb-3 max-w-[calc(90vw-5rem)] truncate pr-20 text-sm font-medium text-gray-900"
               x-text="imagePreviewTitle"></p>
            <img :src="imagePreviewUrl" alt=""
                 class="mx-auto max-h-[min(80vh,36rem)] w-auto max-w-full rounded-lg object-contain"
                 x-on:error="imagePreviewUrl = defaultImageUrl">
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script src="{{ asset('vendor/tabulator/tabulator.min.js') }}"></script>
<script>
function restockSheetPage() {
    return {
        grid: @json($grid),
        canEdit: @json($canEdit),
        receiveReady: @json($receiveReady),
        saveUrl: @json(route('restock.sheets.update', $sheet)),
        moveUrl: @json(route('restock.sheets.move', $sheet)),
        receiveUrl: @json(route('restock.sheets.receive', $sheet)),
        defaultImageUrl: @json(asset('images/default-item.svg')),
        tables: {},
        blockMeta: {},
        selectionCount: 0,
        saving: false,
        moving: false,
        receiving: false,
        receiveModalOpen: false,
        imagePreviewOpen: false,
        imagePreviewUrl: '',
        imagePreviewTitle: '',
        receiveLines: [],
        receiveForm: {
            date: @json(now()->toDateString()),
            invoice: '',
        },
        flash: '',
        error: '',
        appearance: @json($appearance ?? 'system'),

        restockPipelineThemeIsLight() {
            if (this.appearance === 'light') {
                return true;
            }
            if (this.appearance === 'dark') {
                return false;
            }
            return !window.matchMedia('(prefers-color-scheme: dark)').matches;
        },

        syncRestockGridWrapTheme() {
            const light = this.restockPipelineThemeIsLight();
            document.querySelectorAll('.restock-grid-wrap').forEach((wrap) => {
                wrap.classList.toggle('restock-pipeline-light', light);
            });
        },

        applyPipelineHeaderStyles(table) {
            const wrap = table.element.closest('.restock-grid-wrap');
            if (!wrap?.classList.contains('restock-pipeline-light')) {
                return;
            }

            const stages = {
                restock: { bg: '#dbeafe', color: '#1e3a8a', border: '#93c5fd' },
                production: { bg: '#fef3c7', color: '#92400e', border: '#fcd34d' },
                shipped: { bg: '#f3f4f6', color: '#1f2937', border: '#d1d5db' },
                stock: { bg: '#d1fae5', color: '#065f46', border: '#6ee7b7' },
            };
            const isFlat = wrap.classList.contains('restock-grid-flat');

            for (const [key, style] of Object.entries(stages)) {
                const selector = isFlat
                    ? `.tabulator-header .tabulator-col.restock-col-${key}`
                    : `.tabulator-header .tabulator-col.tabulator-col-group.tabulator-col-group-${key}`;

                wrap.querySelectorAll(selector).forEach((col) => {
                    col.style.setProperty('background-color', style.bg, 'important');
                    col.style.setProperty('color', style.color, 'important');
                    col.style.setProperty('border-bottom', `1px solid ${style.border}`, 'important');
                    const title = col.querySelector('.tabulator-col-title');
                    if (title) {
                        title.style.setProperty('color', style.color, 'important');
                        title.style.fontWeight = '700';
                    }
                });
            }
        },

        init() {
            if (typeof Tabulator === 'undefined') {
                this.error = 'Grid library failed to load. Try refreshing the page.';
                return;
            }

            this.syncRestockGridWrapTheme();

            this.$nextTick(() => {
                for (const block of this.grid.blocks ?? []) {
                    const el = document.querySelector(`[data-block-grid="${block.id}"]`);
                    if (!el) continue;

                    const isMatrix = block.kind === 'matrix';
                    const table = new Tabulator(el, {
                        data: block.rows,
                        index: '_rowKey',
                        renderVertical: 'basic',
                        layout: 'fitDataTable',
                        columnHeaderVertAlign: 'middle',
                        selectableRows: this.canEdit,
                        selectableRowsCheck: (row) => row.getData()._type === 'data',
                        columnDefaults: { headerHozAlign: 'center', hozAlign: 'right', widthGrow: 0, headerSort: false },
                        columns: block.kind === 'flat'
                            ? this.buildFlatColumns()
                            : this.buildMatrixColumns(block.sizes ?? []),
                        rowFormatter: (row) => this.formatRow(row),
                    });

                    this.blockMeta[block.id] = {
                        kind: block.kind,
                        sizes: block.sizes ?? [],
                    };
                    this.tables[block.id] = table;
                    if (isMatrix) {
                        table.on('columnResized', () => this.collapseMatrixSubHeader(table));
                    }
                    table.on('cellEdited', (cell) => {
                        this.recalcTotalsAfterEdit(table, block.id, cell);
                    });
                    table.on('tableBuilt', () => {
                        if (isMatrix) {
                            this.collapseMatrixSubHeader(table);
                        }
                        this.releaseTabulatorInternalScroll(table);
                        this.applyPipelineHeaderStyles(table);
                    });
                    table.on('rowSelectionChanged', () => {
                        this.syncSelectionCount();
                        this.syncCheckboxCells(table);
                    });

                    const scrollWrap = el.closest('.restock-grid-wrap');
                    if (scrollWrap) {
                        this.bindHorizontalWheelScroll(scrollWrap);
                    }
                }
            });
        },

        bindHorizontalWheelScroll(wrap) {
            if (!wrap || wrap.dataset.restockWheelBound === '1') {
                return;
            }

            wrap.dataset.restockWheelBound = '1';
            wrap.addEventListener('wheel', (event) => {
                if (wrap.scrollWidth <= wrap.clientWidth + 1) {
                    return;
                }

                if (Math.abs(event.deltaX) > Math.abs(event.deltaY)) {
                    return;
                }

                wrap.scrollLeft += event.deltaY;
                event.preventDefault();
            }, { passive: false });
        },

        releaseTabulatorInternalScroll(table) {
            const root = table.element;
            if (!root) {
                return;
            }

            root.style.overflow = 'visible';
            root.querySelectorAll('.tabulator-header, .tabulator-header-contents, .tabulator-tableholder').forEach((el) => {
                el.style.overflow = 'visible';
                el.style.height = 'auto';
                el.style.maxHeight = 'none';
            });
        },

        openSectionImagePreview(url, title) {
            this.imagePreviewUrl = url || this.defaultImageUrl;
            this.imagePreviewTitle = title || '';
            this.imagePreviewOpen = true;
        },

        closeSectionImagePreview() {
            this.imagePreviewOpen = false;
        },

        async parseJsonResponse(res) {
            const text = await res.text();
            try {
                return JSON.parse(text);
            } catch {
                throw new Error('Unexpected server response. Try refreshing the page.');
            }
        },

        async persistQuantities() {
            if (!this.canEdit) return;

            const cells = this.collectCells();
            if (!cells.length) return;

            const res = await fetch(this.saveUrl, {
                method: 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ cells }),
            });
            const data = await this.parseJsonResponse(res);
            if (!res.ok) {
                throw new Error(data.message || 'Failed to save quantities');
            }
        },

        collapseMatrixSubHeader(table) {
            const root = table.element.closest('.restock-grid-matrix');
            if (!root) return;

            root.querySelectorAll('.tabulator-header .tabulator-col-group-cols').forEach((el) => {
                el.style.setProperty('display', 'none', 'important');
                el.style.setProperty('height', '0', 'important');
                el.style.setProperty('border', 'none', 'important');
            });
        },

        syncCheckboxCells(table) {
            for (const row of table.getRows()) {
                if (row.getData()._type !== 'data') continue;
                const cell = row.getCell('_select');
                if (!cell) continue;
                const checkbox = cell.getElement().querySelector('input[type="checkbox"]');
                if (checkbox) checkbox.checked = row.isSelected();
            }
        },

        buildFrozenColumns() {
            const cols = [this.buildImageColumn()];

            if (this.canEdit) {
                cols.push(this.buildCheckboxColumn());
            }

            cols.push(this.buildColorColumn());

            return cols;
        },

        buildImageColumn() {
            return {
                title: '',
                field: '_image',
                width: 72,
                widthGrow: 0,
                hozAlign: 'center',
                headerHozAlign: 'center',
                vertAlign: 'middle',
                editor: false,
                formatter: (cell) => this.formatImageCell(cell),
            };
        },

        formatImageCell(cell) {
            const data = cell.getRow().getData();

            if (data._type !== 'section') {
                return '';
            }

            const img = document.createElement('img');
            img.src = data.image_url || this.defaultImageUrl;
            img.alt = '';
            img.className = 'restock-section-image h-9 w-9 rounded border border-gray-200 object-cover';
            img.onerror = () => { img.onerror = null; img.src = this.defaultImageUrl; };
            img.addEventListener('click', (event) => {
                event.stopPropagation();
                const title = data.name || data.pcode || '';
                this.openSectionImagePreview(data.image_url, title);
            });

            return img;
        },

        buildCheckboxColumn() {
            return {
                title: '',
                field: '_select',
                width: 26,
                minWidth: 26,
                widthGrow: 0,
                hozAlign: 'center',
                headerHozAlign: 'center',
                vertAlign: 'middle',
                editor: false,
                formatter: (cell) => this.formatCheckboxCell(cell),
                titleFormatter: 'rowSelection',
            };
        },

        formatCheckboxCell(cell) {
            const row = cell.getRow();

            if (row.getData()._type !== 'data') {
                return '';
            }

            const checkbox = document.createElement('input');
            checkbox.type = 'checkbox';
            checkbox.setAttribute('aria-label', 'Select row');
            checkbox.checked = row.isSelected();
            checkbox.addEventListener('click', (event) => {
                event.stopPropagation();
                row.toggleSelect();
            });

            return checkbox;
        },

        buildColorColumn() {
            return {
                title: 'Color',
                field: 'color_name',
                width: 220,
                widthGrow: 0,
                hozAlign: 'left',
                headerHozAlign: 'left',
                vertAlign: 'middle',
                editor: false,
                formatter: (cell) => this.formatColorCell(cell),
            };
        },

        formatColorCell(cell) {
            const data = cell.getRow().getData();

            if (data._type === 'section') {
                const wrap = document.createElement('div');
                wrap.className = 'min-w-0';

                const name = document.createElement('div');
                name.className = 'restock-section-title font-semibold text-gray-900 leading-tight';
                const displayName = data.name || data.pcode || '';
                name.title = displayName;

                if (data.group_url) {
                    const link = document.createElement('a');
                    link.href = data.group_url;
                    link.target = '_blank';
                    link.rel = 'noopener noreferrer';
                    link.className = 'text-blue-700 hover:text-blue-900 hover:underline';
                    link.textContent = displayName;
                    name.appendChild(link);
                } else {
                    name.textContent = displayName;
                }

                const pcode = document.createElement('div');
                pcode.className = 'restock-section-title font-mono text-xs text-gray-500';
                pcode.textContent = data.pcode || '';

                wrap.append(name, pcode);

                return wrap;
            }

            if (data._type === 'summary') {
                const total = document.createElement('span');
                total.className = 'font-semibold text-gray-800';
                total.textContent = data.color_name ?? 'Total';
                return total;
            }

            const label = data.color_name ?? '';

            if (data.color_url) {
                const link = document.createElement('a');
                link.href = data.color_url;
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
                link.className = 'text-blue-700 hover:text-blue-900 hover:underline';
                link.textContent = label;

                return link;
            }

            return document.createTextNode(label);
        },

        buildMatrixColumns(sizes) {
            const cols = this.buildFrozenColumns();

            const stages = [
                { key: 'restock', title: 'Restock', groupClass: 'tabulator-col-group-restock', editable: true },
                { key: 'production', title: 'Production', groupClass: 'tabulator-col-group-production', editable: true },
                { key: 'shipped', title: 'Shipped', groupClass: 'tabulator-col-group-shipped', editable: true },
                { key: 'stock', title: 'Stock', groupClass: 'tabulator-col-group-stock', editable: false },
            ];

            for (const stage of stages) {
                const children = sizes.map((size) => {
                    const prefix = this.sizePrefix(size);
                    const field = prefix + stage.key;

                    return {
                        title: '',
                        field,
                        cssClass: 'restock-col-' + stage.key,
                        width: 58,
                        widthGrow: 0,
                        vertAlign: 'middle',
                        editor: stage.editable && this.canEdit ? 'number' : false,
                        editable: (cell) => this.canEditMatrixCell(cell, size, stage.editable),
                        formatter: (cell) => this.formatQtyCell(cell, size),
                    };
                });

                if (sizes.length > 1) {
                    children.push({
                        title: '',
                        field: stage.key + '_total',
                        cssClass: 'restock-col-' + stage.key,
                        width: 72,
                        widthGrow: 0,
                        vertAlign: 'middle',
                        editor: false,
                        hozAlign: 'right',
                        formatter: (cell) => this.formatQtyCell(cell, null),
                    });
                }

                cols.push({ title: stage.title, cssClass: stage.groupClass, columns: children });
            }

            return cols;
        },

        buildFlatColumns() {
            const cols = this.buildFrozenColumns();

            const stages = [
                { key: 'restock', title: 'Restock', groupClass: 'tabulator-col-group-restock', editable: true },
                { key: 'production', title: 'Production', groupClass: 'tabulator-col-group-production', editable: true },
                { key: 'shipped', title: 'Shipped', groupClass: 'tabulator-col-group-shipped', editable: true },
                { key: 'stock', title: 'Stock', groupClass: 'tabulator-col-group-stock', editable: false },
            ];

            for (const stage of stages) {
                cols.push({
                    title: stage.title,
                    field: stage.key,
                    cssClass: 'restock-col-' + stage.key,
                    width: 108,
                    minWidth: 108,
                    widthGrow: 0,
                    vertAlign: 'middle',
                    editor: stage.editable && this.canEdit ? 'number' : false,
                    editable: (cell) => this.canEditFlatCell(cell, stage.editable),
                    formatter: (cell) => this.formatQtyCell(cell, '—'),
                });
            }

            return cols;
        },

        canEditMatrixCell(cell, size, stageEditable) {
            if (!this.canEdit || !stageEditable) return false;

            const row = cell.getRow().getData();
            if (row._type !== 'data') return false;

            return (row.parent_sizes ?? []).includes(size);
        },

        canEditFlatCell(cell, stageEditable) {
            if (!this.canEdit || !stageEditable) return false;

            const type = cell.getRow().getData()._type;
            return type === 'data';
        },

        formatQtyCell(cell, size) {
            const row = cell.getRow().getData();
            const el = cell.getElement();

            el.classList.remove('restock-na-cell', 'restock-size-label-cell');

            if (row._type === 'section') {
                const parentSizes = row.sizes ?? [];

                if (size === null) {
                    if (parentSizes.length <= 1) {
                        el.classList.add('restock-na-cell');
                        return '—';
                    }
                    el.classList.add('restock-size-label-cell');
                    return 'Total';
                }

                if (!parentSizes.includes(size)) {
                    el.classList.add('restock-na-cell');
                    return '—';
                }

                el.classList.add('restock-size-label-cell');
                return size;
            }

            if (row._type === 'summary') {
                if (size !== null && size !== '—' && !(row.parent_sizes ?? []).includes(size)) {
                    el.classList.add('restock-na-cell');
                    return '—';
                }
                return cell.getValue() ?? 0;
            }

            if (row._type !== 'data') {
                return '';
            }

            if (size !== null && size !== '—' && !(row.parent_sizes ?? []).includes(size)) {
                el.classList.add('restock-na-cell');
                return '—';
            }

            return cell.getValue() ?? 0;
        },

        sizePrefix(size) {
            if (size === '—') return '';
            return size.toLowerCase().replace(/[. ]/g, '_') + '_';
        },

        pipelineQtyField(field) {
            if (!field || field.endsWith('_total')) {
                return false;
            }
            if (field === 'restock' || field === 'production' || field === 'shipped') {
                return true;
            }

            return field.endsWith('_restock') || field.endsWith('_production') || field.endsWith('_shipped');
        },

        sumStageAcrossSizes(rowData, sizes, stage) {
            let sum = 0;
            for (const size of sizes) {
                const prefix = this.sizePrefix(size);
                sum += Math.max(0, Number(rowData[prefix + stage] ?? 0));
            }

            return sum;
        },

        recalcTotalsAfterEdit(table, blockId, cell) {
            const field = cell.getField();
            if (!this.pipelineQtyField(field)) {
                return;
            }

            const row = cell.getRow();
            const data = row.getData();
            if (data._type !== 'data' || !data.pcode) {
                return;
            }

            const sizes = data.parent_sizes ?? [];
            if (sizes.length > 1) {
                const rowTotals = {};
                for (const stage of ['restock', 'production', 'shipped', 'stock']) {
                    rowTotals[stage + '_total'] = this.sumStageAcrossSizes(data, sizes, stage);
                }
                row.update(rowTotals);
            }

            this.recalcParentSummaryRow(table, data.pcode, sizes);
        },

        recalcParentSummaryRow(table, pcode, parentSizes) {
            const summaryRow = table.getRow('summary:' + pcode);
            if (!summaryRow) {
                return;
            }

            const colorRows = table.getRows()
                .map((row) => row.getData())
                .filter((row) => row._type === 'data' && row.pcode === pcode);

            if (colorRows.length === 0 || parentSizes.length === 0) {
                return;
            }

            const updates = { color_name: 'Total' };
            let restockGrand = 0;
            let productionGrand = 0;
            let shippedGrand = 0;
            let stockGrand = 0;

            for (const size of parentSizes) {
                const prefix = this.sizePrefix(size);
                let sizeRestock = 0;
                let sizeProduction = 0;
                let sizeShipped = 0;
                let sizeStock = 0;

                for (const colorRow of colorRows) {
                    sizeRestock += Math.max(0, Number(colorRow[prefix + 'restock'] ?? 0));
                    sizeProduction += Math.max(0, Number(colorRow[prefix + 'production'] ?? 0));
                    sizeShipped += Math.max(0, Number(colorRow[prefix + 'shipped'] ?? 0));
                    sizeStock += Math.max(0, Number(colorRow[prefix + 'stock'] ?? 0));
                }

                updates[prefix + 'restock'] = sizeRestock;
                updates[prefix + 'production'] = sizeProduction;
                updates[prefix + 'shipped'] = sizeShipped;
                updates[prefix + 'stock'] = sizeStock;

                restockGrand += sizeRestock;
                productionGrand += sizeProduction;
                shippedGrand += sizeShipped;
                stockGrand += sizeStock;
            }

            if (parentSizes.length > 1) {
                updates.restock_total = restockGrand;
                updates.production_total = productionGrand;
                updates.shipped_total = shippedGrand;
                updates.stock_total = stockGrand;
            }

            summaryRow.update(updates);
            this.formatRow(summaryRow);
        },

        formatRow(row) {
            const data = row.getData();
            const el = row.getElement();

            el.classList.remove('restock-section-row', 'restock-section-divider', 'restock-data-row', 'restock-summary-row');

            if (data._type === 'section') {
                el.classList.add('restock-section-row');
                if (data._section_divider) {
                    el.classList.add('restock-section-divider');
                }
                el.style.height = '';
                return;
            }

            if (data._type === 'data') {
                el.classList.add('restock-data-row');
                el.style.height = '';
                this.formatUrgentRow(row);
                return;
            }

            if (data._type === 'summary') {
                el.classList.add('restock-summary-row');
                el.style.height = '';
            }
        },

        formatUrgentRow(row) {
            const data = row.getData();
            Object.entries(data._meta || {}).forEach(([prefix, meta]) => {
                if (!meta?.is_urgent) return;
                ['restock', 'production', 'shipped'].forEach((stage) => {
                    const cell = row.getCell(prefix + stage);
                    if (cell) cell.getElement().classList.add('restock-urgent-cell');
                });
            });
        },

        collectCellsFromRows(rows) {
            const cells = [];
            for (const row of rows) {
                if (row._type !== 'data') continue;
                for (const meta of Object.values(row._meta || {})) {
                    if (meta?.cell_id) cells.push({ id: meta.cell_id });
                }
            }
            return cells;
        },

        selectedRows() {
            const rows = [];
            for (const block of this.grid.blocks ?? []) {
                const table = this.tables[block.id];
                if (!table) continue;
                rows.push(...table.getSelectedRows().map((row) => row.getData()));
            }
            return rows;
        },

        syncSelectionCount() {
            this.selectionCount = this.selectedRows().length;
        },

        hasSelection() {
            return this.selectionCount > 0;
        },

        applyGrid(grid) {
            if (!grid || !Array.isArray(grid.blocks)) {
                this.error = 'Could not refresh the sheet grid.';
                return;
            }

            this.grid = grid;

            for (const block of grid.blocks) {
                const table = this.tables[block.id];
                if (!table) continue;

                const rows = block.rows ?? [];
                const isMatrix = block.kind === 'matrix';

                table.replaceData(rows).then(() => {
                    if (isMatrix) this.collapseMatrixSubHeader(table);
                    this.releaseTabulatorInternalScroll(table);
                    table.redraw(true);
                    table.deselectRow();
                    for (const row of table.getRows()) {
                        this.formatRow(row);
                    }
                    this.syncSelectionCount();
                }).catch(() => {
                    this.error = 'Failed to refresh the sheet table.';
                });
            }
        },

        async move(direction) {
            if (!this.canEdit) return;
            const rows = this.selectedRows();
            if (!rows.length) return;

            const cells = this.collectCellsFromRows(rows);
            if (!cells.length) return;

            this.moving = true;
            this.flash = '';
            this.error = '';
            try {
                await this.persistQuantities();

                const res = await fetch(this.moveUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({ direction, cells }),
                });
                const data = await this.parseJsonResponse(res);
                if (!res.ok) throw new Error(data.message || 'Move failed');
                if (data.grid) this.applyGrid(data.grid);
                this.flash = data.message || 'Moved.';
            } catch (e) {
                this.error = e.message || 'Move failed';
            } finally {
                this.moving = false;
            }
        },

        buildReceiveLines(rows) {
            const lines = [];
            for (const row of rows) {
                if (row._type !== 'data') continue;
                for (const [prefix, meta] of Object.entries(row._meta || {})) {
                    const shipped = Number(row[prefix + 'shipped'] ?? 0);
                    if (!meta?.cell_id || shipped <= 0) continue;
                    const code = meta.item_code || row.color_name;
                    const size = meta.size_label && meta.size_label !== '—' ? ` · ${meta.size_label}` : '';
                    lines.push({
                        id: meta.cell_id,
                        label: `${code}${size}`,
                        shipped,
                        qty: shipped,
                    });
                }
            }
            return lines;
        },

        receiveShortfall(line) {
            const shipped = Number(line.shipped ?? 0);
            const qty = Math.max(0, Number(line.qty ?? 0));

            return Math.max(0, shipped - qty);
        },

        hasReceiveQty() {
            return this.receiveLines.some((line) => Number(line.qty ?? 0) > 0);
        },

        openReceiveModal() {
            if (!this.canEdit || !this.receiveReady || !this.hasSelection()) return;
            this.receiveLines = this.buildReceiveLines(this.selectedRows());
            this.receiveModalOpen = true;
        },

        async receive() {
            if (!this.canEdit || !this.receiveReady) return;
            if (!this.receiveLines.length || !this.hasReceiveQty()) return;

            const cells = this.receiveLines
                .filter((line) => Number(line.qty ?? 0) > 0)
                .map((line) => ({
                    id: line.id,
                    qty: Math.max(0, Number(line.qty)),
                }));

            this.receiving = true;
            this.flash = '';
            this.error = '';
            try {
                await this.persistQuantities();

                const res = await fetch(this.receiveUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({
                        date: this.receiveForm.date,
                        invoice: this.receiveForm.invoice || null,
                        cells,
                    }),
                });
                const data = await this.parseJsonResponse(res);
                if (!res.ok) throw new Error(data.message || 'Receive failed');
                if (data.grid) this.applyGrid(data.grid);
                this.receiveModalOpen = false;
                this.receiveLines = [];
                this.flash = data.transaction_url
                    ? `${data.message} Transaction #${data.transaction_id}.`
                    : (data.message || 'Received.');
            } catch (e) {
                this.error = e.message || 'Receive failed';
            } finally {
                this.receiving = false;
            }
        },

        collectCells() {
            const cells = [];
            for (const block of this.grid.blocks ?? []) {
                const table = this.tables[block.id];
                if (!table) continue;
                for (const row of table.getData()) {
                    if (row._type !== 'data') continue;
                    for (const [prefix, meta] of Object.entries(row._meta || {})) {
                        if (!meta?.cell_id) continue;
                        cells.push({
                            id: meta.cell_id,
                            qty_restock: Number(row[prefix + 'restock'] ?? 0),
                            qty_production: Number(row[prefix + 'production'] ?? 0),
                            qty_shipped: Number(row[prefix + 'shipped'] ?? 0),
                        });
                    }
                }
            }
            return cells;
        },

        async save() {
            if (!this.canEdit) return;
            this.saving = true;
            this.flash = '';
            this.error = '';
            try {
                const res = await fetch(this.saveUrl, {
                    method: 'PUT',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({ cells: this.collectCells() }),
                });
                const data = await this.parseJsonResponse(res);
                if (!res.ok) throw new Error(data.message || 'Save failed');
                this.flash = data.message || 'Saved.';
            } catch (e) {
                this.error = e.message || 'Save failed';
            } finally {
                this.saving = false;
            }
        },
    };
}
</script>
@endpush
