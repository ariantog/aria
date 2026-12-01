<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceChannelOrderDetailEnricher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class BackfillOmnichannelShippingAgentCommand extends Command
{
    protected $signature = 'omnichannel:backfill-shipping-agent
                            {--limit=50 : Max rows to enrich}
                            {--order= : Single order_ref}';

    protected $description = 'Re-run detail enrich for channel orders missing shipping_agent (mapped shop_ref required)';

    public function handle(MarketplaceChannelOrderDetailEnricher $enricher): int
    {
        if (! Schema::hasTable('marketplace_channel_orders')
            || ! Schema::hasColumn('marketplace_channel_orders', 'shipping_agent')) {
            $this->error('shipping_agent column missing — run migration 2026_12_01_120000_add_shipping_agent_to_marketplace_channel_orders');

            return self::FAILURE;
        }

        $orderRef = $this->option('order');
        if (filled($orderRef)) {
            $order = MarketplaceChannelOrder::query()
                ->where('order_ref', (string) $orderRef)
                ->first();
            if ($order === null) {
                $this->warn('Order not found.');

                return self::FAILURE;
            }
            $enricher->enrichOrder($order);
            $this->info('Enriched '.$orderRef.' → '.($order->fresh()->shipping_agent ?? '(still empty)'));

            return self::SUCCESS;
        }

        $limit = max(1, (int) $this->option('limit'));
        $rows = MarketplaceChannelOrder::query()
            ->whereNull('shipping_agent')
            ->whereNotNull('shop_ref')
            ->where('shop_ref', '!=', '')
            ->orderByDesc('last_event_at')
            ->limit($limit)
            ->get();

        $filled = 0;
        foreach ($rows as $order) {
            $enricher->enrichOrder($order);
            if (filled($order->fresh()->shipping_agent)) {
                $filled++;
            }
        }

        $this->info("Processed {$rows->count()} row(s); shipping_agent set on {$filled}.");

        return self::SUCCESS;
    }
}