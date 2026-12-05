<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelTikTokAwbStaleHeal;
use App\Services\Marketplace\MarketplaceChannelOrderDetailEnricher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class OmnichannelHealTikTokAwbStaleCommand extends Command
{
    protected $signature = 'omnichannel:heal-tiktok-awb-stale
                            {--order-ref= : Satu order_ref TikTok}
                            {--limit=100 : Maks baris backlog saat tanpa --order-ref}
                            {--enrich : Panggil get_order_detail per baris (API; lambat pada backlog besar)}';

    protected $description = 'Sembuhkan Menunggu label + resi pada TikTok AWAITING_COLLECTION (tanpa awb_document_ready_at)';

    public function handle(
        OmnichannelTikTokAwbStaleHeal $heal,
        MarketplaceChannelOrderDetailEnricher $detailEnricher,
    ): int {
        if (! Schema::hasTable('marketplace_channel_orders')
            || ! Schema::hasColumn('marketplace_channel_orders', 'awb_document_ready_at')) {
            $this->warn('Kolom AWB belum ada — jalankan migrasi marketplace_channel_orders.');

            return self::FAILURE;
        }

        $orderRef = trim((string) $this->option('order-ref'));
        $limit = max(1, (int) $this->option('limit'));
        $useEnrich = (bool) $this->option('enrich');

        $query = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->whereNull('awb_document_ready_at')
            ->whereNotNull('awb_document_requested_at')
            ->whereNotNull('tracking_number')
            ->whereRaw('UPPER(TRIM(COALESCE(order_status, \'\'))) = ?', ['AWAITING_COLLECTION'])
            ->orderByDesc('last_event_at');

        if ($orderRef !== '') {
            $query->where('order_ref', $orderRef);
        } else {
            $query->limit($limit);
        }

        $healed = 0;
        $scanned = 0;

        $query->chunkById(50, function ($orders) use ($heal, $detailEnricher, $useEnrich, &$healed, &$scanned): void {
            foreach ($orders as $order) {
                $scanned++;
                if ($useEnrich && $detailEnricher->shouldAttemptEnrichment(MarketplaceWebhookRecorder::CHANNEL_TIKTOK)) {
                    $detailEnricher->enrichOrder($order, forceRefresh: true);
                    $order->refresh();
                }

                if ($heal->healOrder($order)) {
                    $healed++;
                    $this->line("Healed {$order->order_ref}");
                }
            }
        });

        $this->info("Selesai — dipindai: {$scanned}, disembuhkan: {$healed}");

        return self::SUCCESS;
    }
}