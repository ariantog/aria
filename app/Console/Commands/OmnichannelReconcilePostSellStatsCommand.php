<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Prod alias for {@see OmnichannelRefreshPostSellStatsCommand}.
 */
class OmnichannelReconcilePostSellStatsCommand extends Command
{
    protected $signature = 'omnichannel:reconcile-post-sell-stats';

    protected $description = 'Alias of omnichannel:refresh-post-sell-stats (full post-sell KPI snapshot reconcile).';

    public function handle(): int
    {
        return $this->call('omnichannel:refresh-post-sell-stats');
    }
}