@php
/** @var array{runner: \App\Models\TikTokShopItemLinkRunner, stats: array<string, mixed>, searchReady: bool} $tiktokAutoLink */
$runner = $tiktokAutoLink['runner'];
$stats = $tiktokAutoLink['stats'];
$searchReady = $tiktokAutoLink['searchReady'] ?? false;
$failuresToday = ($stats['no_match_today'] ?? 0)
    + ($stats['ambiguous_today'] ?? 0)
    + ($stats['api_error_today'] ?? 0);
$apiBudgetLeft = max(0, ($stats['calls_cap'] ?? 0) - ($stats['calls_this_hour'] ?? 0));
@endphp

<section class="mb-6 rounded-xl border border-violet-200 bg-white p-4 shadow-sm" data-testid="omnichannel-tiktok-auto-link-hub">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <h2 class="text-lg font-semibold text-gray-900">TikTok auto-link</h2>
            <p class="mt-1 text-xs text-gray-500">
                Cron hourly, max 50 SKU/tick — same rules as
                <a href="{{ route('tiktok-shop.auto-link.index') }}" class="font-medium text-violet-700 hover:underline">full auto-link page</a>.
            </p>
        </div>
        <div class="flex flex-wrap gap-2 text-sm">
            <a href="{{ route('tiktok-shop.auto-link.index') }}" class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 font-medium text-gray-700 hover:bg-gray-50" data-testid="omnichannel-tiktok-auto-link-full-page">Open auto-link</a>
            <a href="{{ route('omnichannel.item-links.index', array_filter(['channel' => 'tiktok', 'warehouse_id' => $filters['warehouse_id'] ?? null])) }}" class="rounded-lg border border-violet-200 bg-violet-50 px-3 py-1.5 font-medium text-violet-900 hover:bg-violet-100" data-testid="omnichannel-tiktok-auto-link-unlinked">Unlinked TikTok rows</a>
            <a href="{{ route('omnichannel.item-link-failures.index', array_filter(['channel' => 'tiktok', 'warehouse_id' => $filters['warehouse_id'] ?? null])) }}" class="rounded-lg border border-red-200 bg-red-50 px-3 py-1.5 font-medium text-red-900 hover:bg-red-100" data-testid="omnichannel-tiktok-auto-link-failures">View failures</a>
        </div>
    </div>

    @if(! $searchReady)
    <div class="mt-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
        Partner API belum siap — authorize di
        <a href="{{ route('tiktok-shop.sync.index') }}" class="font-medium underline">Shop mapping</a>.
    </div>
    @endif

    <div class="mt-4 flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 pb-4">
        <div class="flex flex-wrap items-center gap-3">
            @if($runner->paused)
            <span class="rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold uppercase text-amber-800" data-testid="omnichannel-tiktok-auto-link-paused">Paused</span>
            @else
            <span class="rounded-full bg-emerald-100 px-3 py-1 text-xs font-semibold uppercase text-emerald-800" data-testid="omnichannel-tiktok-auto-link-active">Running</span>
            @endif
            <span class="text-sm text-gray-600">Last run: {{ $runner->last_run_at?->diffForHumans() ?? '—' }}</span>
        </div>
        <span class="text-sm text-gray-600">
            API budget left: <strong data-testid="omnichannel-tiktok-auto-link-api-budget">{{ $apiBudgetLeft }}</strong>
            / {{ $stats['calls_cap'] ?? '—' }}
        </span>
    </div>

    <div class="mt-4 grid grid-cols-2 gap-3 md:grid-cols-3 lg:grid-cols-5">
        <div class="rounded-lg bg-gray-50 p-3 text-center">
            <div class="text-lg font-bold text-blue-700" data-testid="omnichannel-tiktok-auto-link-eligible">{{ number_format($stats['eligible_in_window'] ?? 0) }}</div>
            <div class="text-xs text-gray-500">Eligible pending</div>
        </div>
        <div class="rounded-lg bg-gray-50 p-3 text-center">
            <div class="text-lg font-bold text-emerald-700" data-testid="omnichannel-tiktok-auto-link-linked-today">{{ $stats['linked_today'] ?? 0 }}</div>
            <div class="text-xs text-gray-500">Linked today</div>
        </div>
        <div class="rounded-lg bg-gray-50 p-3 text-center">
            <div class="text-lg font-bold text-red-700" data-testid="omnichannel-tiktok-auto-link-failures-today">{{ $failuresToday }}</div>
            <div class="text-xs text-gray-500">Failures today</div>
        </div>
        <div class="rounded-lg bg-gray-50 p-3 text-center lg:col-span-2">
            <div class="text-lg font-bold text-gray-800" data-testid="omnichannel-tiktok-auto-link-unlinked-filter">{{ number_format($unlinkedTotal ?? 0) }}</div>
            <div class="text-xs text-gray-500">Unlinked rows (current filter)</div>
        </div>
    </div>

    <div class="mt-4 flex flex-wrap gap-2 border-t border-gray-100 pt-4">
        @if($runner->paused)
        <form method="POST" action="{{ route('tiktok-shop.auto-link.resume') }}" data-testid="omnichannel-tiktok-auto-link-resume-form">@csrf
            <button type="submit" class="h-9 rounded-lg bg-violet-600 px-4 text-sm font-medium text-white hover:bg-violet-700" data-testid="omnichannel-tiktok-auto-link-resume">Resume cron</button>
        </form>
        @else
        <form method="POST" action="{{ route('tiktok-shop.auto-link.pause') }}" data-testid="omnichannel-tiktok-auto-link-pause-form">@csrf
            <button type="submit" class="h-9 rounded-lg border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50" data-testid="omnichannel-tiktok-auto-link-pause">Pause cron</button>
        </form>
        @endif
        <form method="POST" action="{{ route('tiktok-shop.auto-link.run-batch') }}" class="flex items-center gap-2" data-testid="omnichannel-tiktok-auto-link-run-batch-form">@csrf
            <label for="omnichannel_tiktok_auto_link_limit" class="sr-only">Batch size</label>
            <input type="number" name="limit" id="omnichannel_tiktok_auto_link_limit" min="1" max="50" value="50" class="h-9 w-16 rounded-md border border-gray-300 px-2 text-sm" data-testid="omnichannel-tiktok-auto-link-limit">
            <button type="submit" class="h-9 rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800" data-testid="omnichannel-tiktok-auto-link-run-batch">Run batch</button>
        </form>
    </div>
</section>