@php
    $result = is_array($fetchResult ?? null) ? $fetchResult : [];
    if ($result === [] || ! ($result['batch'] ?? false)) {
        return;
    }
    $summary = is_array($result['summary'] ?? null) ? $result['summary'] : [];
    $rows = is_array($result['results'] ?? null) ? $result['results'] : [];
    $channel = (string) ($result['channel'] ?? '');
@endphp

<div class="rounded-xl border border-blue-200 bg-blue-50 shadow-sm dark:border-blue-800 dark:bg-blue-950/30" data-testid="omnichannel-fetch-order-batch-result">
    <div class="border-b border-blue-200/80 px-4 py-3 dark:border-blue-800/80">
        <p class="text-sm font-semibold text-blue-900 dark:text-blue-100">Batch pull selesai</p>
        <p class="mt-0.5 text-xs text-blue-800/90 dark:text-blue-200/90">
            {{ (int) ($summary['total'] ?? 0) }} ref ·
            {{ (int) ($summary['ok'] ?? 0) }} ok ·
            {{ (int) ($summary['skipped_duplicate'] ?? 0) }} duplikat ·
            {{ (int) ($summary['refreshed'] ?? 0) }} refresh API ·
            {{ (int) ($summary['repaired'] ?? 0) }} diperbaiki ·
            {{ (int) ($summary['error'] ?? 0) }} error
        </p>
    </div>
    <div class="overflow-x-auto p-2">
        <table class="w-full min-w-[32rem] text-left text-sm" data-testid="fetch-order-batch-result-table">
            <thead>
                <tr class="border-b border-blue-200/60 text-[10px] font-semibold uppercase text-gray-600 dark:border-blue-900 dark:text-gray-400">
                    <th class="px-2 py-1.5">Order ref</th>
                    <th class="px-2 py-1.5">Hasil</th>
                    <th class="px-2 py-1.5">Status</th>
                    <th class="px-2 py-1.5">Catatan</th>
                </tr>
            </thead>
            <tbody>
                @foreach($rows as $row)
                    @php
                        $outcome = (string) ($row['outcome'] ?? ($row['error'] !== null ? 'error' : 'ok'));
                        $badge = match ($outcome) {
                            'refreshed' => ['label' => 'Refresh API', 'class' => 'bg-green-100 text-green-900 dark:bg-green-900/40 dark:text-green-100'],
                            'skipped_duplicate' => ['label' => 'Duplikat', 'class' => 'bg-gray-200 text-gray-800 dark:bg-gray-700 dark:text-gray-100'],
                            'repaired' => ['label' => 'Diperbaiki', 'class' => 'bg-amber-100 text-amber-900 dark:bg-amber-900/40 dark:text-amber-100'],
                            'error' => ['label' => 'Error', 'class' => 'bg-red-100 text-red-800 dark:bg-red-950/50 dark:text-red-100'],
                            default => ['label' => 'OK', 'class' => 'bg-green-100 text-green-900 dark:bg-green-900/40 dark:text-green-100'],
                        };
                        $note = $row['error'] ?? ($row['warning'] ?? '—');
                    @endphp
                    <tr class="border-b border-blue-100/80 dark:border-blue-900/40" data-testid="fetch-order-batch-row-{{ $row['order_ref'] ?? '' }}">
                        <td class="px-2 py-1.5 font-mono text-xs">{{ $row['order_ref'] ?? '—' }}</td>
                        <td class="px-2 py-1.5">
                            <span class="rounded px-1.5 py-0.5 text-[10px] font-semibold {{ $badge['class'] }}">{{ $badge['label'] }}</span>
                        </td>
                        <td class="px-2 py-1.5 text-xs">{{ $row['order_status'] ?? '—' }}</td>
                        <td class="px-2 py-1.5 text-xs text-gray-600 dark:text-gray-300">{{ $note }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <div class="flex flex-wrap gap-2 border-t border-blue-200/80 px-4 py-3 dark:border-blue-800/80">
        <a href="{{ route('omnichannel.fetch-order.index', ['channel' => request()->query('channel', $channel)]) }}" class="inline-flex h-9 items-center rounded-lg border border-gray-300 bg-white px-3 text-sm font-medium text-gray-600 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200">
            Tarik batch lain
        </a>
        <a href="{{ route('omnichannel.orders.index', ['view' => 'orders']) }}" class="inline-flex h-9 items-center rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800">
            Current orders
        </a>
    </div>
</div>