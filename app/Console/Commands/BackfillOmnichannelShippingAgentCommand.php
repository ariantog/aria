<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceChannelOrderDetailEnricher;
use App\Services\Marketplace\MarketplaceChannelOrderWarehousePersist;
use App\Services\Marketplace\MarketplaceShippingAgentResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class BackfillOmnichannelShippingAgentCommand extends Command
{
    protected $signature = 'omnichannel:backfill-shipping-agent
                            {--limit=50 : Max rows to enrich}
                            {--order= : Single order_ref}
                            {--incomplete : Re-resolve rows with bare Reguler/JNE/JNT shipping_agent from shadow first}';

    protected $description = 'Re-run detail enrich for channel orders missing or incomplete shipping_agent (mapped shop_ref required)';

    public function handle(
        MarketplaceChannelOrderDetailEnricher $enricher,
        MarketplaceChannelOrderWarehousePersist $persist,
        MarketplaceShippingAgentResolver $resolver,
    ): int {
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
            $this->refreshShippingAgentForOrder($order, $enricher, $persist, $resolver);

            return self::SUCCESS;
        }

        $limit = max(1, (int) $this->option('limit'));
        $query = MarketplaceChannelOrder::query()
            ->whereNotNull('shop_ref')
            ->where('shop_ref', '!=', '')
            ->orderByDesc('last_event_at');

        if ($this->option('incomplete')) {
            $query->whereNotNull('shipping_agent')->where('shipping_agent', '!=', '');
        } else {
            $query->where(function ($q): void {
                $q->whereNull('shipping_agent')->orWhere('shipping_agent', '');
            });
        }

        $rows = $query->limit($limit)->get();
        $improved = 0;

        foreach ($rows as $order) {
            if ($this->option('incomplete') && ! $resolver->storedLabelLooksIncomplete((string) $order->shipping_agent)) {
                continue;
            }

            $before = trim((string) ($order->shipping_agent ?? ''));
            $this->refreshShippingAgentForOrder($order, $enricher, $persist, $resolver);
            $after = trim((string) ($order->fresh()->shipping_agent ?? ''));
            if ($after !== '' && $after !== $before) {
                $improved++;
            }
        }

        $this->info("Processed {$rows->count()} row(s); shipping_agent improved on {$improved}.");

        return self::SUCCESS;
    }

    private function refreshShippingAgentForOrder(
        MarketplaceChannelOrder $order,
        MarketplaceChannelOrderDetailEnricher $enricher,
        MarketplaceChannelOrderWarehousePersist $persist,
        MarketplaceShippingAgentResolver $resolver,
    ): void {
        $fromStored = $persist->resolveShippingAgentFromStoredPayload($order);
        if (filled($fromStored) && $resolver->shouldReplaceStoredAgent($order->shipping_agent, $fromStored)) {
            $order->shipping_agent = mb_substr($fromStored, 0, 64);
            $order->save();
            $this->line($order->order_ref.' ← shadow '.$order->shipping_agent);

            return;
        }

        $enricher->enrichOrder($order);
        $this->line($order->order_ref.' → '.($order->fresh()->shipping_agent ?? '(still empty)'));
    }
}