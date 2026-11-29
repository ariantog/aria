@extends('layouts.app')

@section('title', 'Legacy Item Identity Converter')

@section('content')
@php
    $typeLabel = $itemType === \App\Enums\ItemType::ASSET_LANCAR ? 'Asset Lancar' : 'Manufactured';
    $tabs = [
        'pending' => 'Pending',
        'completed' => 'Completed',
        'failed' => 'Failed',
    ];
    $prepTabLabels = [
        'useless' => 'Useless SKUs',
        'super-old' => 'Super-old',
        'unparseable' => 'Unparseable',
    ];
    $prepCounts = [
        'useless' => $uselessCount,
        'super-old' => $superOldCount,
        'unparseable' => $unparseableCount,
    ];
    $isPrepTab = in_array($tab, $prepTabs, true);
    $baseParams = ['type' => $itemType->value];
    if ($tab === 'pending' || $tab === 'unparseable') {
        $baseParams['page'] = $currentPage;
    }
    if (($search ?? '') !== '') {
        $baseParams['search'] = $search;
    }
    $statusTone = [
        'ready' => 'bg-green-100 text-green-800',
        'converted' => 'bg-gray-100 text-gray-700',
        'canonical' => 'bg-blue-100 text-blue-800',
        'unparseable' => 'bg-amber-100 text-amber-900',
        'excluded' => 'bg-gray-100 text-gray-600',
    ];
    $itemShowUrl = function ($item) use ($itemType) {
        if (! $item) {
            return null;
        }

        $type = $item->type ?? $itemType;

        return $type === \App\Enums\ItemType::ASSET_LANCAR
            ? route('assetlancar.show', $item)
            : route('items.show', $item);
    };
    $preservedLegacyCode = function ($item) {
        $legacy = strtoupper(trim((string) ($item->legacy_code ?? '')));
        $code = strtoupper(trim((string) ($item->code ?? '')));

        return $legacy !== '' && $legacy !== $code ? $legacy : null;
    };
@endphp

