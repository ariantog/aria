<?php

namespace App\Console\Commands;

use App\Services\Marketplace\OmnichannelPostSellStatsChannelRecount;
use App\Services\Marketplace\OmnichannelPostSellStatsStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OmnichannelRefreshPostSellStatsCommand extends Command
{
    protected $signature = 'omnichannel:refresh-post-sell-stats|omnichannel:reconcile-post-sell-stats';

    protected $description = 'Rebuild omnichannel_post_sell_stats snapshot from marketplace_channel_orders (reconcile drift).';

    public function handle(
        OmnichannelPostSellStatsStore $store,
        OmnichannelPostSellStatsChannelRecount $channelRecount,
    ): int {
        if (! Schema::hasTable('omnichannel_post_sell_stats')
            || ! Schema::hasTable('marketplace_channel_orders')) {
            $this->warn('Tabel snapshot atau marketplace_channel_orders belum ada.');

            return self::SUCCESS;
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            try {
                DB::statement('SET SESSION max_statement_time = 0');
            } catch (\Throwable) {
                // Server may not support max_statement_time — continue without session override.
            }
        }

        if ($channelRecount->useDenormalizedFlags()) {
            $this->info('Recounting post-sell KPIs (flag-based aggregate, per channel)…');
        } elseif ($channelRecount->canUseChannelRecount()) {
            $this->info('Recounting post-sell KPIs (expected_sell_invoice lists — jalankan omnichannel:backfill-post-sell-flags untuk jalur cepat)…');
        } else {
            $this->info('Recounting post-sell KPIs (legacy scan)…');
        }

        $row = $store->rebuildFull(function (string $phase): void {
            if (str_contains($phase, ':')) {
                [$bucket, $channel] = explode(':', $phase, 2);
                $bucketLabel = match ($bucket) {
                    'posted' => 'posted',
                    'eligible_to_post' => 'eligible',
                    'errors' => 'errors',
                    default => $bucket,
                };
                $this->line("  → {$channel}: counting {$bucketLabel}…");

                return;
            }

            $messages = [
                'indexing' => 'Loading sell-invoice indexes (transactions)…',
                'posted' => 'Counting posted (per channel)…',
                'eligible_to_post' => 'Counting eligible to post (per channel)…',
                'errors' => 'Counting post errors (per channel)…',
            ];
            $this->line($messages[$phase] ?? "Counting {$phase}…");
        });
        $this->info(sprintf(
            'Post-sell stats refreshed at %s — posted=%d eligible=%d errors=%d',
            $row->updated_at?->toDateTimeString() ?? 'n/a',
            (int) $row->posted,
            (int) $row->eligible_to_post,
            (int) $row->errors,
        ));

        return self::SUCCESS;
    }
}