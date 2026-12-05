<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceChannelOrderDetailEnricher;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelShopeeAwbStaleHeal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class OmnichannelHealShopeeAwbStaleCommand extends Command
{
    protected $signature = 'omnichannel:heal-shopee-awb-stale
                            {--order-ref= : Satu order_ref / order_sn Shopee}
                            {--limit=50 : Maks baris backlog tanpa --order-ref}
                            {--probe-only : Hanya get_shipping_document_result (tanpa detail enrich)}';

    protected $description = 'Sembuhkan Menunggu label Shopee bila get_shipping_document_result sudah READY';

    public function handle(
        OmnichannelShopeeAwbStaleHeal $heal,
        MarketplaceChannelOrderDetailEnricher $detailEnricher,
    ): int {
        if (! Schema::hasTable('marketplace_channel_orders')
            || ! Schema::hasColumn('marketplace_channel_orders', 'awb_document_ready_at')) {
            $this->warn('Kolom AWB belum ada.');

            return self::FAILURE;
        }

        $orderRef = trim((string) $this->option('order-ref'));
        $limit = max(1, (int) $this->option('limit'));
        $probeOnly = (bool) $this->option('probe-only');

        $query = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->whereNotNull('awb_document_requested_at')
            ->whereNull('awb_document_ready_at')
            ->orderByDesc('last_event_at');

        if ($orderRef !== '') {
            $query->where('order_ref', $orderRef);
        } else {
            $query->limit($limit);
        }

        $healed = 0;
        $scanned = 0;

        $query->chunkById(25, function ($orders) use ($heal, $detailEnricher, $probeOnly, &$healed, &$scanned): void {
            foreach ($orders as $order) {
                $scanned++;
                if (! $probeOnly
                    && $detailEnricher->shouldAttemptEnrichment(MarketplaceWebhookRecorder::CHANNEL_SHOPEE)) {
                    $detailEnricher->enrichOrder($order, forceRefresh: true);
                    $order->refresh();
                }

                if ($heal->attemptHeal($order)) {
                    $healed++;
                    $this->line("Healed {$order->order_ref}");
                }
            }
        });

        $this->info("Selesai — dipindai: {$scanned}, disembuhkan: {$healed}");

        return self::SUCCESS;
    }
}