@php
$postSellDashboardCounts = $postSellDashboardCounts ?? null;
$nativePostedCount = isset($nativePostedCount) ? (int) $nativePostedCount : null;
$showStats = $postSellDashboardCounts !== null || $nativePostedCount !== null;
$posted = (int) ($postSellDashboardCounts['posted'] ?? $nativePostedCount ?? 0);
$eligible = (int) ($postSellDashboardCounts['eligible_to_post'] ?? 0);
$errors = (int) ($postSellDashboardCounts['errors'] ?? 0);
$kpiQueryBase = $kpiQueryBase ?? [];
$activeSellPost = $activeSellPost ?? null;
$opsBucketAll = \App\Services\Marketplace\MarketplaceChannelOrderOpsBucket::BUCKET_ALL;
$chipBase = 'rounded-lg border px-3 py-1.5 transition-opacity hover:opacity-90';
$chipActiveRing = 'ring-2 ring-offset-1';
@endphp
@if($showStats)
<div class="flex flex-wrap items-center gap-2 text-sm text-gray-600" data-testid="omnichannel-native-post-sell-stats">
    @php
        $postedHref = route('omnichannel.orders.index', array_merge($kpiQueryBase, [
            'view' => 'orders',
            'ops_bucket' => $opsBucketAll,
            'sell_post' => 'native_posted',
        ]));
        $postedActive = $activeSellPost === 'native_posted';
    @endphp
    <a href="{{ $postedHref }}"
       data-testid="omnichannel-post-sell-posted-kpi"
       class="{{ $chipBase }} border-emerald-200 bg-emerald-50 text-emerald-900 {{ $postedActive ? $chipActiveRing.' ring-emerald-400' : '' }}">
        Posted: <span class="font-semibold" data-testid="omnichannel-post-sell-posted-count">{{ number_format($posted) }}</span>
        <span class="text-[11px] text-emerald-800/80">(native omnichannel)</span>
    </a>
    @php
        $eligibleHref = route('omnichannel.orders.index', array_merge($kpiQueryBase, [
            'view' => 'orders',
            'ops_bucket' => $opsBucketAll,
            'sell_post' => 'eligible',
        ]));
        $eligibleActive = $activeSellPost === 'eligible';
    @endphp
    <a href="{{ $eligibleHref }}"
       data-testid="omnichannel-post-sell-eligible-kpi"
       class="{{ $chipBase }} border-green-200 bg-green-50 text-green-900 {{ $eligibleActive ? $chipActiveRing.' ring-green-400' : '' }}">
        Eligible to post: <span class="font-semibold" data-testid="omnichannel-post-sell-eligible-count">{{ number_format($eligible) }}</span>
    </a>
    @php
        $errorsHref = route('omnichannel.orders.index', array_merge($kpiQueryBase, [
            'view' => 'orders',
            'ops_bucket' => $opsBucketAll,
            'sell_post' => 'blocked',
        ]));
        $errorsActive = $activeSellPost === 'blocked';
    @endphp
    <a href="{{ $errorsHref }}"
       data-testid="omnichannel-post-sell-errors-kpi"
       class="{{ $chipBase }} border-amber-200 bg-amber-50 text-amber-900 {{ $errorsActive ? $chipActiveRing.' ring-amber-400' : '' }}">
        Post errors: <span class="font-semibold" data-testid="omnichannel-post-sell-errors-count">{{ number_format($errors) }}</span>
    </a>
    @if(! empty($postSellDashboardCounts['stats_stale']))
    <span class="text-[11px] text-gray-500" data-testid="omnichannel-post-sell-stats-stale">Snapshot refreshing…</span>
    @endif
    @if(isset($postSellDashboardCounts['post_sells_enabled']) && ! $postSellDashboardCounts['post_sells_enabled'])
    <span class="text-[11px] text-amber-700" data-testid="omnichannel-post-sell-master-disabled-hint" title="Set OMNICHANNEL_POST_SELLS=true (omnichannel settings) to enable cron posting.">
        Native post cron off — eligible counts inventory only.
    </span>
    @endif
</div>
@endif