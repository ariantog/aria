<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceChannelOrderPostSellFlags;
use Illuminate\Console\Command;
class OmnichannelBackfillPostSellFlagsCommand extends Command
{
    protected $signature = 'omnichannel:backfill-post-sell-flags {--chunk=500 : Rows per batch}';

    protected $description = 'Backfill post_sell_shipped and has_sell_invoice on marketplace_channel_orders';

    public function handle(MarketplaceChannelOrderPostSellFlags $flags): int
    {
        if (! $flags->columnsReady()) {
            $this->warn('Kolom post_sell_shipped / has_sell_invoice belum ada — jalankan migrasi terlebih dahulu.');

            return self::FAILURE;
        }

        $chunk = max(1, (int) $this->option('chunk'));
        $updated = 0;

        MarketplaceChannelOrder::query()
            ->orderBy('id')
            ->chunkById($chunk, function ($orders) use ($flags, &$updated): void {
                foreach ($orders as $order) {
                    $next = $flags->computeForOrder($order);
                    $shipped = (bool) ($order->post_sell_shipped ?? false);
                    $hasInvoice = (bool) ($order->has_sell_invoice ?? false);

                    if ($shipped === $next['post_sell_shipped'] && $hasInvoice === $next['has_sell_invoice']) {
                        continue;
                    }

                    MarketplaceChannelOrder::query()
                        ->whereKey($order->id)
                        ->update([
                            'post_sell_shipped' => $next['post_sell_shipped'],
                            'has_sell_invoice' => $next['has_sell_invoice'],
                        ]);

                    $updated++;
                }
            });

        $this->info("Backfill selesai — {$updated} baris diperbarui (post_sell_shipped / has_sell_invoice).");

        return self::SUCCESS;
    }
}