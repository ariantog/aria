@php
    use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;

    $opsBucketService = $opsBucketService ?? null;
    $opsBucketStats = $opsBucketStats ?? [];
    $activeOpsBucket = $activeOpsBucket ?? null;
    $tabQueryBase = $tabQueryBase ?? [];

    $primaryTabs = MarketplaceChannelOrderOpsBucket::PRIMARY_TAB_BUCKETS;
    $overflowTabs = [
        MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP,
        MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT,
        MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED,
        MarketplaceChannelOrderOpsBucket::BUCKET_CANCELLED,
    ];

    $resolveActive = static function (?string $bucket, bool $hasOpsParam) use ($activeOpsBucket): bool {
        if ($bucket === MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED) {
            return $activeOpsBucket === $bucket
                || (! $hasOpsParam && $activeOpsBucket === MarketplaceChannelOrderOpsBucket::DEFAULT_ORDERS_VIEW);
        }

        return $activeOpsBucket === $bucket;
    };

    $hasOpsParam = request()->query->has('ops_bucket');
    $defaultOpen = $defaultOverflowOpen ?? in_array($activeOpsBucket, $overflowTabs, true);
@endphp

@if($opsBucketService !== null)
<div class="flex flex-col gap-2 rounded-xl border border-gray-200 bg-white px-3 py-3 shadow-sm dark:border-gray-700 dark:bg-gray-800/50"
     data-testid="omnichannel-orders-status-tabs"
     x-data="{ overflowOpen: {{ $defaultOpen ? 'true' : 'false' }} }">
    <div class="flex flex-wrap items-center gap-2">
        <span class="mr-1 text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Filter</span>
        <a href="{{ route('omnichannel.orders.index', array_merge($tabQueryBase, ['ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_ALL])) }}"
           class="hidden text-xs font-medium text-red-600 hover:text-red-700 sm:inline"
           data-testid="omnichannel-ops-tab-reset">Reset</a>
    </div>
    <div class="flex flex-wrap items-center gap-2">
        @foreach($primaryTabs as $bucket)
        @php
            $isActive = $resolveActive($bucket, $hasOpsParam);
            $count = (int) ($opsBucketStats[$bucket] ?? 0);
            $href = route('omnichannel.orders.index', array_merge($tabQueryBase, ['ops_bucket' => $bucket]));
            $badgeTone = $bucket === MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL && $count > 0
                ? 'bg-red-500 text-white'
                : ($isActive ? 'bg-blue-600 text-white' : 'bg-gray-200 text-gray-700 dark:bg-gray-600 dark:text-gray-100');
        @endphp
        <a href="{{ $href }}"
           data-testid="omnichannel-ops-tab-{{ $bucket }}"
           class="inline-flex h-9 items-center gap-2 rounded-full border px-3 text-sm font-medium transition-colors {{ $isActive ? 'border-blue-600 bg-blue-50 text-blue-800 ring-1 ring-blue-600' : 'border-gray-200 bg-white text-gray-700 hover:border-gray-300 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200' }}">
            <span>{{ $opsBucketService->cardTitle($bucket) }}</span>
            <span class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full px-1.5 py-0.5 text-[11px] font-semibold leading-none {{ $badgeTone }}">{{ format_amount($count, 0) }}</span>
        </a>
        @endforeach

        <div class="relative" data-testid="omnichannel-ops-tab-overflow">
            <button type="button"
                    @click="overflowOpen = !overflowOpen"
                    class="inline-flex h-9 w-9 items-center justify-center rounded-full border border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-300"
                    aria-label="Tab status lainnya"
                    data-testid="omnichannel-ops-tab-overflow-toggle">
                <svg class="h-5 w-5" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19" cy="12" r="2"/></svg>
            </button>
            <div x-show="overflowOpen"
                 x-cloak
                 @click.outside="overflowOpen = false"
                 class="absolute left-0 z-20 mt-1 min-w-[11rem] rounded-lg border border-gray-200 bg-white py-1 shadow-lg dark:border-gray-600 dark:bg-gray-800">
                @foreach($overflowTabs as $bucket)
                @php
                    $isActive = $activeOpsBucket === $bucket;
                    $count = (int) ($opsBucketStats[$bucket] ?? 0);
                    $href = route('omnichannel.orders.index', array_merge($tabQueryBase, ['ops_bucket' => $bucket]));
                @endphp
                <a href="{{ $href }}"
                   data-testid="omnichannel-ops-tab-{{ $bucket }}"
                   class="flex items-center justify-between gap-3 px-3 py-2 text-sm {{ $isActive ? 'bg-blue-50 font-medium text-blue-800' : 'text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-700/50' }}">
                    <span>{{ $opsBucketService->cardTitle($bucket) }}</span>
                    <span class="text-xs text-gray-500">{{ format_amount($count, 0) }}</span>
                </a>
                @endforeach
            </div>
        </div>
    </div>
</div>
@endif