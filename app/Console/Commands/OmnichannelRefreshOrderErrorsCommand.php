<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus;
use App\Services\Marketplace\MarketplaceOrderErrorSweep;
use Illuminate\Console\Command;

class OmnichannelRefreshOrderErrorsCommand extends Command
{
    protected $signature = 'omnichannel:refresh-order-errors';

    protected $description = 'Check again which orders belong in the Error tab, and count them per reason. Never posts a SELL or moves stock. The post-shipped-orders cron does the same in small steps.';

    public function handle(MarketplaceOrderErrorSweep $sweep, MarketplaceChannelOrderOpsBucket $opsBucket): int
    {
        $stats = $sweep->all();
        $this->info("Dicek {$stats['checked']} order, {$stats['changed']} diperbarui.");

        $counts = MarketplaceChannelOrder::query()
            ->whereRaw($opsBucket->errorTabPredicateSql())
            ->selectRaw('error_status, COUNT(*) AS total')
            ->groupBy('error_status')
            ->orderByDesc('total')
            ->toBase()
            ->get();

        $this->line('Isi tab Error sekarang: '.$counts->sum('total').' order');
        if ($counts->isNotEmpty()) {
            $this->table(['Alasan', 'Order'], $counts->map(fn ($row): array => [
                MarketplaceChannelOrderWorkflowStatus::errorLabel($row->error_status) ?? $row->error_status,
                $row->total,
            ])->all());
        }

        return self::SUCCESS;
    }
}
