<?php

namespace App\Services\Marketplace;

use App\Models\ScheduledTask;
use App\Services\Marketplace\Contracts\MissedPushChannelReconciler;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The daily comparison of Aria's orders with each marketplace's own order list (Shopee, and TikTok Shop
 * with Tokopedia). An order the marketplace has and Aria does not is brought in like a push.
 */
class MarketplaceMissedPushReconcileService
{
    public const SCHEDULED_COMMAND = 'marketplace:reconcile-missed-orders';

    /** Where the last run's numbers are kept for the Missed push page. */
    public const LAST_RUN_SETTING_KEY = 'missed_push_reconcile_last_run';

    /** Missing orders listed per channel in one run's result (the counts are never capped). */
    public const MAX_FOUND_ROWS = 200;

    public function __construct(
        private ShopeeMissedPushReconcileService $shopee,
        private TikTokMissedPushReconcileService $tiktok,
        private OmnichannelSettingStore $settings,
    ) {}

    public function scheduledTask(): ?ScheduledTask
    {
        return ScheduledTask::query()
            ->where('command', self::SCHEDULED_COMMAND)
            ->first();
    }

    public function cronManagerActive(): bool
    {
        $task = $this->scheduledTask();

        return $task !== null && $task->active;
    }

    /**
     * Cron Manager is the on/off switch for scheduled runs; manual CLI always runs channels.
     */
    public static function channelsEnabled(): bool
    {
        $cronRun = app(OmnichannelPostShippedCronRunService::class);
        if (! $cronRun->runningFromScheduledDispatcher()) {
            return true;
        }

        $task = ScheduledTask::query()
            ->where('command', self::SCHEDULED_COMMAND)
            ->first();

        return $task !== null && $task->active;
    }

    /**
     * @param  string|null  $channel  shopee | tiktok (TikTok Shop and Tokopedia) | all (default)
     * @return array<string, array{shops: int, shop_refs: list<string>, orders_seen: int, gaps_queued: int, ingested: int, skipped: int, ignored: int, ingest_tried: int, deferred: int, errors: list<string>, found: list<array<string, string>>, seconds: float}>
     */
    public function reconcile(
        ?string $channel = null,
        ?string $onlyShopRef = null,
        ?int $days = null,
        bool $ingestGaps = true,
    ): array {
        $channel = strtolower(trim((string) ($channel ?? 'all')));

        /** @var list<MissedPushChannelReconciler> $reconcilers */
        $reconcilers = match ($channel) {
            'shopee' => [$this->shopee],
            'tiktok', 'tokopedia' => [$this->tiktok],
            default => [$this->shopee, $this->tiktok],
        };

        $scheduled = app(OmnichannelPostShippedCronRunService::class)->runningFromScheduledDispatcher();
        MarketplaceMissedPushReconcileRunHolder::set(
            $ingestGaps ? MarketplaceMissedPushReconcileRunContext::start($scheduled) : null,
        );

        $results = [];
        try {
            foreach ($reconcilers as $reconciler) {
                if (! $reconciler->enabled()) {
                    continue;
                }

                $startedAt = microtime(true);

                // One marketplace that does not answer must not stop the check of the other.
                try {
                    $result = $reconciler->reconcile($onlyShopRef, $days, $ingestGaps);
                } catch (Throwable $e) {
                    Log::warning('Missed-push reconcile crashed for one channel', [
                        'channel' => $reconciler->channel(),
                        'message' => $e->getMessage(),
                    ]);

                    $result = self::emptySummary();
                    $result['errors'][] = ucfirst($reconciler->channel()).': '.$e->getMessage();
                }

                $result['seconds'] = round(microtime(true) - $startedAt, 1);
                $results[$reconciler->channel()] = $result;
            }
        } finally {
            MarketplaceMissedPushReconcileRunHolder::set(null);
        }

        return $results;
    }

