<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use App\Services\Marketplace\MarketplaceSellPostGuard;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelPostSellStatsStore;
use App\Services\Marketplace\OmnichannelSellPostOrderFilter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class OmnichannelDiagnosePostSellStatsCommand extends Command
{
    protected $signature = 'omnichannel:diagnose-post-sell-stats
                            {--sample=5 : Eligible-flag sample rows to print}';

    protected $description = 'Sample post-sell KPI eligible rows and reconcile dashboard snapshot vs flag counts.';

    public function handle(
        OmnichannelPostSellEligibility $eligibility,
        OmnichannelPostSellStatsStore $statsStore,
        OmnichannelSellPostOrderFilter $sellPostOrderFilter,
        MarketplaceSellPostGuard $sellPostGuard,
    ): int {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            $this->error('marketplace_channel_orders table missing.');

            return self::FAILURE;
        }

        $sampleSize = max(1, (int) $this->option('sample'));
        $dashboard = $statsStore->countsForDashboard();

        $this->info(sprintf(
            'Dashboard snapshot — posted=%d eligible=%d errors=%d stale=%s post_sells_enabled=%s',
            (int) $dashboard['posted'],
            (int) $dashboard['eligible_to_post'],
            (int) $dashboard['errors'],
            ! empty($dashboard['stats_stale']) ? 'yes' : 'no',
            $eligibility->masterEnabled() ? 'true' : 'false',
        ));

        if (! Schema::hasColumn('marketplace_channel_orders', 'post_sell_kpi_eligible')) {
            $this->warn('KPI flag columns missing — run migrations and omnichannel:backfill-post-sell-flags.');

            return self::SUCCESS;
        }

        $liveEligible = MarketplaceChannelOrder::query()
            ->whereIn('channel', $eligibility->allowedChannels())
            ->where('post_sell_kpi_eligible', true)
            ->count();

        $this->line("Live post_sell_kpi_eligible=true count: {$liveEligible}");

        $sampleQuery = MarketplaceChannelOrder::query()
            ->whereIn('channel', $eligibility->allowedChannels())
            ->where('post_sell_kpi_eligible', true)
            ->orderByDesc('last_event_at')
            ->limit($sampleSize);

        $rows = [];
        foreach ($sampleQuery->get() as $order) {
            /** @var MarketplaceChannelOrder $order */
            $invoice = trim((string) ($order->expected_sell_invoice ?? ''));
            $txnExists = $invoice !== '' && Transaction::query()
                ->where('type', Transaction::TYPE_SELL)
                ->where('invoice', $invoice)
                ->exists();

            $rows[] = [
                $order->channel,
                $order->order_ref,
                $invoice !== '' ? $invoice : '—',
                (bool) $order->has_sell_invoice ? 'yes' : 'no',
                $txnExists ? 'yes' : 'no',
                $sellPostGuard->jubelioQueueBlocksNative($invoice, $order->order_ref) ? 'yes' : 'no',
                $eligibility->masterEnabled() ? 'yes' : 'no',
                (int) ($order->aria_warehouse_id ?? 0),
            ];
        }

        if ($rows === []) {
            $this->line('No eligible-flag sample rows in rolling scope.');

            return self::SUCCESS;
        }

        $this->table(
            [
                'channel',
                'order_ref',
                'expected_invoice',
                'has_sell_invoice',
                'txn_exists',
                'jubelio_blocks',
                'post_sells_enabled',
                'aria_wh',
            ],
            $rows,
        );

        if ($sellPostOrderFilter->canUseFastEligibleListFilter()) {
            $this->line('List filter eligible count (KPI flags): '.$liveEligible);
        }

        return self::SUCCESS;
    }
}