<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceChannelOrderDetailEnricher;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class OmnichannelSyncChannelOrderStatusCommand extends Command
{
    protected $signature = 'omnichannel:sync-channel-order-status
                            {--channel= : Channel: shopee atau tiktok}
                            {--order-ref= : order_ref / order_sn marketplace}';

    protected $description = 'Refresh get_order_detail dan persist order_status (tanpa AWB heal)';

    public function handle(MarketplaceChannelOrderDetailEnricher $detailEnricher): int
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            $this->warn('Tabel marketplace_channel_orders belum ada.');

            return self::FAILURE;
        }

        $channel = strtolower(trim((string) $this->option('channel')));
        $orderRef = trim((string) $this->option('order-ref'));

        if ($orderRef === '') {
            $this->warn('Wajib --order-ref=…');

            return self::FAILURE;
        }

        if (! in_array($channel, [
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        ], true)) {
            $this->warn('Wajib --channel=shopee atau --channel=tiktok');

            return self::FAILURE;
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            $this->warn("Order tidak ditemukan: {$channel} / {$orderRef}");

            return self::FAILURE;
        }

        if (! $detailEnricher->shouldAttemptEnrichment($channel)) {
            $this->warn('Channel tidak mendukung detail enrich.');

            return self::FAILURE;
        }

        $statusBefore = strtoupper(trim((string) ($order->order_status ?? '')));

        $detailEnricher->enrichOrder($order, forceRefresh: true);
        $order->refresh();

        $statusAfter = strtoupper(trim((string) ($order->order_status ?? '')));
        $changed = $statusAfter !== '' && $statusAfter !== $statusBefore;

        if ($changed) {
            $this->info("Status disinkronkan {$orderRef}: {$statusBefore} → {$statusAfter}");
        } else {
            $this->line("Tidak ada perubahan status untuk {$orderRef} (saat ini: ".($statusAfter !== '' ? $statusAfter : '—').').');
        }

        return self::SUCCESS;
    }
}