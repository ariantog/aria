@php
$result = is_array($actionResult ?? null) ? $actionResult : [];
if ($result === []) {
    return;
}
$action = (string) ($result['action'] ?? '');
$execute = (bool) ($result['execute'] ?? false);
$diag = is_array($result['diagnostics'] ?? null) ? $result['diagnostics'] : [];
$fmtQty = static function (float|int|string|null $n): string {
    $f = (float) ($n ?? 0);
    if (abs($f - round($f)) < 0.0001) {
        return (string) (int) round($f);
    }
    return rtrim(rtrim(number_format($f, 2, '.', ''), '0'), '.');
};
@endphp

<div class="rounded-xl border border-indigo-200 bg-indigo-50/50 shadow-sm dark:border-indigo-800 dark:bg-indigo-950/30" data-testid="omnichannel-tools-action-result">
    <div class="border-b border-indigo-200/80 px-4 py-3 dark:border-indigo-800/80">
        <p class="text-sm font-semibold text-indigo-900 dark:text-indigo-100">
            Hasil: {{ match($action) {
                'backfill' => 'Backfill reservasi',
                'apply' => 'Apply reconcile',
                default => ucfirst($action),
            } }}
            @if($execute)
            <span class="ml-1 rounded bg-indigo-200 px-1.5 py-0.5 text-[10px] uppercase dark:bg-indigo-900">eksekusi</span>
            @else
            <span class="ml-1 rounded bg-gray-200 px-1.5 py-0.5 text-[10px] uppercase text-gray-700 dark:bg-gray-700 dark:text-gray-200">dry-run</span>
            @endif
        </p>
        @if(filled($result['message'] ?? null))
        <p class="mt-1 text-xs text-indigo-800/90 dark:text-indigo-200/90">{{ $result['message'] }}</p>
        @endif
    </div>
    <div class="grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-4">
        @if($action === 'backfill' && is_array($result['stats'] ?? null))
        @php $st = $result['stats']; @endphp
        <div class="rounded-lg border border-white/60 bg-white/70 px-3 py-2 dark:border-indigo-900/40 dark:bg-gray-900/40">
            <p class="text-[10px] font-semibold uppercase text-gray-500">Orders scanned</p>
            <p class="mt-1 text-sm font-medium text-gray-900 dark:text-gray-100">{{ (int) ($st['orders_scanned'] ?? 0) }}</p>
        </div>
        <div class="rounded-lg border border-white/60 bg-white/70 px-3 py-2 dark:border-indigo-900/40 dark:bg-gray-900/40">
            <p class="text-[10px] font-semibold uppercase text-gray-500">Reservation lines</p>
            <p class="mt-1 text-sm font-medium text-gray-900 dark:text-gray-100">{{ (int) ($st['reservation_lines'] ?? 0) }}</p>
        </div>
        @endif
        @if($action === 'apply' && is_array($result['applied'] ?? null))
        @php $ap = $result['applied']; @endphp
        <div class="rounded-lg border border-white/60 bg-white/70 px-3 py-2 dark:border-indigo-900/40 dark:bg-gray-900/40">
            <p class="text-[10px] font-semibold uppercase text-gray-500">Updated</p>
            <p class="mt-1 text-sm font-medium text-gray-900 dark:text-gray-100">{{ (int) ($ap['updated'] ?? 0) }}</p>
        </div>
        <div class="rounded-lg border border-white/60 bg-white/70 px-3 py-2 dark:border-indigo-900/40 dark:bg-gray-900/40">
            <p class="text-[10px] font-semibold uppercase text-gray-500">Created</p>
            <p class="mt-1 text-sm font-medium text-gray-900 dark:text-gray-100">{{ (int) ($ap['created'] ?? 0) }}</p>
        </div>
        @endif
        @if($diag !== [])
        <div class="rounded-lg border border-white/60 bg-white/70 px-3 py-2 dark:border-indigo-900/40 dark:bg-gray-900/40">
            <p class="text-[10px] font-semibold uppercase text-gray-500">Active Σ reservasi</p>
            <p class="mt-1 text-sm font-medium text-gray-900 dark:text-gray-100">{{ $fmtQty($diag['reservation_qty_active_sum'] ?? 0) }}</p>
        </div>
        <div class="rounded-lg border border-white/60 bg-white/70 px-3 py-2 dark:border-indigo-900/40 dark:bg-gray-900/40">
            <p class="text-[10px] font-semibold uppercase text-gray-500">on_order Σ</p>
            <p class="mt-1 text-sm font-medium text-gray-900 dark:text-gray-100">{{ $fmtQty($diag['warehouse_item_on_order_sum'] ?? 0) }}</p>
        </div>
        @endif
    </div>
</div>