<div class="flex flex-col gap-4 p-3 sm:p-4">
    <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <h2 class="text-2xl font-bold tracking-tight text-gray-900">Legacy Item Identity Converter</h2>
            <p class="mt-0.5 text-sm text-gray-500">
                Convert legacy SKUs page by page (up to {{ number_format($pageSize) }} per page).
                {{ number_format($pendingCount) }} {{ strtolower($typeLabel) }} ready to convert
                @if(($candidateCount ?? 0) > $pendingCount)
                    ({{ number_format($candidateCount) }} in queue before structure filter)
                @endif
                .
                @if($tab === 'pending' && $currentPageCount > 0)
                    Page {{ $currentPage }} shows {{ number_format($currentPageCount) }} item(s); {{ number_format($convertiblePageCount) }} ready to convert (Legacy column empty).
                @endif
            </p>
            <p class="mt-1 text-sm">
                <a href="{{ route('items.display-name-sync') }}" class="text-blue-600 hover:underline">Display Name Sync</a>
                — align converted SKU names with legacy title + color + size.
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ route('items.legacy-converter', array_merge($baseParams, ['type' => \App\Enums\ItemType::ASSET_LANCAR->value, 'tab' => $tab])) }}"
               class="rounded-lg px-3 py-1.5 text-sm font-medium {{ $itemType === \App\Enums\ItemType::ASSET_LANCAR ? 'bg-blue-600 text-white' : 'border border-gray-300 text-gray-700 hover:bg-gray-50' }}">
                Asset Lancar
            </a>
            <a href="{{ route('items.legacy-converter', array_merge($baseParams, ['type' => \App\Enums\ItemType::ITEM->value, 'tab' => $tab])) }}"
               class="rounded-lg px-3 py-1.5 text-sm font-medium {{ $itemType === \App\Enums\ItemType::ITEM ? 'bg-blue-600 text-white' : 'border border-gray-300 text-gray-700 hover:bg-gray-50' }}">
                Manufactured
            </a>
        </div>
    </div>

    @if($flash['success'] ?? false)
        <div class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ $flash['success'] }}</div>
    @endif
    @if($flash['error'] ?? false)
        <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $flash['error'] }}</div>
    @endif

    <div class="rounded-xl border border-amber-200 bg-amber-50 p-4">
        <h3 class="text-sm font-semibold text-amber-900">Prep — shrink the queue</h3>
        <dl class="mt-2 grid gap-2 text-sm text-amber-900 sm:grid-cols-2 lg:grid-cols-3">
            <div>
                <dt class="font-medium">Useless SKUs (hard delete)</dt>
                <dd class="text-amber-800">
                    @if($uselessCount > 0)
                        <a href="{{ route('items.legacy-converter', array_merge($baseParams, ['tab' => 'useless'])) }}"
                           class="font-medium underline decoration-amber-400 underline-offset-2 hover:text-amber-950">
                            {{ number_format($uselessCount) }}
                        </a>
                    @else
                        {{ number_format($uselessCount) }}
                    @endif
                    — created &gt;1 year ago, never in any transaction
                </dd>
            </div>
            <div>
                <dt class="font-medium">Super-old (excluded)</dt>
                <dd class="text-amber-800">
                    @if($superOldCount > 0)
                        <a href="{{ route('items.legacy-converter', array_merge($baseParams, ['tab' => 'super-old'])) }}"
                           class="font-medium underline decoration-amber-400 underline-offset-2 hover:text-amber-950">
                            {{ number_format($superOldCount) }}
                        </a>
                    @else
                        {{ number_format($superOldCount) }}
                    @endif
                    — created &gt;5 years ago, no transactions in last 2 years
                </dd>
            </div>
            <div>
                <dt class="font-medium">Unparseable structure (excluded)</dt>
                <dd class="text-amber-800">
                    @if($unparseableCount > 0)
                        <a href="{{ route('items.legacy-converter', array_merge($baseParams, ['tab' => 'unparseable'])) }}"
                           class="font-medium underline decoration-amber-400 underline-offset-2 hover:text-amber-950">
                            {{ number_format($unparseableCount) }}
                        </a>
                    @else
                        {{ number_format($unparseableCount) }}
                    @endif
                    — missing PCODE-COLOR (asset) or TYPE-PCODE (manufactured), e.g. HANGER-01
                </dd>
            </div>
        </dl>
        <div class="mt-3 flex flex-wrap gap-1">
            @foreach($prepTabLabels as $prepKey => $prepLabel)
                @php $prepCount = $prepCounts[$prepKey] ?? 0; @endphp
                <a href="{{ route('items.legacy-converter', array_merge($baseParams, ['tab' => $prepKey])) }}"
                   class="rounded-md px-3 py-1.5 text-sm font-medium {{ $tab === $prepKey ? 'bg-amber-900 text-white' : ($prepCount > 0 ? 'bg-white text-amber-900 ring-1 ring-amber-300 hover:bg-amber-100' : 'cursor-default text-amber-400 ring-1 ring-amber-200') }}"
                   @if($prepCount === 0) aria-disabled="true" @endif>
                    {{ $prepLabel }} ({{ number_format($prepCount) }})
                </a>
            @endforeach
        </div>
        @if($tab === 'useless' && $uselessCount > 0)
        <form method="POST" action="{{ route('items.legacy-converter.purge-useless') }}" class="mt-3"
              onsubmit="return confirm('Permanently delete up to {{ number_format($batchSize) }} useless {{ strtolower($typeLabel) }} SKUs? This cannot be undone.');">
            @csrf
            <input type="hidden" name="type" value="{{ $itemType->value }}">
            <button type="submit" class="rounded-lg border border-red-300 bg-white px-4 py-2 text-sm font-medium text-red-700 hover:bg-red-50">
                Delete useless batch ({{ number_format(min($uselessCount, $batchSize)) }})
            </button>
        </form>
        @endif
    </div>

    <div class="rounded-xl border border-gray-200 bg-white p-3">
        <form method="GET" action="{{ route('items.legacy-converter') }}" class="flex flex-col gap-3 sm:flex-row sm:items-end">
            <input type="hidden" name="type" value="{{ $itemType->value }}">
            <input type="hidden" name="tab" value="{{ $tab }}">
            <div class="flex-1">
                <label for="legacy-converter-search" class="block text-sm font-medium text-gray-700">Search pcode or SKU</label>
                <input type="search"
                       id="legacy-converter-search"
                       name="search"
                       value="{{ $search ?? '' }}"
                       placeholder="e.g. PL25129-06 or AJJ-PL25129-06-XL"
                       class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500 sm:text-sm"
                       data-testid="legacy-converter-search">
            </div>
            <div class="flex flex-wrap gap-2">
                <button type="submit"
                        class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">
                    Search
                </button>
                @if(($search ?? '') !== '')
                    <a href="{{ route('items.legacy-converter', ['type' => $itemType->value, 'tab' => $tab]) }}"
                       class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                        Clear
                    </a>
                @endif
            </div>
        </form>
        @if($searchActive ?? false)
            <p class="mt-2 text-sm text-gray-600">
                Showing matches for &ldquo;{{ $search }}&rdquo; — status shows whether each SKU still needs conversion.
            </p>
        @endif
    </div>

    <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-white p-3">
        <div class="flex flex-wrap gap-1">
            @foreach($tabs as $key => $label)
                <a href="{{ route('items.legacy-converter', array_merge(['type' => $itemType->value, 'tab' => $key], ($key === 'pending' || $key === 'unparseable') ? ['page' => $currentPage] : [])) }}"
                   class="rounded-md px-3 py-1.5 text-sm font-medium {{ $tab === $key ? 'bg-gray-900 text-white' : 'text-gray-600 hover:bg-gray-100' }}">
                    {{ $label }}
                </a>
            @endforeach
        </div>
        @if(($tab === 'pending' || ($searchActive ?? false)) && $convertiblePageCount > 0)
        <div class="flex flex-wrap gap-2">
            <form method="POST" action="{{ route('items.legacy-converter.preview') }}">
                @csrf
                <input type="hidden" name="type" value="{{ $itemType->value }}">
                <input type="hidden" name="page" value="{{ $currentPage }}">
                @if(($search ?? '') !== '')
                    <input type="hidden" name="search" value="{{ $search }}">
                @endif
                @foreach($dataList as $item)
                    @if($preservedLegacyCode($item) === null)
                <input type="hidden" name="item_ids[]" value="{{ $item->id }}">
                    @endif
                @endforeach
                <button type="submit" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                    Preview convertible ({{ number_format($convertiblePageCount) }})
                </button>
            </form>
            <form method="POST" action="{{ route('items.legacy-converter.run') }}"
                  onsubmit="return confirm('Convert {{ number_format($convertiblePageCount) }} item(s) with empty Legacy column on page {{ $currentPage }}? Original codes are kept in legacy_code when the SKU changes.');">
                @csrf
                <input type="hidden" name="type" value="{{ $itemType->value }}">
                <input type="hidden" name="page" value="{{ $currentPage }}">
                @if(($search ?? '') !== '')
                    <input type="hidden" name="search" value="{{ $search }}">
                @endif
                @foreach($dataList as $item)
                    @if($preservedLegacyCode($item) === null)
                <input type="hidden" name="item_ids[]" value="{{ $item->id }}">
                    @endif
                @endforeach
                <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">
                    Convert this page ({{ number_format($convertiblePageCount) }})
                </button>
            </form>
        </div>
        @elseif($tab === 'pending' && ! ($searchActive ?? false))
        <p class="text-sm text-gray-500">No convertible items on this page (Legacy column already filled).</p>
        @endif
    </div>

    @if($latestRun)
        <p class="text-xs text-gray-500">
            Last run #{{ $latestRun->id }}:
            {{ $latestRun->success_count }} success,
            {{ $latestRun->failed_count }} failed,
            {{ $latestRun->skipped_count }} skipped
            @if($latestRun->finished_at)
                — {{ $latestRun->finished_at->diffForHumans() }}
            @endif
        </p>
    @endif

    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white">
        @if($tab === 'pending' || ($searchActive ?? false))
        <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-200 text-sm" data-testid="legacy-converter-pending-table">
                <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                    <tr>
                        <th class="px-4 py-3">ID</th>
                        @if($searchActive ?? false)
                            <th class="px-4 py-3">Pcode</th>
                        @endif
                        <th class="px-4 py-3">Current code</th>
                        <th class="px-4 py-3">New code</th>
                        <th class="px-4 py-3">Legacy</th>
                        @if($searchActive ?? false)
                            <th class="px-4 py-3">Status</th>
                        @endif
                        <th class="px-4 py-3">Name</th>
                        <th class="px-4 py-3">Group</th>
                        <th class="px-4 py-3 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($dataList as $item)
                        @php
                            $showUrl = $itemShowUrl($item);
                            $legacy = $preservedLegacyCode($item);
                            $preview = ($previews->get($item->id) ?? [])['parse'] ?? null;
                            $canConvert = $legacy === null && ($preview?->success ?? false);
                            $queueStatus = ($searchActive ?? false) ? $statusForItem($item) : null;
                        @endphp
                        <tr class="hover:bg-gray-50 {{ $legacy ? 'bg-gray-50/80' : '' }}">
                            <td class="px-4 py-2 text-gray-500">
                                @if($showUrl)
                                    <a href="{{ $showUrl }}" class="font-medium text-blue-600 hover:underline">{{ $item->id }}</a>
                                @else
                                    {{ $item->id }}
                                @endif
                            </td>
                            @if($searchActive ?? false)
                            <td class="px-4 py-2 font-mono text-xs text-gray-600">{{ $item->pcode ?: '—' }}</td>
                            @endif
                            <td class="px-4 py-2 font-mono">
                                @if($showUrl)
                                    <a href="{{ $showUrl }}" class="text-blue-600 hover:underline">{{ $item->code }}</a>
                                @else
                                    <span class="text-gray-900">{{ $item->code }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-2 font-mono text-green-700">
                                @if($preview?->success)
                                    {{ $preview->canonicalCode }}
                                @elseif($preview)
                                    <span class="text-red-600" title="{{ $preview->detail }}">{{ $preview->failureCode }}</span>
                                    @if($preview->detail)
                                        <span class="block text-xs text-red-500">{{ $preview->detail }}</span>
                                    @endif
                                @else
                                    —
                                @endif
                            </td>
                            <td class="px-4 py-2 font-mono text-xs {{ $legacy ? 'text-amber-700' : 'text-gray-400' }}">
                                {{ $legacy ?? ($preview?->success ? $item->code : '—') }}
                            </td>
                            @if($searchActive ?? false)
                            <td class="px-4 py-2">
                                <span class="inline-flex rounded px-2 py-0.5 text-xs font-medium {{ $statusTone[$queueStatus['key']] ?? 'bg-gray-100 text-gray-600' }}">
                                    {{ $queueStatus['label'] }}
                                </span>
                            </td>
                            @endif
                            <td class="px-4 py-2 text-gray-700">
                                @if($showUrl)
                                    <a href="{{ $showUrl }}" class="hover:text-blue-600 hover:underline">{{ $item->name }}</a>
                                @else
                                    {{ $item->name }}
                                @endif
                            </td>
                            <td class="px-4 py-2 text-gray-500">{{ $item->group_id ?? '—' }}</td>
                            <td class="px-4 py-2 text-right">
                                @if($canConvert)
                                    <form method="POST"
                                          action="{{ route('items.legacy-converter.run-item', $item) }}"
                                          class="inline"
                                          onsubmit="return confirm('Convert {{ $item->code }} to {{ $preview->canonicalCode }}? Old code moves to legacy_code for Jubelio.');">
                                        @csrf
                                        <input type="hidden" name="type" value="{{ $itemType->value }}">
                                        <input type="hidden" name="page" value="{{ $currentPage }}">
                                        @if(($search ?? '') !== '')
                                            <input type="hidden" name="search" value="{{ $search }}">
                                        @endif
                                        <button type="submit"
                                                data-testid="legacy-converter-convert-{{ $item->id }}"
                                                class="rounded-md bg-blue-600 px-2.5 py-1 text-xs font-medium text-white hover:bg-blue-700">
                                            Convert
                                        </button>
                                    </form>
                                @elseif($legacy)
                                    <span class="text-xs text-gray-400">Converted</span>
                                @else
                                    <span class="text-xs text-gray-400">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ ($searchActive ?? false) ? 9 : 7 }}" class="px-4 py-8 text-center text-gray-500">
                            @if($searchActive ?? false)
                                No items matched this search.
                            @else
                                No pending items.
                            @endif
                        </td></tr>
                    @endforelse
                </tbody>
            </table>
            </div>
        @elseif($tab === 'completed')
        <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                    <tr>
                        <th class="px-4 py-3">Item</th>
                        <th class="px-4 py-3">Original</th>
                        <th class="px-4 py-3">Canonical</th>
                        <th class="px-4 py-3">Run</th>
                        <th class="px-4 py-3">When</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($dataList as $result)
                        @php $showUrl = $itemShowUrl($result->item); @endphp
                        <tr class="hover:bg-gray-50">
                            <td class="px-4 py-2 text-gray-500">
                                @if($showUrl)
                                    <a href="{{ $showUrl }}" class="font-medium text-blue-600 hover:underline">{{ $result->item_id }}</a>
                                @else
                                    {{ $result->item_id }}
                                @endif
                            </td>
                            <td class="px-4 py-2 font-mono text-gray-700">{{ $result->snapshot['original_code'] ?? '—' }}</td>
                            <td class="px-4 py-2 font-mono">
                                @if($showUrl)
                                    <a href="{{ $showUrl }}" class="text-blue-600 hover:underline">{{ $result->snapshot['canonical_code'] ?? $result->item?->code }}</a>
                                @else
                                    <span class="text-gray-900">{{ $result->snapshot['canonical_code'] ?? '—' }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-2 text-gray-500">#{{ $result->run_id }}</td>
                            <td class="px-4 py-2 text-gray-500">{{ $result->created_at?->format('Y-m-d H:i') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-8 text-center text-gray-500">No completed conversions yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
            </div>
        @elseif($isPrepTab)
            <div class="border-b border-gray-200 bg-gray-50 px-4 py-3">
                <h3 class="text-sm font-semibold text-gray-900">{{ $prepTabLabels[$tab] ?? 'Prep review' }}</h3>
                <p class="mt-0.5 text-xs text-gray-500">
                    @if($tab === 'useless')
                        Hard-delete candidates — created more than one year ago and never used in any transaction.
                    @elseif($tab === 'super-old')
                        Excluded from the conversion queue — created more than five years ago with no transactions in the last two years.
                    @else
                        Excluded from the conversion queue — SKU code does not match the minimum legacy structure for this item type.
                    @endif
                </p>
            </div>
            <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-200 text-sm" data-testid="legacy-converter-prep-table">
                <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                    <tr>
                        <th class="px-4 py-3">ID</th>
                        <th class="px-4 py-3">Code</th>
                        <th class="px-4 py-3">Name</th>
                        <th class="px-4 py-3">Created</th>
                        <th class="px-4 py-3">Group</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($dataList as $item)
                        @php $showUrl = $itemShowUrl($item); @endphp
                        <tr class="hover:bg-gray-50">
                            <td class="px-4 py-2 text-gray-500">
                                @if($showUrl)
                                    <a href="{{ $showUrl }}" class="font-medium text-blue-600 hover:underline">{{ $item->id }}</a>
                                @else
                                    {{ $item->id }}
                                @endif
                            </td>
                            <td class="px-4 py-2 font-mono">
                                @if($showUrl)
                                    <a href="{{ $showUrl }}" class="text-blue-600 hover:underline">{{ $item->code }}</a>
                                @else
                                    <span class="text-gray-900">{{ $item->code }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-2 text-gray-700">
                                @if($showUrl)
                                    <a href="{{ $showUrl }}" class="hover:text-blue-600 hover:underline">{{ $item->name }}</a>
                                @else
                                    {{ $item->name }}
                                @endif
                            </td>
                            <td class="px-4 py-2 text-gray-500">{{ $item->created_at?->format('Y-m-d') ?? '—' }}</td>
                            <td class="px-4 py-2 text-gray-500">{{ $item->group_id ?: '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-8 text-center text-gray-500">No items in this prep category.</td></tr>
                    @endforelse
                </tbody>
            </table>
            </div>
        @elseif($tab === 'failed')
        <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                    <tr>
                        <th class="px-4 py-3">Item</th>
                        <th class="px-4 py-3">Code</th>
                        <th class="px-4 py-3">Failure</th>
                        <th class="px-4 py-3">Detail</th>
                        <th class="px-4 py-3">Run</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($dataList as $result)
                        @php
                            $showUrl = $itemShowUrl($result->item);
                            $code = $result->item?->code ?? ($result->snapshot['original_code'] ?? '—');
                        @endphp
                        <tr class="hover:bg-gray-50">
                            <td class="px-4 py-2 text-gray-500">
                                @if($showUrl)
                                    <a href="{{ $showUrl }}" class="font-medium text-blue-600 hover:underline">{{ $result->item_id }}</a>
                                @else
                                    {{ $result->item_id }}
                                @endif
                            </td>
                            <td class="px-4 py-2 font-mono">
                                @if($showUrl)
                                    <a href="{{ $showUrl }}" class="text-blue-600 hover:underline">{{ $code }}</a>
                                @else
                                    <span class="text-gray-700">{{ $code }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-2">
                                <span class="rounded bg-red-100 px-2 py-0.5 font-mono text-xs font-semibold text-red-800">{{ $result->failure_code }}</span>
                            </td>
                            <td class="px-4 py-2 text-gray-600">{{ $result->detail }}</td>
                            <td class="px-4 py-2 text-gray-500">#{{ $result->run_id }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-8 text-center text-gray-500">No failures recorded.</td></tr>
                    @endforelse
                </tbody>
            </table>
            </div>
        @endif
    </div>

    @if(method_exists($dataList, 'links'))
        <div>{{ $dataList->links() }}</div>
    @endif
</div>
@endsection
