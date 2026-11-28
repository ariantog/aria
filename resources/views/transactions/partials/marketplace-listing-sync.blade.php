@if($marketplaceListingSync['show_ui'] ?? false)
<div class="flex flex-col gap-3 rounded-lg border border-violet-200 bg-white px-4 py-3 shadow-sm print:hidden"
     data-testid="tx-marketplace-listing-sync"
     x-data="{
        pushing: null,
        submitPush(side, channel) {
            this.pushing = side + '-' + channel;
            this.$refs.listingForm.querySelector('[name=side]').value = side;
            this.$refs.listingForm.querySelector('[name=channel]').value = channel;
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
        <span class="ml-auto text-[10px] text-gray-500">Shopee / TikTok Shop API · tidak mengubah stok fisik</span>
    </div>

    <form method="POST" x-ref="listingForm" action="{{ route('transactions.marketplace-listing-sync', $transaction) }}" class="hidden">
        @csrf
        <input type="hidden" name="side" value="">
        <input type="hidden" name="channel" value="">
    </form>

    <div class="flex flex-col gap-3">
        @foreach(($marketplaceListingSync['side_panels'] ?? []) as $panel)
        <div class="rounded-md border border-violet-100 bg-violet-50/40 p-2.5"
             data-testid="tx-marketplace-listing-side-{{ $panel['side'] }}">
            <p class="text-xs font-medium text-gray-800">
                {{ $panel['warehouse_name'] ?: 'Gudang' }}
                <span class="font-normal text-gray-500">(sisi {{ $panel['side'] === \App\Services\Jubelio\JubelioStockSync::SIDE_SENDER ? 'pengirim' : 'penerima' }})</span>
            </p>
            <div class="mt-2 flex flex-col gap-2">
                @foreach($panel['channels'] as $channelRow)
                @php
                    $ch = $channelRow['channel'];
                    $status = $channelRow['status'] ?? null;
                    $isFailed = $status === 'failed';
                    $isSuccess = $status === 'success';
                    $btnLabel = $isFailed ? 'Retry '.$channelRow['label'] : 'Push '.$channelRow['label'];
                @endphp
                <div class="flex flex-wrap items-start gap-2 rounded border border-white bg-white px-2 py-1.5"
                     data-testid="tx-marketplace-listing-channel-{{ $panel['side'] }}-{{ $ch }}">
                    <div class="min-w-[5rem] text-xs font-medium text-gray-700">{{ $channelRow['label'] }}</div>
                    @if($status)
                    <span class="text-[10px] font-medium {{ $isSuccess ? 'text-green-700' : ($isFailed ? 'text-red-700' : 'text-amber-700') }}"
                          data-testid="tx-marketplace-listing-status-{{ $panel['side'] }}-{{ $ch }}">
                        {{ $status }}
                        @if(!empty($channelRow['last_at']))
                        <span class="font-normal text-gray-500">· {{ $channelRow['last_at'] }}</span>
                        @endif
                    </span>
                    @endif
                    @if(!empty($channelRow['error']))
                    <p class="w-full text-[10px] text-red-700" data-testid="tx-marketplace-listing-error-{{ $panel['side'] }}-{{ $ch }}">
                        {{ $channelRow['error'] }}
                    </p>
                    @endif
                    <button type="button"
                            class="ml-auto inline-flex items-center gap-1 rounded-md px-2.5 py-1 text-xs font-medium text-white disabled:cursor-not-allowed disabled:opacity-50 {{ $isFailed ? 'bg-red-700 hover:bg-red-800' : 'bg-violet-700 hover:bg-violet-800' }}"
                            data-testid="tx-marketplace-listing-push-{{ $panel['side'] }}-{{ $ch }}"
                            @click="submitPush({{ (int) $panel['side'] }}, @js($ch))"
                            :disabled="pushing !== null">
                        <span x-text="pushing === '{{ $panel['side'] }}-{{ $ch }}' ? 'Mem-push…' : @js($btnLabel)"></span>
                    </button>
                </div>
                @endforeach
            </div>
        </div>
        @endforeach
    </div>
</div>
@endif