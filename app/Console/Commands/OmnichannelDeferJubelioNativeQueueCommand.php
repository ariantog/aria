<?php

namespace App\Console\Commands;

use App\Services\Marketplace\MarketplaceSellPostGuard;
use Illuminate\Console\Command;

class OmnichannelDeferJubelioNativeQueueCommand extends Command
{
    protected $signature = 'omnichannel:defer-jubelio-native-queue
                            {--limit= : Max Jubelio-blocked native invoices per run (default config jubelio_defer_scan_limit)}
                            {--invoice= : Defer/finish only this marketplace invoice (e.g. SP-ORD123)}';

    protected $description = 'Defer Jubelio-blocked native marketplace invoices (pending jubelioorders SELL only; no Jubelio API).';

    public function handle(MarketplaceSellPostGuard $sellPostGuard): int
    {
        $limitOption = $this->option('limit');
        $limit = is_numeric($limitOption)
            ? max(1, (int) $limitOption)
            : max(1, (int) config('marketplace.post_sell.jubelio_defer_scan_limit', 200));
        $invoice = $this->option('invoice');
        $onlyInvoice = is_string($invoice) && trim($invoice) !== '' ? trim($invoice) : null;

        $updated = $sellPostGuard->reconcilePendingJubelioNativeMarketplaceDefers($limit, $onlyInvoice);

        if ($onlyInvoice !== null) {
            $this->info("Updated {$updated} Jubelio queue row(s) for invoice {$onlyInvoice}.");
        } else {
            $this->info("Updated {$updated} Jubelio-blocked native invoice(s) (cap {$limit}).");
        }

        return self::SUCCESS;
    }
}