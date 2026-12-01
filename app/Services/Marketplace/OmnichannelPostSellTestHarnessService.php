<?php

namespace App\Services\Marketplace;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Ops UI for Shopee native SELL cutover: bounded dry-run batches without SSH.
 */
class OmnichannelPostSellTestHarnessService
{
    public const CACHE_KEY = 'omnichannel.post_sell_harness.last_run';

    public const DEFAULT_LIMIT = 5;

    public const MAX_LIMIT = 10;

    public const MAX_ERROR_LINES = 8;

    public function __construct(
        private OmnichannelShippedOrderPoster $poster,
        private OmnichannelPostSellEligibility $eligibility,
    ) {}

    /**
     * @return array{
     *     stats: array{processed: int, posted: int, skipped: int, dry_run: int, errors: list<string>},
     *     errors_preview: list<string>,
     *     run_at: string,
     *     user_id: int,
     *     user_name: string,
     *     channel: string,
     *     forced_dry_run: true,
     *     limit: int,
     *     config: array{post_sells_enabled: bool, env_dry_run: bool, gate: string}
     * }|null
     */
    public function lastRun(): ?array
    {
        $payload = Cache::get(self::CACHE_KEY);

        return is_array($payload) ? $payload : null;
    }

    /**
     * Always dry-run; does not require OMNICHANNEL_POST_SELLS=true.
     *
     * @return array<string, mixed>
     */
    public function runShopeeDryRun(int $limit, User $user): array
    {
        $limit = max(1, min($limit, self::MAX_LIMIT));

        $stats = $this->poster->runBatch('shopee', $limit, true);
        $errorsPreview = array_slice($stats['errors'], 0, self::MAX_ERROR_LINES);

        $payload = [
            'stats' => $stats,
            'errors_preview' => $errorsPreview,
            'errors_truncated' => count($stats['errors']) > count($errorsPreview),
            'run_at' => now()->toIso8601String(),
            'user_id' => (int) $user->id,
            'user_name' => (string) ($user->name ?? $user->username ?? 'user '.$user->id),
            'channel' => 'shopee',
            'forced_dry_run' => true,
            'limit' => $limit,
            'config' => [
                'post_sells_enabled' => $this->eligibility->masterEnabled(),
                'env_dry_run' => $this->eligibility->configDryRun(),
                'gate' => $this->eligibility->gateMode(),
            ],
        ];

        Cache::put(self::CACHE_KEY, $payload, now()->addDays(14));

        return $payload;
    }

    public function summaryMessage(array $payload): string
    {
        $stats = $payload['stats'] ?? [];
        $processed = (int) ($stats['processed'] ?? 0);
        $dryRun = (int) ($stats['dry_run'] ?? 0);
        $skipped = (int) ($stats['skipped'] ?? 0);
        $posted = (int) ($stats['posted'] ?? 0);
        $errorCount = count($stats['errors'] ?? []);

        return sprintf(
            'Dry-run Shopee batch selesai: %d diproses, %d dry-run, %d dilewati, %d posted (harus 0), %d error.',
            $processed,
            $dryRun,
            $skipped,
            $posted,
            $errorCount,
        );
    }
}