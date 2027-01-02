{{-- What "Ambil status terbaru" found, per order. $results: see OmnichannelOrdersController::refreshOrderStatuses(). --}}
@php
$statusResultCounts = array_count_values(array_column($results, 'result'));
$statusResultSummary = implode(', ', array_filter([
    ($n = $statusResultCounts['cancelled'] ?? 0) ? "{$n} batal" : null,
    ($n = $statusResultCounts['moved'] ?? 0) ? "{$n} status berubah" : null,
    ($n = $statusResultCounts['unchanged'] ?? 0) ? "{$n} tidak berubah" : null,
    ($n = $statusResultCounts['no_answer'] ?? 0) ? "{$n} tidak dijawab marketplace" : null,
    ($n = $statusResultCounts['not_reached'] ?? 0) ? "{$n} belum sempat dicek" : null,
    ($n = $statusResultCounts['finished'] ?? 0) ? "{$n} sudah selesai (dilewati)" : null,
]));
@endphp
<div class="rounded-lg border border-gray-200 bg-white px-4 py-3 text-sm text-gray-800 shadow-sm dark:border-gray-700 dark:bg-gray-800/50 dark:text-gray-200"
     data-testid="omnichannel-order-status-results">
    <p class="font-medium">Status dari marketplace: {{ $statusResultSummary }}</p>
    @if(($statusResultCounts['not_reached'] ?? 0) > 0)
    <p class="mt-1 text-xs text-amber-900 dark:text-amber-200">Waktunya habis. Pilih order yang sama dan klik Ambil status terbaru lagi, Aria lanjut dengan sisanya.</p>
    @endif
    <div class="mt-2 max-h-80 overflow-auto">
        <table class="min-w-full text-left text-xs">
            <thead>
                <tr class="text-gray-500">
                    <th class="py-1 pr-4 font-medium">Order</th>
                    <th class="py-1 pr-4 font-medium">Status</th>
                    <th class="py-1 font-medium">Hasil</th>
                </tr>
            </thead>
            <tbody>
                @foreach($results as $result)
                @php
                    $statusBefore = ($result['before'] ?? '') !== '' ? $result['before'] : 'kosong';
                    $unitsBack = (float) ($result['units'] ?? 0);
                @endphp
                <tr class="border-t border-gray-100 align-top dark:border-gray-700" data-testid="omnichannel-order-status-result-{{ $result['order_ref'] }}">
                    <td class="py-1 pr-4 font-mono">{{ $result['order_ref'] }}</td>
                    <td @class(['py-1 pr-4', 'font-semibold' => in_array($result['result'], ['cancelled', 'moved'], true)])>
                        @if(in_array($result['result'], ['cancelled', 'moved'], true))
                        {{ $statusBefore }} → {{ $result['after'] }}
                        @elseif(in_array($result['result'], ['unchanged', 'no_answer'], true))
                        {{ $statusBefore }}
                        @else
                        —
                        @endif
                    </td>
                    <td class="py-1">
                        @switch($result['result'])
                            @case('cancelled')
                                Batal di marketplace.@if($unitsBack > 0) {{ rtrim(rtrim(number_format($unitsBack, 2, '.', ''), '0'), '.') }} unit kembali ke stok.@endif
                                @break
                            @case('moved')
                                Status diperbarui.
                                @break
                            @case('unchanged')
                                Tidak berubah di marketplace.
                                @break
                            @case('no_answer')
                                Marketplace tidak menjawab, status tidak diubah. Order lebih dari 30 hari bisa ditutup dengan Tandai selesai.
                                @break
                            @case('not_reached')
                                Belum sempat dicek.
                                @break
                            @case('finished')
                                Sudah selesai atau batal di Aria.
                                @break
                        @endswitch
                        {{ $result['where'] }}
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
