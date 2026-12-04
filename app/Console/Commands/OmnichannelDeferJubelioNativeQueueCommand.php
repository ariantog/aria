<?php

namespace App\Console\Commands;

use App\Services\Marketplace\MarketplaceSellPostGuard;
use Illuminate\Console\Command;

class OmnichannelDeferJubelioNativeQueueCommand extends Command
{
    protected $signature = 'omnichannel:defer-jubelio-native-queue
                            {--limit=100 : Max pending Jubelio SELL rows to scan}
                            {--invoice= : Defer/finish only this marketplace invoice (e.g. SP-ORD123)}';

    protected $description = 'Defer pending jubelioorders SELL rows for native marketplace invoices (no Jubelio API).';

    public function handle(MarketplaceSellPostGuard $sellPostGuard): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $invoice = $this->option('invoice');
        $onlyInvoice = is_string($invoice) && trim($invoice) !== '' ? trim($invoice) : null;

        $updated = $sellPostGuard->reconcilePendingJubelioNativeMarketplaceDefers($limit, $onlyInvoice);

        if ($onlyInvoice !== null) {
            $this->info("Updated {$updated} Jubelio queue row(s) for invoice {$onlyInvoice}.");
        } else {
            $this->info("Updated {$updated} pending native-invoice Jubelio SELL row(s).");
        }

        return self::SUCCESS;
    }
}