<?php

namespace App\Services\Marketplace;

use App\Models\ScheduledTask;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Last completion snapshot + staleness hints for omnichannel:post-shipped-orders (cron + manual CLI).
 */
class OmnichannelPostShippedCronRunService
{
    public const CACHE_KEY = 'omnichannel.post_shipped_cron.last_run';

    public const LOG_MESSAGE = 'Omnichannel post-shipped-orders tick';

    public const LOG_CHANNEL = 'omnichannel_post_sell';

    public const SCHEDULED_COMMAND = 'omnichannel:post-shipped-orders';

    public const MAX_ERROR_LINES = 10;

    public const SKIP_REASON_TOP = 8;

    /** Env set by {@see \App\Console\Commands\DispatchScheduledTasks} while a managed command runs. */
    public const SCHEDULED_DISPATCH_ENV = 'ARIA_SCHEDULED_TASK_DISPATCH';

    /**
     * @return array<string, mixed>|null
     */
    public function lastRun(): ?array
    {
        $payload = Cache::get(self::CACHE_KEY);

        return is_array($payload) ? $payload : null;
    }

    public function scheduledTask(): ?ScheduledTask
    {
        return ScheduledTask::query()
            ->where('command', self::SCHEDULED_COMMAND)
            ->first();
    }

    /**
     * @param  array{
     *     path: 'sell'|'return',
     *     trigger: 'scheduled'|'manual'|'unknown',
     *     mode: string,
     *     channel: ?string,
     *     enabled: bool,
     *     dry_run: bool,
     *     reconciled: int,
     *     stats: array<string, mixed>,
     *     exit: 'success'|'failure',
     *     failure_message: ?string,
     *     duration_ms: int,
     * }  $context
     */
    public function finishTick(array $context): void
    {
        $stats = $context['stats'] ?? [];
        $errors = is_array($stats['errors'] ?? null) ? $stats['errors'] : [];
        $skipReasons = is_array($stats['skip_reasons'] ?? null) ? $stats['skip_reasons'] : [];

        $errorsPreview = array_slice($errors, 0, self::MAX_ERROR_LINES);
        $topSkip = collect($skipReasons)
            ->sortDesc()
            ->take(self::SKIP_REASON_TOP)
            ->all();

        $payload = [
            'path' => $context['path'],
            'trigger' => $context['trigger'],
            'mode' => $context['mode'],
            'channel' => $context['channel'],
            'enabled' => (bool) ($context['enabled'] ?? false),
            'dry_run' => (bool) ($context['dry_run'] ?? false),
            'reconciled' => (int) ($context['reconciled'] ?? 0),
            'stats' => [
                'processed' => (int) ($stats['processed'] ?? 0),
                'posted' => (int) ($stats['posted'] ?? 0),
                'skipped' => (int) ($stats['skipped'] ?? 0),
                'dry_run' => (int) ($stats['dry_run'] ?? 0),
                'errors' => $errors,
                'skip_reasons' => $skipReasons,
            ],
            'skip_reasons_top' => $topSkip,
            'errors_preview' => $errorsPreview,
            'errors_truncated' => count($errors) > count($errorsPreview),
            'exit' => $context['exit'],
            'failure_message' => $context['failure_message'] ?? null,
            'duration_ms' => (int) ($context['duration_ms'] ?? 0),
            'run_at' => now()->toIso8601String(),
            'run_at_wib' => now()->timezone('Asia/Jakarta')->format('Y-m-d H:i:s T'),
        ];

        Log::channel(self::LOG_CHANNEL)->info(self::LOG_MESSAGE, [
            'path' => $payload['path'],
            'trigger' => $payload['trigger'],
            'mode' => $payload['mode'],
            'channel' => $payload['channel'],
            'enabled' => $payload['enabled'],
            'dry_run' => $payload['dry_run'],
            'reconciled' => $payload['reconciled'],
            'processed' => $payload['stats']['processed'],
            'posted' => $payload['stats']['posted'],
            'skipped' => $payload['stats']['skipped'],
            'dry_run_count' => $payload['stats']['dry_run'],
            'errors_count' => count($errors),
            'skip_reasons_top' => $topSkip,
            'exit' => $payload['exit'],
            'failure_message' => $payload['failure_message'],
            'duration_ms' => $payload['duration_ms'],
        ]);

        if ($payload['exit'] === 'success') {
            Cache::put(self::CACHE_KEY, $payload, now()->addDays(14));
        }
    }

