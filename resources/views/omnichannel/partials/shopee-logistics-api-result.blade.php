@php
/** @var array<string, mixed>|null $result */
$result = $result ?? null;
@endphp
@if(is_array($result))
@php
    $ok = (bool) ($result['ok'] ?? false);
    $border = $ok ? 'border-green-200 dark:border-green-900' : 'border-amber-200 dark:border-amber-900';
    $bg = $ok ? 'bg-green-50/50 dark:bg-green-950/20' : 'bg-amber-50/50 dark:bg-amber-950/20';
    $bodyJson = json_encode($result['body'] ?? null, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $queryJson = json_encode($result['query'] ?? null, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $sentJson = json_encode($result['body_sent'] ?? null, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
@endphp
<div class="rounded-xl border {{ $border }} {{ $bg }} shadow-sm" data-testid="shopee-logistics-api-result">
    <div class="border-b border-gray-100 px-3 py-2.5 dark:border-gray-700">
        <span class="text-sm font-medium text-gray-800 dark:text-gray-100">
            Hasil API — {{ $result['preset'] ?? '—' }}
            @if($ok)
                <span class="ml-2 rounded bg-green-100 px-1.5 py-0.5 text-xs font-semibold text-green-900 dark:bg-green-900/40 dark:text-green-100">ok</span>
            @else
                <span class="ml-2 rounded bg-amber-100 px-1.5 py-0.5 text-xs font-semibold text-amber-900 dark:bg-amber-900/40 dark:text-amber-100">gagal</span>
            @endif
        </span>
    </div>
    <div class="flex flex-col gap-3 p-3 text-xs text-gray-700 dark:text-gray-300">
        <dl class="grid gap-1 sm:grid-cols-2">
            <div><dt class="font-medium text-gray-500">fetched_at</dt><dd class="font-mono">{{ $result['fetched_at'] ?? '—' }}</dd></div>
            <div><dt class="font-medium text-gray-500">http_status</dt><dd class="font-mono">{{ $result['http_status'] ?? '—' }}</dd></div>
            <div><dt class="font-medium text-gray-500">shop_id</dt><dd class="font-mono">{{ $result['shop_id'] ?? '—' }} <span class="text-gray-500">({{ $result['shop_id_source'] ?? '—' }})</span></dd></div>
            @if(filled($result['error'] ?? null))
            <div class="sm:col-span-2"><dt class="font-medium text-red-600">error</dt><dd class="text-red-700 dark:text-red-300">{{ $result['error'] }}</dd></div>
            @endif
        </dl>

        @if(filled($result['download_token'] ?? null))
        <p>
            <a href="{{ route('omnichannel.tools.shopee-logistics-api.download', ['token' => $result['download_token']]) }}"
               class="inline-flex h-9 items-center rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800"
               data-testid="shopee-logistics-api-download-link">Unduh file biner</a>
            <span class="ml-2 text-[10px] text-gray-500">Tautan sekali pakai ±10 menit.</span>
        </p>
        @endif

        @if(filled($result['query'] ?? null))
        <div>
            <p class="mb-1 text-[10px] font-medium uppercase text-gray-500">query dikirim (GET)</p>
            <pre class="max-h-48 overflow-auto rounded-lg border border-gray-200 bg-gray-50 p-2 font-mono text-[11px] dark:border-gray-700 dark:bg-gray-900/60" data-testid="shopee-logistics-api-result-query">{{ $queryJson }}</pre>
        </div>
        @endif

        @if(filled($result['body_sent'] ?? null))
        <div>
            <p class="mb-1 text-[10px] font-medium uppercase text-gray-500">body dikirim (POST)</p>
            <pre class="max-h-48 overflow-auto rounded-lg border border-gray-200 bg-gray-50 p-2 font-mono text-[11px] dark:border-gray-700 dark:bg-gray-900/60" data-testid="shopee-logistics-api-result-body-sent">{{ $sentJson }}</pre>
        </div>
        @endif

        <div>
            <p class="mb-1 text-[10px] font-medium uppercase text-gray-500">response body</p>
            <pre class="max-h-[28rem] overflow-auto rounded-lg border border-gray-200 bg-gray-50 p-2 font-mono text-[11px] dark:border-gray-700 dark:bg-gray-900/60" data-testid="shopee-logistics-api-result-body">{{ $bodyJson }}</pre>
        </div>
    </div>
</div>
@endif