<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceChannelOrderPostSellFlags;
use Illuminate\Console\Command;
class OmnichannelBackfillPostSellFlagsCommand extends Command
{
    protected $signature = 'omnichannel:backfill-post-sell-flags {--chunk=500 : Rows per batch}';

    protected $description = 'Backfill post-sell / ops denormalized flags on marketplace_channel_orders';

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
                    $patch = [
                        'post_sell_shipped' => $next['post_sell_shipped'],
                        'has_sell_invoice' => $next['has_sell_invoice'],
                    ];
                    if ($flags->opsBucketColumnReady()) {
                        $patch['ops_bucket_code'] = $next['ops_bucket_code'] ?? null;
                    }
                    if ($flags->kpiColumnsReady()) {
                        $patch['native_marketplace_posted'] = $next['native_marketplace_posted'] ?? false;
                        $patch['post_sell_kpi_eligible'] = $next['post_sell_kpi_eligible'] ?? false;
                        $patch['post_sell_kpi_error'] = $next['post_sell_kpi_error'] ?? false;
                    }

                    $dirty = false;
                    foreach ($patch as $column => $value) {
                        $current = $order->getAttribute($column);
                        if ((string) $current !== (string) $value) {
                            $dirty = true;
                            break;
                        }
                    }

                    if (! $dirty) {
                        continue;
                    }

                    MarketplaceChannelOrder::query()->whereKey($order->id)->update($patch);
                    $updated++;
                }
            });

        $this->info("Backfill selesai — {$updated} baris diperbarui (denormalized omnichannel flags).");

        return self::SUCCESS;
    }
}