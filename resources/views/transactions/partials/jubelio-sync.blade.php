@if($jubelioSync['show_ui'] ?? false)
<div class="flex flex-col gap-3 rounded-lg border border-gray-200 bg-white px-4 py-3 shadow-sm print:hidden"
     data-testid="tx-jubelio-stock-sync"
     x-data="{
        confirmOpen: false,
        current: { whName: '', side: '', whType: '', adjustType: '' },
        openConfirm(side, whType, adjustType, whName) {
            this.current = { side, whType, adjustType, whName };
            this.confirmOpen = true;
        },
        submitAdjust() {
            this.$refs.adjustForm.action = '{{ url('/jubelio-transaction') }}/' + '{{ $transaction->id }}' + '/adjust-stok';
            document.getElementById('tx_adjust_side').value = this.current.side;
            document.getElementById('tx_adjust_whType').value = this.current.whType;
            document.getElementById('tx_adjust_adjustType').value = this.current.adjustType;
            this.$refs.adjustForm.submit();
        }
     }">
    <div class="flex flex-wrap items-center gap-2">
        <span class="text-sm font-semibold text-gray-900">Sinkron Jubelio</span>

        @if(($jubelioSync['mapping_missing'] ?? 0) > 0)
        <span class="text-xs text-amber-700">{{ $jubelioSync['mapping_missing'] }} baris belum terhubung — push hanya baris terhubung; yang dilewati dicatat di deskripsi.</span>
        @endif

        <a href="{{ route('jubelio.transaction.detail-sync', $transaction) }}"
           class="ml-auto text-xs font-medium text-blue-700 hover:underline">Detail</a>
    </div>

    <form method="POST" x-ref="adjustForm" class="hidden">
        @csrf
        <input type="hidden" name="side" id="tx_adjust_side">
        <input type="hidden" name="whType" id="tx_adjust_whType">
        <input type="hidden" name="adjustType" id="tx_adjust_adjustType">
    </form>

    <div x-show="confirmOpen" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @keydown.escape.window="confirmOpen = false">
        <div @click.away="confirmOpen = false" class="w-full max-w-md rounded-xl border border-gray-200 bg-white p-6 shadow-xl">
            <h3 class="text-lg font-bold text-gray-900">Push to Jubelio?</h3>
            <p class="mt-2 text-sm text-gray-500">
                Adjust stock for <strong x-text="current.whName"></strong> in Jubelio?
            </p>
            <div class="mt-6 flex justify-end gap-3">
                <button type="button" @click="confirmOpen = false" class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Cancel</button>
                <button type="button" @click="submitAdjust()" class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-medium text-white hover:bg-blue-800">Confirm &amp; Push</button>
            </div>
        </div>
    </div>

    <div class="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-start sm:gap-4">
        @if(in_array($jubelioSync['sync_cek'], ['S', 'B'], true))
            @php
                $whName = $jubelioSync['wh_a_name'] ?: ($transaction->sender->name ?? '-');
                $needsSync = $jubelioSync['adjust_type_a'] > 0;
                $isSynced = (bool) $transaction->a_submit_by;
                $hasWarning = $jubelioSync['warning_a'] ?? false;
                $disabled = ! $jubelioSync['jubelio_a'];
                $auditA = $jubelioSync['push_audit_a'] ?? [];
                $pushFailedA = ($auditA['status'] ?? null) === 'failed';
                $showRetryLabelA = $pushFailedA || ($auditA['status'] ?? null) === 'warning';
            @endphp
            <div class="flex flex-col gap-0.5" data-testid="tx-jubelio-sync-side-1">
                @if($isSynced)
                    <span class="inline-flex items-center gap-1 rounded-md border border-green-500/30 bg-green-50 px-3 py-1.5 text-xs font-medium text-green-700">
                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                        {{ $whName }} synced
                    </span>
                    @if(!empty($auditA['last_at']))
                    <span class="text-[10px] text-green-700" data-testid="tx-jubelio-sync-ok-1">OK · {{ $auditA['last_at'] }}</span>
                    @endif
                @elseif($hasWarning)
                    <a href="{{ route('jubelio.transaction.detail-sync', $transaction) }}"
                       class="inline-flex items-center rounded-md border border-yellow-400 bg-yellow-50 px-3 py-1.5 text-xs font-medium text-yellow-800 hover:bg-yellow-100"
                       data-testid="tx-jubelio-sync-warning-1">
                        {{ $whName }} — perlu konfirmasi
                    </a>
                @elseif($needsSync)
                    <button type="button"
                            @click="openConfirm(1, 2, {{ $jubelioSync['adjust_type_a'] }}, @js($whName))"
                            @if($disabled) disabled @endif
                            class="inline-flex items-center rounded-md px-3 py-1.5 text-xs font-medium text-white disabled:cursor-not-allowed disabled:opacity-40 {{ $showRetryLabelA ? 'border border-red-300 bg-red-700 hover:bg-red-800' : 'bg-blue-700 hover:bg-blue-800' }}"
                            data-testid="tx-jubelio-sync-push-1">
                        {{ $showRetryLabelA ? 'Retry Jubelio stock' : 'Push to Jubelio' }} — {{ $whName }}
                    </button>
                @endif
                @if(!empty($auditA['error']))
                <span class="max-w-md text-[10px] text-red-700" data-testid="tx-jubelio-sync-error-1">{{ $auditA['error'] }}</span>
                @endif
            </div>
        @endif

        @if(in_array($jubelioSync['sync_cek'], ['R', 'B'], true))
            @php
                $whName = $jubelioSync['wh_b_name'] ?: ($transaction->receiver->name ?? '-');
                $needsSync = $jubelioSync['adjust_type_b'] > 0;
                $isSynced = (bool) $transaction->b_submit_by;
                $hasWarning = $jubelioSync['warning_b'] ?? false;
                $disabled = ! $jubelioSync['jubelio_b'];
                $auditB = $jubelioSync['push_audit_b'] ?? [];
                $pushFailedB = ($auditB['status'] ?? null) === 'failed';
                $showRetryLabelB = $pushFailedB || ($auditB['status'] ?? null) === 'warning';
            @endphp
            <div class="flex flex-col gap-0.5" data-testid="tx-jubelio-sync-side-2">
                @if($isSynced)
                    <span class="inline-flex items-center gap-1 rounded-md border border-green-500/30 bg-green-50 px-3 py-1.5 text-xs font-medium text-green-700">
                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                        {{ $whName }} synced
                    </span>
                    @if(!empty($auditB['last_at']))
                    <span class="text-[10px] text-green-700" data-testid="tx-jubelio-sync-ok-2">OK · {{ $auditB['last_at'] }}</span>
                    @endif
                @elseif($hasWarning)
                    <a href="{{ route('jubelio.transaction.detail-sync', $transaction) }}"
                       class="inline-flex items-center rounded-md border border-yellow-400 bg-yellow-50 px-3 py-1.5 text-xs font-medium text-yellow-800 hover:bg-yellow-100"
                       data-testid="tx-jubelio-sync-warning-2">
                        {{ $whName }} — perlu konfirmasi
                    </a>
                @elseif($needsSync)
                    <button type="button"
                            @click="openConfirm(2, 1, {{ $jubelioSync['adjust_type_b'] }}, @js($whName))"
                            @if($disabled) disabled @endif
                            class="inline-flex items-center rounded-md px-3 py-1.5 text-xs font-medium text-white disabled:cursor-not-allowed disabled:opacity-40 {{ $showRetryLabelB ? 'border border-red-300 bg-red-700 hover:bg-red-800' : 'bg-blue-700 hover:bg-blue-800' }}"
                            data-testid="tx-jubelio-sync-push-2">
                        {{ $showRetryLabelB ? 'Retry Jubelio stock' : 'Push to Jubelio' }} — {{ $whName }}
                    </button>
                @endif
                @if(!empty($auditB['error']))
                <span class="max-w-md text-[10px] text-red-700" data-testid="tx-jubelio-sync-error-2">{{ $auditB['error'] }}</span>
                @endif
            </div>
        @endif
    </div>
</div>
@endif