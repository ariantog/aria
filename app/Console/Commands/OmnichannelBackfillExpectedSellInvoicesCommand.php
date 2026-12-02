<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceSellPostGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class OmnichannelBackfillExpectedSellInvoicesCommand extends Command
{
    protected $signature = 'omnichannel:backfill-expected-sell-invoices {--chunk=500 : Rows per batch}';

    protected $description = 'Backfill marketplace_channel_orders.expected_sell_invoice from native invoice resolver';

    public function handle(MarketplaceSellPostGuard $sellPostGuard): int
    {
        if (! Schema::hasTable('marketplace_channel_orders')
            || ! Schema::hasColumn('marketplace_channel_orders', 'expected_sell_invoice')) {
            $this->warn('Kolom expected_sell_invoice belum ada — jalankan migrasi terlebih dahulu.');

            return self::FAILURE;
        }

        $chunk = max(1, (int) $this->option('chunk'));
        $updated = 0;

        MarketplaceChannelOrder::query()
            ->orderBy('id')
            ->chunkById($chunk, function ($orders) use ($sellPostGuard, &$updated): void {
                foreach ($orders as $order) {
                    $invoice = $sellPostGuard->resolveNativeInvoice($order);
                    $next = $invoice !== '' ? $invoice : null;

                    if ($order->expected_sell_invoice === $next) {
                        continue;
                    }

                    MarketplaceChannelOrder::query()
                        ->whereKey($order->id)
                        ->update(['expected_sell_invoice' => $next]);

                    $updated++;
                }
            });

        $this->info("Backfill selesai — {$updated} baris diperbarui.");

        return self::SUCCESS;
    }
}