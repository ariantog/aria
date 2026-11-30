@php
$postSellDashboardCounts = $postSellDashboardCounts ?? null;
$nativePostedCount = isset($nativePostedCount) ? (int) $nativePostedCount : null;
$showStats = $postSellDashboardCounts !== null || $nativePostedCount !== null;
$posted = (int) ($postSellDashboardCounts['posted'] ?? $nativePostedCount ?? 0);
$eligible = (int) ($postSellDashboardCounts['eligible_to_post'] ?? 0);
$errors = (int) ($postSellDashboardCounts['errors'] ?? 0);
@endphp
@if($showStats)
<div class="flex flex-wrap items-center gap-2 text-sm text-gray-600" data-testid="omnichannel-native-post-sell-stats">
    <span class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-emerald-900">
        Posted: <span class="font-semibold" data-testid="omnichannel-post-sell-posted-count">{{ number_format($posted) }}</span>
        <span class="text-[11px] text-emerald-800/80">(rolling window)</span>
    </span>
    <span class="rounded-lg border border-green-200 bg-green-50 px-3 py-1.5 text-green-900">
        Eligible to post: <span class="font-semibold" data-testid="omnichannel-post-sell-eligible-count">{{ number_format($eligible) }}</span>
    </span>
    <span class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-1.5 text-amber-900">
        Post errors: <span class="font-semibold" data-testid="omnichannel-post-sell-errors-count">{{ number_format($errors) }}</span>
    </span>
    @if(! empty($postSellDashboardCounts['stats_stale']))
    <span class="text-[11px] text-gray-500" data-testid="omnichannel-post-sell-stats-stale">Snapshot refreshing…</span>
    @endif
</div>
@endif