    public function detectTrigger(Command $command): string
    {
        if ($this->runningFromScheduledDispatcher()) {
            return 'scheduled';
        }

        $maintainerFlags = [
            $command->option('drain'),
            $command->option('order-ref'),
            $command->option('max-per-run'),
            $command->option('limit'),
            $command->option('channel'),
            $command->option('dry-run'),
            $command->option('returns'),
        ];

        foreach ($maintainerFlags as $flag) {
            if ($flag !== null && $flag !== false && $flag !== '') {
                return 'manual';
            }
        }

        return 'unknown';
    }

    public function runningFromScheduledDispatcher(): bool
    {
        $value = $_ENV[self::SCHEDULED_DISPATCH_ENV] ?? getenv(self::SCHEDULED_DISPATCH_ENV);

        return $value === '1' || $value === 1 || $value === true;
    }

    public function frequencyMinutes(string $frequency): int
    {
        return match ($frequency) {
            'everyMinute' => 1,
            'everyTwoMinutes' => 2,
            'everyFiveMinutes' => 5,
            'everyTenMinutes' => 10,
            'everyThirtyMinutes' => 30,
            'hourly' => 60,
            'everyTwoHours' => 120,
            'everyThreeHours' => 180,
            'everySixHours' => 360,
            'daily' => 24 * 60,
            'weekly' => 7 * 24 * 60,
            'monthly' => 30 * 24 * 60,
            'quarterly' => 90 * 24 * 60,
            'yearly' => 365 * 24 * 60,
            default => 1,
        };
    }

    public function staleAfterMinutes(?ScheduledTask $task): int
    {
        $minutes = $task !== null
            ? $this->frequencyMinutes((string) $task->frequency)
            : 5;

        return max(2, $minutes * 2);
    }

    /**
     * @return array{
     *     scheduled_task: ?ScheduledTask,
     *     stale_after_minutes: int,
     *     cache_stale: bool,
     *     dispatcher_stale: bool,
     *     task_inactive: bool,
     *     warnings: list<string>,
     * }
     */
    public function healthSnapshot(): array
    {
        $task = $this->scheduledTask();
        $staleAfter = $this->staleAfterMinutes($task);
        $lastRun = $this->lastRun();
        $warnings = [];

        $taskInactive = $task !== null && ! $task->active;
        if ($taskInactive) {
            $warnings[] = 'Tugas Cron Manager «Omnichannel post shipped marketplace sells» tidak aktif.';
        }

        $cacheStale = false;
        if ($lastRun === null) {
            $cacheStale = true;
            $warnings[] = 'Belum ada snapshot run command (cache kosong). Jalankan command sekali atau cek log.';
        } else {
            $runAt = Carbon::parse($lastRun['run_at'] ?? now());
            if ($runAt->lt(now()->subMinutes($staleAfter))) {
                $cacheStale = true;
                $warnings[] = 'Snapshot run terakhir lebih lama dari ~'.$staleAfter.' menit (2× frekuensi cron).';
            }
        }

        $dispatcherStale = false;
        if ($task !== null && $task->active) {
            if ($task->last_run_at === null) {
                $dispatcherStale = true;
                $warnings[] = 'Cron Manager belum pernah mencatat last_run_at untuk command ini.';
            } elseif ($task->last_run_at->lt(now()->subMinutes($staleAfter))) {
                $dispatcherStale = true;
                $warnings[] = 'last_run_at Cron Manager sudah lama — dispatcher mungkin tidak jalan atau command gagal.';
            }
        }

        return [
            'scheduled_task' => $task,
            'stale_after_minutes' => $staleAfter,
            'cache_stale' => $cacheStale,
            'dispatcher_stale' => $dispatcherStale,
            'task_inactive' => $taskInactive,
            'warnings' => $warnings,
        ];
    }
}