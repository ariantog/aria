<?php

namespace App\Console\Commands;

use App\Services\Marketplace\MarketplacePaidOrderRecheck;
use App\Services\Marketplace\MarketplaceUnpaidOrderRecheck;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelBuyerCancelMarketplaceReconcile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class ReconcileOmnichannelBuyerCancelCommand extends Command
{
    protected $signature = 'app:reconcile-omnichannel-buyer-cancel
                            {--channel= : shopee atau tiktok}
                            {--order-ref= : Satu order_ref}
                            {--limit=40 : Maks kandidat tanpa --order-ref}
                            {--skip-unpaid : Lewati cek ulang order Belum Dibayar yang lama tanpa kabar}
                            {--skip-paid : Lewati cek ulang order sudah dibayar yang lama menunggu kirim tanpa kabar}';

    protected $description = 'Sinkronkan Request Batal ke status Dibatalkan bila marketplace sudah terminal cancelled; cek ulang order Belum Dibayar dan order menunggu kirim yang lama tanpa kabar';

    public function handle(
        OmnichannelBuyerCancelMarketplaceReconcile $reconcile,
        MarketplaceUnpaidOrderRecheck $unpaidRecheck,
        MarketplacePaidOrderRecheck $paidRecheck,
    ): int {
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

        $scanned = 0;
        $reconciled = 0;

        // Newest first, up to --limit. Not chunkById: with this sort it skips rows after the first chunk.
        foreach ($reconcile->candidateOrdersQuery()->limit($limit)->get() as $order) {
            $scanned++;
            if ($reconcile->reconcileOrder($order)) {
                $reconciled++;
                $this->line("Reconciled {$order->channel} / {$order->order_ref}");

                continue;
            }

            $status = (string) ($order->fresh()?->order_status ?? $order->order_status);
            $this->line("Belum batal {$order->channel} / {$order->order_ref} — status {$status}");
        }

        $this->info("Selesai — dipindai: {$scanned}, disinkronkan terminal cancel: {$reconciled}");

        if (! $this->option('skip-unpaid')) {
            // Unpaid orders hold stock: one that went quiet is read again, so a missed push cannot keep its units.
            $unpaid = $unpaidRecheck->recheck($limit);
            foreach ($unpaid['lines'] as $line) {
                $this->line('Belum dibayar '.$line);
            }
            $this->info(sprintf(
                'Belum dibayar tanpa kabar > %d jam — dicek: %d, batal (stok kembali): %d, sudah dibayar: %d, masih belum dibayar: %d',
                $unpaidRecheck->afterHours(),
                $unpaid['checked'],
                $unpaid['cancelled'],
                $unpaid['paid'],
                $unpaid['still_unpaid'],
            ));
        }

        if (! $this->option('skip-paid')) {
            // A paid order that waits to ship hears about a cancel or a pickup only through a push. One that
            // went quiet is read again, so a lost push cannot keep its units reserved.
            $paid = $paidRecheck->recheck($limit);
            foreach ($paid['lines'] as $line) {
                $this->line('Menunggu kirim '.$line);
            }
            $this->info(sprintf(
                'Menunggu kirim tanpa kabar > %d jam — dicek: %d, batal (stok kembali): %d, status disamakan: %d, masih menunggu: %d',
                $paidRecheck->afterHours(),
                $paid['checked'],
                $paid['cancelled'],
                $paid['moved'],
                $paid['unchanged'],
            ));
        }

        return self::SUCCESS;
    }
}
