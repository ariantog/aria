@if($marketplaceListingSync['show_ui'] ?? false)
<div class="flex flex-wrap items-center gap-3 rounded-lg border border-violet-200 bg-white px-4 py-3 shadow-sm print:hidden"
     data-testid="tx-marketplace-listing-sync"
     x-data="{
        pushing: false,
        submitSide(side) {
            this.pushing = true;
            this.$refs.listingForm.querySelector('[name=side]').value = side;
            this.$refs.listingForm.submit();
        }
     }">
    <span class="text-sm font-semibold text-gray-900">Sinkron listing marketplace</span>

    @if(($marketplaceListingSync['allowlist_missing'] ?? 0) > 0)
    <span class="text-xs text-amber-700">
        {{ $marketplaceListingSync['allowlist_missing'] }} baris di luar pilot allowlist — dilewati saat push.
    </span>
    @endif

    <form method="POST" x-ref="listingForm" action="{{ route('transactions.marketplace-listing-sync', $transaction) }}" class="contents">
        @csrf
        <input type="hidden" name="side" value="">
    </form>

    <div class="flex flex-wrap items-center gap-2">
        @if(in_array($marketplaceListingSync['sync_cek'], ['S', 'B'], true))
            @php
                $whName = $marketplaceListingSync['wh_a_name'] ?: ($transaction->sender->name ?? '-');
                $targetCount = (int) ($marketplaceListingSync['target_count_a'] ?? 0);
            @endphp
            <button type="button"
                    data-testid="tx-marketplace-listing-push-sender"
                    @click="submitSide({{ \App\Services\Jubelio\JubelioStockSync::SIDE_SENDER }})"
                    :disabled="pushing"
                    class="inline-flex items-center gap-1.5 rounded-md bg-violet-700 px-3 py-1.5 text-xs font-medium text-white hover:bg-violet-800 disabled:cursor-not-allowed disabled:opacity-50">
                <svg x-show="pushing" x-cloak class="h-3.5 w-3.5 animate-spin" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path>
                </svg>
                <span x-text="pushing ? 'Mem-push…' : 'Push listing — {{ $whName }}'"></span>
                @if($targetCount > 0)
                <span class="rounded bg-violet-500/40 px-1.5 py-0.5 text-[10px]">{{ $targetCount }} map</span>
                @endif
            </button>
        @endif

        @if(in_array($marketplaceListingSync['sync_cek'], ['R', 'B'], true))
            @php
                $whName = $marketplaceListingSync['wh_b_name'] ?: ($transaction->receiver->name ?? '-');
                $targetCount = (int) ($marketplaceListingSync['target_count_b'] ?? 0);
            @endphp
            <button type="button"
                    data-testid="tx-marketplace-listing-push-receiver"
                    @click="submitSide({{ \App\Services\Jubelio\JubelioStockSync::SIDE_RECEIVER }})"
                    :disabled="pushing"
                    class="inline-flex items-center gap-1.5 rounded-md bg-violet-700 px-3 py-1.5 text-xs font-medium text-white hover:bg-violet-800 disabled:cursor-not-allowed disabled:opacity-50">
                <svg x-show="pushing" x-cloak class="h-3.5 w-3.5 animate-spin" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path>
                </svg>
                <span x-text="pushing ? 'Mem-push…' : 'Push listing — {{ $whName }}'"></span>
                @if($targetCount > 0)
                <span class="rounded bg-violet-500/40 px-1.5 py-0.5 text-[10px]">{{ $targetCount }} map</span>
                @endif
            </button>
        @endif
    </div>

    <span class="ml-auto text-[10px] text-gray-500">Shopee API · TikTok/Tokopedia stub · tidak mengubah stok fisik</span>
</div>
@endif