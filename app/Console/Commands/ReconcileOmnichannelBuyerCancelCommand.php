<?php

namespace App\Console\Commands;

use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelBuyerCancelMarketplaceReconcile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class ReconcileOmnichannelBuyerCancelCommand extends Command
{
    protected $signature = 'app:reconcile-omnichannel-buyer-cancel
                            {--channel= : shopee atau tiktok}
                            {--order-ref= : Satu order_ref}
                            {--limit=40 : Maks kandidat tanpa --order-ref}';

    protected $description = 'Sinkronkan Request Batal ke status Dibatalkan bila marketplace sudah terminal cancelled';

    public function handle(OmnichannelBuyerCancelMarketplaceReconcile $reconcile): int
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            $this->warn('Tabel marketplace_channel_orders belum ada.');

            return self::FAILURE;
        }

        $orderRef = trim((string) $this->option('order-ref'));
        $channel = strtolower(trim((string) $this->option('channel')));
        $limit = max(1, (int) $this->option('limit'));

        if ($orderRef !== '') {
            if (! in_array($channel, [
                MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
                MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            ], true)) {
                $this->warn('Wajib --channel=shopee atau --channel=tiktok dengan --order-ref.');

                return self::FAILURE;
            }

            $order = $reconcile->candidateOrdersQuery()
                ->where('channel', $channel)
                ->where('order_ref', $orderRef)
                ->first();

            if ($order === null) {
                $order = \App\Models\MarketplaceChannelOrder::query()
                    ->where('channel', $channel)
                    ->where('order_ref', $orderRef)
                    ->first();
            }

            if ($order === null) {
                $this->warn("Order tidak ditemukan: {$channel} / {$orderRef}");

                return self::FAILURE;
            }

            $reconciled = $reconcile->reconcileOrder($order);
            $this->line($reconciled
                ? "Disinkronkan terminal cancel: {$orderRef}"
                : "Tidak ada perubahan terminal cancel untuk {$orderRef}.");

            return self::SUCCESS;
        }

        $query = $reconcile->candidateOrdersQuery()->limit($limit);

        $scanned = 0;
        $reconciled = 0;

        $query->chunkById(20, function ($orders) use ($reconcile, &$scanned, &$reconciled): void {
            foreach ($orders as $order) {
                $scanned++;
                if ($reconcile->reconcileOrder($order)) {
                    $reconciled++;
                    $this->line("Reconciled {$order->channel} / {$order->order_ref}");
                }
            }
        });

        $this->info("Selesai — dipindai: {$scanned}, disinkronkan terminal cancel: {$reconciled}");

        return self::SUCCESS;
    }
}