    /**
     * Keep the numbers of a run for the Missed push page (people who use Aria have no command line).
     *
     * @param  array<string, array<string, mixed>>  $results
     */
    public function rememberLastRun(array $results, bool $ingestGaps, bool $scheduled): void
    {
        if ($results === []) {
            return;
        }

        $channels = [];
        foreach ($results as $channel => $result) {
            $channels[$channel] = [
                'shops' => (int) ($result['shops'] ?? 0),
                'shop_refs' => array_slice(array_map('strval', (array) ($result['shop_refs'] ?? [])), 0, 30),
                'orders_seen' => (int) ($result['orders_seen'] ?? 0),
                'gaps_queued' => (int) ($result['gaps_queued'] ?? 0),
                'ingested' => (int) ($result['ingested'] ?? 0),
                'ignored' => (int) ($result['ignored'] ?? 0),
                'deferred' => (int) ($result['deferred'] ?? 0),
                'seconds' => (float) ($result['seconds'] ?? 0),
                'errors' => array_map(
                    fn ($error): string => mb_substr((string) $error, 0, 300),
                    array_slice((array) ($result['errors'] ?? []), 0, 5),
                ),
                'error_count' => count((array) ($result['errors'] ?? [])),
            ];
        }

        try {
            $stored = json_decode((string) $this->settings->getString(self::LAST_RUN_SETTING_KEY, ''), true);
            $stored = is_array($stored) ? $stored : [];

            // A run for one channel keeps the other channel's last numbers.
            foreach ($channels as $channel => $row) {
                $stored[$channel] = array_merge($row, [
                    'at' => now()->toIso8601String(),
                    'ingest' => $ingestGaps,
                    'scheduled' => $scheduled,
                ]);
            }

            $this->settings->set(self::LAST_RUN_SETTING_KEY, (string) json_encode($stored));
        } catch (Throwable $e) {
            Log::warning('Missed-push reconcile last run could not be stored', ['message' => $e->getMessage()]);
        }
    }

    /**
     * @return array<string, array<string, mixed>> channel => last run numbers
     */
    public function lastRun(): array
    {
        try {
            $stored = json_decode((string) $this->settings->getString(self::LAST_RUN_SETTING_KEY, ''), true);
        } catch (Throwable) {
            return [];
        }

        return is_array($stored) ? array_filter($stored, 'is_array') : [];
    }

    /**
     * @return array{shops: int, shop_refs: list<string>, orders_seen: int, gaps_queued: int, ingested: int, skipped: int, ignored: int, ingest_tried: int, deferred: int, errors: list<string>, found: list<array<string, string>>}
     */
    public static function emptySummary(): array
    {
        return [
            'shops' => 0,
            'shop_refs' => [],
            'orders_seen' => 0,
            'gaps_queued' => 0,
            'ingested' => 0,
            'skipped' => 0,
            'ignored' => 0,
            'ingest_tried' => 0,
            'deferred' => 0,
            'errors' => [],
            'found' => [],
        ];
    }

    /**
     * One run brings in at most `max_ingest_per_run` orders per marketplace, so a first run that finds a
     * long list cannot keep the cron pass busy for an hour. The rest stay listed on the Missed push page
     * and are taken by the next run.
     *
     * @param  array<string, mixed>  $summary
     */
    public static function takeIngestSlot(array &$summary): bool
    {
        $max = max(1, (int) config('marketplace.missed_push_reconcile.max_ingest_per_run', 200));

        if ((int) ($summary['ingest_tried'] ?? 0) >= $max) {
            $summary['deferred'] = (int) ($summary['deferred'] ?? 0) + 1;

            return false;
        }

        $summary['ingest_tried'] = (int) ($summary['ingest_tried'] ?? 0) + 1;

        return true;
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  array{shop_ref: string, order_ref: string, order_status: string, outcome: string}  $row
     */
    public static function rememberFound(array &$summary, array $row): void
    {
        if (count($summary['found']) < self::MAX_FOUND_ROWS) {
            $summary['found'][] = $row;
        }
    }
}
