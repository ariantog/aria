@extends('layouts.app')

@section('title', 'TikTok Auto Link')

@section('content')
@php
use App\Models\TikTokShopItemLinkAttempt;

$breadcrumbs = [
    ['title' => 'TikTok Shop mapping', 'href' => route('tiktok-shop.sync.index')],
    ['title' => 'Auto Link', 'href' => route('tiktok-shop.auto-link.index')],
];
@endphp

<div class="flex flex-col gap-4 p-4 sm:p-6" data-testid="tiktok-shop-auto-link-page">
    <div>
        <h1 class="text-2xl font-bold text-gray-900">TikTok Shop Auto Link</h1>
        <p class="mt-2 text-sm">
            <a href="{{ route('tiktok-shop.bulk-link.index') }}" class="font-medium text-violet-700 hover:underline">Bulk Link</a>
            — upload Excel/CSV jika Anda sudah punya daftar product/SKU ID.
        </p>
        <p class="mt-1 text-sm text-gray-500">
            Cron runs <strong>hourly</strong> and tries up to <strong>50</strong> unlinked SKUs per tick — exact <span class="font-mono">seller_sku</span> match via Partner product search only. Same eligibility as Shopee auto-link: stock in a TikTok-mapped warehouse, rolling id window + {{ $stats['retry_campaign_days'] }}-day campaign, {{ $stats['retry_spacing_hours'] }}h spacing, max {{ $stats['max_attempts'] }} failed tries, ~{{ $stats['calls_cap'] }} API calls/hour.
        </p>
    </div>

    @if(! ($cronEnabled ?? true))
    <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-950" data-testid="tiktok-shop-auto-link-disabled-config">
        TikTok Shop item auto-link is <strong>off</strong> in config (<span class="font-mono">MARKETPLACE_TIKTOK_ITEM_AUTO_LINK_ENABLED=false</span>). Hourly cron and manual batch do nothing until you set it to <span class="font-mono">true</span> on the server. Manual linking on each SKU’s TikTok tab still works.
    </div>
    @endif

    @if($flash['success'] ?? null)
    <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ $flash['success'] }}</div>
    @endif
    @if($flash['error'] ?? null)
    <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $flash['error'] }}</div>
    @endif

    @if(! ($searchReady ?? false))
    <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
        Partner API belum siap — authorize di
        <a href="{{ route('tiktok-shop.sync.index') }}" class="font-medium underline">Shop mapping</a>
        (OAuth + shop cipher).
    </div>
    @endif

    <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm" data-testid="tiktok-shop-auto-link-dashboard">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                @if($runner->paused)
                    <span class="rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold uppercase text-amber-800">Paused</span>
                @else
                    <span class="rounded-full bg-emerald-100 px-3 py-1 text-xs font-semibold uppercase text-emerald-800">Active</span>
                @endif
                <span class="text-sm text-gray-600">Last run: {{ $runner->last_run_at?->diffForHumans() ?? '—' }}</span>
            </div>
            <div class="text-sm text-gray-600">
                API this hour: <strong>{{ $stats['calls_this_hour'] }}</strong> / {{ $stats['calls_cap'] }}
            </div>
        </div>

        <div class="mt-4 grid grid-cols-2 gap-3 md:grid-cols-4 lg:grid-cols-6">
            <div class="rounded-lg bg-gray-50 p-3 text-center">
                <div class="text-lg font-bold text-emerald-700">{{ $stats['linked_today'] }}</div>
                <div class="text-xs text-gray-500">Linked today</div>
            </div>
            <div class="rounded-lg bg-gray-50 p-3 text-center">
                <div class="text-lg font-bold text-gray-700">{{ $stats['no_match_today'] }}</div>
                <div class="text-xs text-gray-500">No match today</div>
            </div>
            <div class="rounded-lg bg-gray-50 p-3 text-center">
                <div class="text-lg font-bold text-amber-700">{{ $stats['ambiguous_today'] }}</div>
                <div class="text-xs text-gray-500">Ambiguous today</div>
            </div>
            <div class="rounded-lg bg-gray-50 p-3 text-center">
                <div class="text-lg font-bold text-red-700">{{ $stats['api_error_today'] }}</div>
                <div class="text-xs text-gray-500">API errors today</div>
            </div>
            <div class="rounded-lg bg-gray-50 p-3 text-center md:col-span-2">
                <div class="text-lg font-bold text-blue-700">{{ $stats['eligible_in_window'] }}</div>
                <div class="text-xs text-gray-500">Unlinked eligible in rolling window</div>
            </div>
        </div>

        <div class="mt-4 flex flex-wrap gap-2 border-t border-gray-100 pt-4">
            <a href="{{ route('omnichannel.auto-link-linked-history.index', ['channel' => 'tiktok']) }}" class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm font-medium text-emerald-800 hover:bg-emerald-100" data-testid="tiktok-shop-auto-link-view-linked-history">View linked history</a>
            <a href="{{ route('omnichannel.item-link-failures.index', ['channel' => 'tiktok']) }}" class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-2 text-sm font-medium text-amber-800 hover:bg-amber-100" data-testid="tiktok-shop-auto-link-view-failures">View auto-link failures</a>
            @if($runner->paused)
            <form method="POST" action="{{ route('tiktok-shop.auto-link.resume') }}">@csrf
                <button type="submit" class="rounded-lg bg-violet-600 px-4 py-2 text-sm font-medium text-white hover:bg-violet-700" data-testid="tiktok-shop-auto-link-resume">Resume cron</button>
            </form>
            @else
            <form method="POST" action="{{ route('tiktok-shop.auto-link.pause') }}">@csrf
                <button type="submit" class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50" data-testid="tiktok-shop-auto-link-pause">Pause cron</button>
            </form>
            @endif
            <form method="POST" action="{{ route('tiktok-shop.auto-link.run-batch') }}" class="flex items-center gap-2" data-testid="tiktok-shop-auto-link-run-batch-form">@csrf
                <input type="number" name="limit" min="1" max="50" value="50" class="w-16 rounded-md border border-gray-300 px-2 py-2 text-sm">
                <button type="submit" class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50" data-testid="tiktok-shop-auto-link-run-batch">Run batch now</button>
            </form>
        </div>
    </div>

    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm" data-testid="tiktok-shop-auto-link-recent-debug">
        <div class="border-b border-gray-100 bg-gray-50 px-6 py-3">
            <h2 class="font-semibold text-gray-900">Recent attempts (failures &amp; debug)</h2>
            <p class="mt-0.5 text-xs text-gray-500">Last 30 non-linked outcomes. Successful links are on <a href="{{ route('omnichannel.auto-link-linked-history.index', ['channel' => 'tiktok']) }}" class="font-medium text-violet-700 hover:underline">linked history</a>.</p>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-gray-200 bg-gray-50 text-xs uppercase text-gray-500">
                    <tr>
                        <th class="px-4 py-2">Time</th>
                        <th class="px-4 py-2">SKU</th>
                        <th class="px-4 py-2">Search q</th>
                        <th class="px-4 py-2">Outcome</th>
                        <th class="px-4 py-2">TikTok IDs</th>
                        <th class="px-4 py-2">Note</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($attempts as $attempt)
                    <tr class="hover:bg-gray-50/50">
                        <td class="px-4 py-2 text-gray-500">{{ $attempt->created_at?->format('Y-m-d H:i') }}</td>
                        <td class="px-4 py-2 font-mono">
                            @if($attempt->item)
                                <a href="{{ $attempt->item->showUrl() }}" class="text-violet-600 hover:underline">{{ $attempt->item->code }}</a>
                            @else
                                #{{ $attempt->item_id }}
                            @endif
                        </td>
                        <td class="px-4 py-2 font-mono text-gray-600">{{ $attempt->search_q ?: '—' }}</td>
                        <td class="px-4 py-2">
                            @php
                            $badge = match($attempt->outcome) {
                                TikTokShopItemLinkAttempt::OUTCOME_LINKED => 'bg-emerald-100 text-emerald-800',
                                TikTokShopItemLinkAttempt::OUTCOME_AMBIGUOUS => 'bg-amber-100 text-amber-800',
                                TikTokShopItemLinkAttempt::OUTCOME_API_ERROR => 'bg-red-100 text-red-800',
                                TikTokShopItemLinkAttempt::OUTCOME_NO_MATCH => 'bg-gray-100 text-gray-700',
                                default => 'bg-gray-50 text-gray-500',
                            };
                            @endphp
                            <span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $badge }}">{{ $attempt->outcome }}</span>
                        </td>
                        <td class="px-4 py-2 font-mono text-xs">
                            @if($attempt->matched_tiktok_product_id)
                                {{ $attempt->matched_tiktok_product_id }}@if($attempt->matched_tiktok_sku_id)/{{ $attempt->matched_tiktok_sku_id }}@endif
                            @else
                                —
                            @endif
                        </td>
                        <td class="px-4 py-2 text-xs text-gray-500">{{ $attempt->error_message ?? '' }}</td>
                    </tr>
                    @empty
                    <tr><td colspan="6" class="px-6 py-10 text-center text-gray-500">No attempts yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection