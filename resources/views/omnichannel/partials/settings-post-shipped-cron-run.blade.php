@php
use App\Services\Marketplace\OmnichannelPostShippedCronRunService;

$postShippedCronLastRun = $postShippedCronLastRun ?? null;
$postShippedCronHealth = $postShippedCronHealth ?? [];
$scheduledTask = $postShippedCronHealth['scheduled_task'] ?? null;
$warnings = is_array($postShippedCronHealth['warnings'] ?? null) ? $postShippedCronHealth['warnings'] : [];
$staleAfter = (int) ($postShippedCronHealth['stale_after_minutes'] ?? 10);
$lastStats = is_array($postShippedCronLastRun['stats'] ?? null) ? $postShippedCronLastRun['stats'] : null;
$showWarning = ($postShippedCronHealth['cache_stale'] ?? false)
    || ($postShippedCronHealth['dispatcher_stale'] ?? false)
    || ($postShippedCronHealth['task_inactive'] ?? false);
$logToken = OmnichannelPostShippedCronRunService::LOG_MESSAGE;
@endphp

<section class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800/50"
         data-testid="omnichannel-post-shipped-cron-last-run">
    <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">Last native post cron run</h2>
    <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
        Snapshot dari command <code class="text-xs">omnichannel:post-shipped-orders</code> (cache 14 hari, cron + manual).
        Peringatan jika lebih lama dari ~{{ $staleAfter }} menit (2× frekuensi Cron Manager) atau tugas tidak aktif.
    </p>

  @if($showWarning && $warnings !== [])
    <div class="mt-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100"
         data-testid="omnichannel-post-shipped-cron-stale-warning">
        <p class="text-xs font-semibold uppercase">Perlu cek</p>
        <ul class="mt-1 list-inside list-disc text-xs">
            @foreach($warnings as $line)
            <li>{{ $line }}</li>
            @endforeach
        </ul>
    </div>
  @endif

    <dl class="mt-4 grid gap-2 text-sm sm:grid-cols-2">
        <div class="rounded-lg border border-gray-100 bg-gray-50 px-3 py-2 dark:border-gray-600 dark:bg-gray-900/40">
            <dt class="text-[10px] font-semibold uppercase text-gray-500">Cron Manager</dt>
            <dd class="mt-0.5 text-gray-800 dark:text-gray-200">
                @if($scheduledTask === null)
                    Tugas tidak ditemukan di <code class="text-[11px]">scheduled_tasks</code>.
                @else
                    <span class="{{ $scheduledTask->active ? 'text-green-800' : 'text-amber-800' }} font-medium">
                        {{ $scheduledTask->active ? 'Aktif' : 'Nonaktif' }}
                    </span>
                    · {{ $scheduledTask->frequency }}
                    @if($scheduledTask->last_run_at)
                        <br><span class="text-xs text-gray-600">dispatcher last_run_at: {{ $scheduledTask->last_run_at->timezone('Asia/Jakarta')->format('Y-m-d H:i T') }}</span>
                    @endif
                @endif
            </dd>
        </div>
        <div class="rounded-lg border border-gray-100 bg-gray-50 px-3 py-2 dark:border-gray-600 dark:bg-gray-900/40">
            <dt class="text-[10px] font-semibold uppercase text-gray-500">Log grep</dt>
            <dd class="mt-0.5 font-mono text-[11px] text-gray-700 dark:text-gray-300">
                grep '{{ $logToken }}' storage/logs/laravel.log
            </dd>
        </div>
    </dl>

  @if($lastStats === null)
    <p class="mt-4 text-sm text-gray-500" data-testid="omnichannel-post-shipped-cron-empty">
        Belum ada run sukses tercatat. Aktifkan
        <a href="{{ route('scheduled-tasks.index') }}" class="text-blue-700 underline">Cron Manager</a>
        dan pastikan <code class="text-xs">app:dispatch-scheduled-tasks</code> jalan.
    </p>
  @else
    <div class="mt-4 rounded-lg border border-gray-200 bg-gray-50 p-3 text-sm dark:border-gray-600 dark:bg-gray-900/50">
        <p class="text-xs font-semibold uppercase text-gray-500">Run terakhir (sukses)</p>
        <p class="mt-1 text-xs text-gray-600 dark:text-gray-300">
            {{ $postShippedCronLastRun['run_at_wib'] ?? $postShippedCronLastRun['run_at'] ?? '—' }}
            · trigger <strong>{{ $postShippedCronLastRun['trigger'] ?? '—' }}</strong>
            · path <strong>{{ $postShippedCronLastRun['path'] ?? 'sell' }}</strong>
            · mode <code class="text-[11px]">{{ $postShippedCronLastRun['mode'] ?? '—' }}</code>
            · {{ (int) ($postShippedCronLastRun['duration_ms'] ?? 0) }} ms
        </p>
        <div class="mt-2 flex flex-wrap gap-3 text-sm">
            <span><strong>processed</strong> {{ (int) ($lastStats['processed'] ?? 0) }}</span>
            <span><strong>posted</strong> {{ (int) ($lastStats['posted'] ?? 0) }}</span>
            <span><strong>skipped</strong> {{ (int) ($lastStats['skipped'] ?? 0) }}</span>
            <span><strong>reconciled</strong> {{ (int) ($postShippedCronLastRun['reconciled'] ?? 0) }}</span>
            <span><strong>errors</strong> {{ count($lastStats['errors'] ?? []) }}</span>
        </div>
        @if(! empty($postShippedCronLastRun['skip_reasons_top']))
        <p class="mt-2 text-[10px] font-semibold uppercase text-gray-500">Skip reasons (top)</p>
        <ul class="mt-1 text-[11px] text-gray-700 dark:text-gray-300">
            @foreach($postShippedCronLastRun['skip_reasons_top'] as $reason => $count)
            <li><code>{{ $reason }}</code> × {{ (int) $count }}</li>
            @endforeach
        </ul>
        @endif
        @if(! empty($postShippedCronLastRun['errors_preview']))
        <ul class="mt-2 max-h-32 overflow-y-auto text-[11px] text-amber-900 dark:text-amber-200">
            @foreach($postShippedCronLastRun['errors_preview'] as $line)
            <li class="font-mono">{{ $line }}</li>
            @endforeach
        </ul>
        @endif
    </div>
  @endif

    <p class="mt-3 text-[10px] text-gray-500">
        Trigger <code class="text-[10px]">scheduled</code> = lewat <code class="text-[10px]">app:dispatch-scheduled-tasks</code>.
        Invoke manual tanpa flag maintainer = <code class="text-[10px]">unknown</code> (bukan scheduler).
    </p>
</section>