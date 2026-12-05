@if($marketplaceListingSync['show_ui'] ?? false)
<div class="flex flex-col gap-3 rounded-lg border border-violet-200 bg-white px-4 py-3 shadow-sm print:hidden"
     data-testid="tx-marketplace-listing-sync"
     x-data="{
        pushing: null,
        submitPush(side, mode) {
            this.pushing = side + '-' + mode;
            this.$refs.listingForm.querySelector('[name=side]').value = side;
            this.$refs.listingForm.querySelector('[name=mode]').value = mode;
            this.$refs.listingForm.submit();
        }
     }">
    <div class="flex flex-wrap items-center gap-2">
        <span class="text-sm font-semibold text-gray-900">Sinkron listing marketplace</span>
        @if(($marketplaceListingSync['allowlist_missing'] ?? 0) > 0)
        <span class="text-xs text-amber-700">
            {{ $marketplaceListingSync['allowlist_missing'] }} baris di luar pilot allowlist — dilewati pada jalur auto return.
        </span>
        @endif
        <span class="ml-auto text-[10px] text-gray-500">Shopee + TikTok Shop · tidak mengubah stok fisik</span>
    </div>

    <form method="POST" x-ref="listingForm" action="{{ route('transactions.marketplace-listing-sync', $transaction) }}" class="hidden">
        @csrf
        <input type="hidden" name="side" value="">
        <input type="hidden" name="mode" value="all">
    </form>

    <div class="flex flex-col gap-3">
        @foreach(($marketplaceListingSync['side_panels'] ?? []) as $panel)
        @php
            $side = (int) $panel['side'];
            $panelStatus = $panel['status'] ?? null;
            $isFailed = in_array($panelStatus, ['failed', 'partial'], true);
            $isSuccess = $panelStatus === 'success';
            $linkableCount = (int) ($panel['linkable_line_count'] ?? 0);
            $skippedUnlinked = $panel['skipped_unlinked'] ?? [];
            $btnLabel = $isFailed ? 'Sync semua marketplace' : 'Push listing';
            $retryLabel = 'Re-sync baris gagal saja';
        @endphp
        <div class="rounded-md border border-violet-100 bg-violet-50/40 p-2.5"
             data-testid="tx-marketplace-listing-side-{{ $side }}">
            <div class="flex flex-wrap items-start gap-2">
                <p class="text-xs font-medium text-gray-800">
                    {{ $panel['warehouse_name'] ?: 'Gudang' }}
                    <span class="font-normal text-gray-500">(sisi {{ $side === \App\Services\Jubelio\JubelioStockSync::SIDE_SENDER ? 'pengirim' : 'penerima' }})</span>
                </p>
                @if($panelStatus)
                <span class="text-[10px] font-medium {{ $isSuccess ? 'text-green-700' : ($isFailed ? 'text-red-700' : 'text-amber-700') }}"
                      data-testid="tx-marketplace-listing-panel-status-{{ $side }}">
                    {{ $panelStatus }}
                    @if(!empty($panel['last_run_at']))
                    <span class="font-normal text-gray-500">· {{ $panel['last_run_at'] }}</span>
                    @endif
                </span>
                @endif
            </div>

            @if(!empty($panel['last_run_summary']))
            <p class="mt-1 text-[10px] text-gray-600" data-testid="tx-marketplace-listing-run-summary-{{ $side }}">
                {{ $panel['last_run_summary'] }}
            </p>
            @endif

            @if($linkableCount === 0 && $skippedUnlinked === [])
            <p class="mt-1 text-[10px] text-amber-700" data-testid="tx-marketplace-listing-no-lines-{{ $side }}">
                Tidak ada baris item pada transaksi ini.
            </p>
            @elseif($linkableCount === 0)
            <p class="mt-1 text-[10px] text-amber-700" data-testid="tx-marketplace-listing-no-linked-{{ $side }}">
                Tidak ada SKU terhubung marketplace — push tidak akan memanggil API.
            </p>
            @endif

            @if($skippedUnlinked !== [])
            <div class="mt-2 rounded border border-amber-200 bg-amber-50/80 px-2 py-1.5"
                 data-testid="tx-marketplace-listing-skipped-unlinked-{{ $side }}">
                <p class="text-[10px] font-medium text-amber-900">SKU dilewati (belum link marketplace)</p>
                <ul class="mt-1 list-inside list-disc text-[10px] text-amber-800">
                    @foreach($skippedUnlinked as $skipRow)
                    <li data-testid="tx-marketplace-listing-skip-item-{{ $side }}-{{ $skipRow['item_id'] }}">
                        <span class="font-mono">{{ $skipRow['item_code'] ?: '#'.$skipRow['item_id'] }}</span>
                        — {{ $skipRow['reason'] }}
                    </li>
                    @endforeach
                </ul>
            </div>
            @endif

            @if(!empty($panel['channels']))
            <div class="mt-2 flex flex-col gap-1">
                @foreach($panel['channels'] as $channelRow)
                @php
                    $ch = $channelRow['channel'];
                    $chStatus = $channelRow['status'] ?? null;
                @endphp
                <div class="flex flex-wrap items-center gap-2 text-[10px] text-gray-600"
                     data-testid="tx-marketplace-listing-channel-{{ $side }}-{{ $ch }}">
                    <span class="font-medium text-gray-700">{{ $channelRow['label'] }}</span>
                    @if($chStatus)
                    <span class="{{ $chStatus === 'success' ? 'text-green-700' : ($chStatus === 'failed' ? 'text-red-700' : 'text-amber-700') }}">
                        {{ $chStatus }}
                    </span>
                    @endif
                    @if(!empty($channelRow['error']))
                    <span class="text-red-700">{{ $channelRow['error'] }}</span>
                    @endif
                </div>
                @endforeach
            </div>
            @endif

            <div class="mt-2 flex flex-wrap items-center gap-2">
                <button type="button"
                        class="inline-flex items-center gap-1 rounded-md px-2.5 py-1 text-xs font-medium text-white disabled:cursor-not-allowed disabled:opacity-50 {{ $isFailed ? 'bg-violet-800 hover:bg-violet-900' : 'bg-violet-700 hover:bg-violet-800' }}"
                        data-testid="tx-marketplace-listing-push-all-{{ $side }}"
                        @click="submitPush({{ $side }}, 'all')"
                        :disabled="pushing !== null">
                    <span x-text="pushing === '{{ $side }}-all' ? 'Mem-push…' : @js($btnLabel)"></span>
                </button>
                @if($panel['has_failed_retry'] ?? false)
                <button type="button"
                        class="inline-flex items-center gap-1 rounded-md border border-red-300 bg-white px-2.5 py-1 text-xs font-medium text-red-800 hover:bg-red-50 disabled:cursor-not-allowed disabled:opacity-50"
                        data-testid="tx-marketplace-listing-retry-failed-{{ $side }}"
                        @click="submitPush({{ $side }}, 'failed_only')"
                        :disabled="pushing !== null">
                    <span x-text="pushing === '{{ $side }}-failed_only' ? 'Retry…' : @js($retryLabel)"></span>
                </button>
                @endif
            </div>
        </div>
        @endforeach
    </div>
</div>
@endif