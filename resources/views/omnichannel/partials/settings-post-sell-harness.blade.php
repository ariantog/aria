@php
$postSellHarnessLastRun = $postSellHarnessLastRun ?? null;
$canRunPostSellHarness = $canEditLowStock ?? false;
$lastStats = is_array($postSellHarnessLastRun['stats'] ?? null) ? $postSellHarnessLastRun['stats'] : null;
@endphp

<section class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800/50"
         data-testid="omnichannel-post-sell-test-harness">
    <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">Native SELL — uji dry-run (Shopee)</h2>
    <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
        Jalankan batch kecil <strong>tanpa SSH</strong> untuk memvalidasi eligibilitas dan resolusi SKU sebelum mengaktifkan posting live.
        Tombol ini selalu memaksa <strong>dry-run</strong> (tidak membuat transaksi), terlepas dari env.
    </p>

    <dl class="mt-4 grid gap-2 text-sm sm:grid-cols-2">
        <div class="rounded-lg border border-gray-100 bg-gray-50 px-3 py-2 dark:border-gray-600 dark:bg-gray-900/40">
            <dt class="text-[10px] font-semibold uppercase text-gray-500">OMNICHANNEL_POST_SELLS</dt>
            <dd class="mt-0.5 font-medium {{ ($postSellEnabled ?? false) ? 'text-green-800' : 'text-amber-800' }}">
                {{ ($postSellEnabled ?? false) ? 'true (live posting diizinkan)' : 'false (belum live)' }}
            </dd>
        </div>
        <div class="rounded-lg border border-gray-100 bg-gray-50 px-3 py-2 dark:border-gray-600 dark:bg-gray-900/40">
            <dt class="text-[10px] font-semibold uppercase text-gray-500">OMNICHANNEL_POST_SELL_DRY_RUN</dt>
            <dd class="mt-0.5 font-medium {{ ($postSellEnvDryRun ?? false) ? 'text-blue-800' : 'text-gray-700' }}">
                @if($postSellEnabled ?? false)
                    diabaikan saat POST_SELLS=true — cron posting live; uji shadow via <code class="text-[11px]">omnichannel:post-shipped-orders --dry-run</code>
                @else
                    {{ ($postSellEnvDryRun ?? false) ? 'true (cron shadow)' : 'false' }}
                @endif
            </dd>
        </div>
        <div class="rounded-lg border border-gray-100 bg-gray-50 px-3 py-2 dark:border-gray-600 dark:bg-gray-900/40 sm:col-span-2">
            <dt class="text-[10px] font-semibold uppercase text-gray-500">Gate</dt>
            <dd class="mt-0.5 font-mono text-xs text-gray-800 dark:text-gray-200">{{ $postSellGate ?? 'shipped' }}</dd>
        </div>
    </dl>

    @if($canRunPostSellHarness)
    <form method="post" action="{{ route('omnichannel.settings.post-sell-dry-run') }}" class="mt-4 flex flex-wrap items-end gap-2">
        @csrf
        <div>
            <label for="post_sell_harness_limit" class="mb-1 block text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Limit order (max {{ $postSellHarnessMaxLimit ?? 10 }})</label>
            <input type="number" name="limit" id="post_sell_harness_limit"
                   value="{{ old('limit', $postSellHarnessDefaultLimit ?? 5) }}"
                   min="1" max="{{ $postSellHarnessMaxLimit ?? 10 }}"
                   class="h-9 w-24 rounded-lg border border-gray-300 px-2 text-sm dark:border-gray-600 dark:bg-gray-800">
        </div>
        <button type="submit"
                class="h-9 rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800"
                data-testid="omnichannel-post-sell-harness-run">
            Jalankan dry-run Shopee
        </button>
    </form>
    @else
    <p class="mt-4 text-xs text-gray-500">Perlu permission <code>omnichannel-settings-edit</code> untuk menjalankan batch.</p>
    @endif

    @if($lastStats !== null)
    <div class="mt-4 rounded-lg border border-gray-200 bg-gray-50 p-3 text-sm dark:border-gray-600 dark:bg-gray-900/50"
         data-testid="omnichannel-post-sell-harness-last-run">
        <p class="text-xs font-semibold uppercase text-gray-500">Run terakhir</p>
        <p class="mt-1 text-xs text-gray-600 dark:text-gray-300">
            {{ $postSellHarnessLastRun['run_at'] ?? '—' }}
            · {{ $postSellHarnessLastRun['user_name'] ?? '—' }}
            · limit {{ (int) ($postSellHarnessLastRun['limit'] ?? 0) }}
        </p>
        <div class="mt-2 flex flex-wrap gap-3 text-sm">
            <span><strong>processed</strong> {{ (int) ($lastStats['processed'] ?? 0) }}</span>
            <span><strong>dry_run</strong> {{ (int) ($lastStats['dry_run'] ?? 0) }}</span>
            <span><strong>skipped</strong> {{ (int) ($lastStats['skipped'] ?? 0) }}</span>
            <span><strong>posted</strong> {{ (int) ($lastStats['posted'] ?? 0) }}</span>
            <span><strong>errors</strong> {{ count($lastStats['errors'] ?? []) }}</span>
        </div>
        @if(! empty($postSellHarnessLastRun['errors_preview']))
        <ul class="mt-2 max-h-32 overflow-y-auto text-[11px] text-amber-900 dark:text-amber-200">
            @foreach($postSellHarnessLastRun['errors_preview'] as $line)
            <li class="font-mono">{{ $line }}</li>
            @endforeach
        </ul>
        @if(! empty($postSellHarnessLastRun['errors_truncated']))
        <p class="mt-1 text-[10px] text-gray-500">Error dipotong — lihat juga <a href="{{ route('omnichannel.orders.index') }}" class="text-blue-700 underline">Current orders</a> (kartu post errors).</p>
        @endif
        @endif
    </div>
    @endif
