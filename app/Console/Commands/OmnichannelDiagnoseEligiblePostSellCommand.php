<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class OmnichannelDiagnoseEligiblePostSellCommand extends Command
{
    protected $signature = 'omnichannel:diagnose-eligible-post-sell
                            {--json : Output rows and summary as JSON}
                            {--channel= : Filter one channel (shopee, tiktok)}
                            {--limit= : Max eligible rows to scan (default: all)}';

    protected $description = 'Dry-run every post_sell_kpi_eligible order through native post gates; summarize skip reasons.';

    public function handle(
        OmnichannelPostSellEligibility $eligibility,
        OmnichannelShippedOrderPoster $poster,
    ): int {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            $this->error('marketplace_channel_orders table missing.');

            return self::FAILURE;
        }

        if (! Schema::hasColumn('marketplace_channel_orders', 'post_sell_kpi_eligible')) {
            $this->error('KPI flag columns missing — run migrations and omnichannel:backfill-post-sell-flags.');

            return self::FAILURE;
        }

        $query = MarketplaceChannelOrder::query()
            ->whereIn('channel', $eligibility->allowedChannels())
            ->where('post_sell_kpi_eligible', true)
            ->orderByDesc('last_event_at')
            ->orderBy('id');

        $channel = strtolower(trim((string) $this->option('channel')));
        if ($channel !== '') {
            $query->where('channel', $channel);
        }

        $limit = $this->option('limit');
        if ($limit !== null && $limit !== '' && (int) $limit > 0) {
            $query->limit((int) $limit);
        }

        $orders = $query->get();
        $rows = [];
        $summary = [];

        foreach ($orders as $order) {
            /** @var MarketplaceChannelOrder $order */
            $reason = $poster->diagnosePrimarySkipReason($order);
            $summary[$reason] = ($summary[$reason] ?? 0) + 1;

            $invoice = trim((string) ($order->expected_sell_invoice ?? ''));
            if ($invoice === '') {
                $invoice = $eligibility->resolveInvoice($order);
            }

            $rows[] = [
                'channel' => (string) $order->channel,
                'order_ref' => (string) $order->order_ref,
                'invoice' => $invoice !== '' ? $invoice : '—',
                'reason' => $reason,
            ];
        }

        if ($this->option('json')) {
            $this->line(json_encode([
                'scanned' => count($rows),
                'summary_by_reason' => $summary,
                'rows' => $rows,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Scanned %d row(s) with post_sell_kpi_eligible=true (post_sells_enabled=%s).',
            count($rows),
            $eligibility->masterEnabled() ? 'true' : 'false',
        ));

        if ($rows === []) {
            $this->line('No eligible-flag rows in scope.');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->line('Summary by reason:');
        arsort($summary);
        foreach ($summary as $reason => $count) {
            $this->line(sprintf('  %d × %s', $count, $reason));
        }

        $this->newLine();
        $this->table(['channel', 'order_ref', 'invoice', 'reason'], $rows);

        return self::SUCCESS;
    }
}