<?php

namespace App\Console\Commands;

use App\Jobs\EnrichMarketplaceChannelOrderJob;
use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceChannelOrderDataCompleteness;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelOrdersPageRefreshService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class OmnichannelEnrichChannelOrdersCommand extends Command
{
    protected $signature = 'omnichannel:enrich-channel-orders
                            {--channel= : shopee|tiktok — default both}
                            {--limit=60 : Max incomplete rows per run (serial Shopee/TikTok API; see Cron Manager description for rate limits)}
                            {--order-ref= : Single order_ref}
                            {--dispatch : Queue EnrichMarketplaceChannelOrderJob per row instead of inline API}
                            {--sync : Run enrich inline in this process (default when --dispatch omitted)}';

    protected $description = 'Fetch marketplace order detail for incomplete Shopee/TikTok channel orders (same APIs as shadow refresh / manual Refresh data).';

    public function handle(
        MarketplaceChannelOrderDataCompleteness $completeness,
        OmnichannelOrdersPageRefreshService $pageRefresh,
    ): int {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            $this->error('marketplace_channel_orders missing.');

            return self::FAILURE;
        }

        $limit = max(1, (int) $this->option('limit'));
        $orderRef = $this->option('order-ref');
        $orderRef = is_string($orderRef) && trim($orderRef) !== '' ? trim($orderRef) : null;
        if ($orderRef !== null) {
            $limit = 1;
        }

        $channel = $this->option('channel');
        $channel = is_string($channel) && trim($channel) !== '' ? strtolower(trim($channel)) : null;

        $query = MarketplaceChannelOrder::query()
            ->when($channel !== null, fn ($q) => $q->where('channel', $channel))
            ->when($channel === null, fn ($q) => $q->whereIn('channel', [
                MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
                MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            ]))
            ->when($orderRef !== null, fn ($q) => $q->where('order_ref', $orderRef));

        if ($orderRef === null) {
            $query = $completeness->incompleteOrdersQuery($query);
        }

        $candidates = $query
            ->orderByDesc('last_event_at')
            ->orderByDesc('id')
            ->limit($orderRef !== null ? 1 : $limit)
            ->get();

        $incomplete = $candidates->filter(fn (MarketplaceChannelOrder $order) => ! $completeness->isDataComplete($order))
            ->values();

        if ($incomplete->isEmpty()) {
            $this->info('No incomplete channel orders in scan window.');

            return self::SUCCESS;
        }

        $useQueue = (bool) $this->option('dispatch');
        $enriched = 0;
        $errors = 0;

        foreach ($incomplete as $order) {
            if ($useQueue) {
                EnrichMarketplaceChannelOrderJob::dispatch((string) $order->channel, (string) $order->order_ref);
                $enriched++;

                continue;
            }

            try {
                $pageRefresh->refreshOne($order);
                $enriched++;
            } catch (\Throwable $e) {
                $errors++;
                $this->warn(sprintf(
                    '%s / %s failed: %s',
                    $order->channel,
                    $order->order_ref,
                    mb_substr($e->getMessage(), 0, 120),
                ));
            }
        }

        $this->table(
            ['Metric', 'Value'],
            [
                ['scanned', $candidates->count()],
                ['incomplete_selected', $incomplete->count()],
                ['enriched_or_queued', $enriched],
                ['errors', $errors],
                ['mode', $useQueue ? 'queue' : 'inline'],
            ],
        );

        return $errors > 0 && $enriched === 0 ? self::FAILURE : self::SUCCESS;
    }
}