</section>

<section class="rounded-xl border border-indigo-200 bg-indigo-50/60 p-4 dark:border-indigo-800 dark:bg-indigo-950/30"
         data-testid="omnichannel-post-sell-cutover-checklist">
    <h2 class="text-sm font-semibold text-indigo-950 dark:text-indigo-100">Checklist cutover native SELL (§4 panduan)</h2>
    <ul class="mt-3 list-inside list-disc space-y-2 text-sm text-indigo-950/90 dark:text-indigo-100/90">
        <li>
            Rapikan tautan SKU di
            <a href="{{ route('omnichannel.item-links.index') }}" class="font-medium text-blue-800 underline">Omnichannel → Item links</a>
            dan antrean <a href="{{ route('omnichannel.item-link-failures.index') }}" class="font-medium text-blue-800 underline">link failures</a>.
        </li>
        <li>
            Gate fulfillment: <strong>Shipped (platform)</strong> — tab ready-to-ship / cetak AWB tidak memicu posting SELL.
        </li>
        <li>
            Saat <code class="text-xs">OMNICHANNEL_POST_SELLS=false</code>: boleh <code class="text-xs">OMNICHANNEL_POST_SELL_DRY_RUN=true</code> untuk cron shadow, atau tombol dry-run di atas / <code class="text-xs">omnichannel:post-shipped-orders --dry-run</code>; bandingkan dengan
            <a href="{{ route('omnichannel.orders.index') }}" class="font-medium text-blue-800 underline">Current orders</a> dan log Jubelio.
            Setelah <code class="text-xs">POST_SELLS=true</code>, env dry-run tidak dipakai — gunakan flag <code class="text-xs">--dry-run</code> untuk uji.
        </li>
        <li>Pastikan tidak ada error &quot;item tidak tertaut&quot; untuk SKU rutin.</li>
        <li>Satu SELL per invoice <code class="text-xs">SP-…</code> (reconcile safety net aktif).</li>
        <li>
            Setelah yakin: <code class="text-xs">OMNICHANNEL_POST_SELLS=true</code>, aktifkan
            <a href="{{ route('scheduled-tasks.index') }}" class="font-medium text-blue-800 underline">Cron Manager</a>
            — tugas <strong>Omnichannel post shipped marketplace sells</strong>.
        </li>
        <li class="font-medium text-red-900 dark:text-red-200">
            <strong>Pause</strong> cron <code class="text-xs">jubelio:order-jubelio-to-aria</code> per channel di Cron Manager (hindari double post).
            Lihat juga <a href="{{ route('jubelio.index') }}" class="underline">Jubelio orders</a>.
        </li>
    </ul>
    <p class="mt-3 text-[10px] text-indigo-800/80 dark:text-indigo-200/70">
        PDF lengkap:
        <a href="{{ route('omnichannel.settings.cutover-checklist-pdf') }}" class="underline">Unduh panduan cek cutover</a>.
    </p>
</section>