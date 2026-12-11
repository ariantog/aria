<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceChannelOrderWarehouseRelocation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class OmnichannelPurgeWarehouseRelocationJsonCommand extends Command
{
    protected $signature = 'omnichannel:purge-warehouse-relocation-json
                            {--execute : Persist stripped logs (default dry-run)}
                            {--limit=200 : Max orders per run}
                            {--order= : Single order_ref}';

    protected $description = 'Strip before_json/after_json from warehouse_relocation_log entries (keeps relocation facts)';

    public function handle(MarketplaceChannelOrderWarehouseRelocation $relocation): int
    {
        if (! Schema::hasTable('marketplace_channel_orders')
            || ! Schema::hasColumn('marketplace_channel_orders', 'warehouse_relocation_log')) {
            $this->error('warehouse_relocation_log column missing.');

            return self::FAILURE;
        }

        $execute = (bool) $this->option('execute');
        $orderRef = $this->option('order');
        $limit = max(1, (int) $this->option('limit'));

        $query = MarketplaceChannelOrder::query()
            ->whereNotNull('warehouse_relocation_log')
            ->where('warehouse_relocation_log', '!=', 'null')
            ->where('warehouse_relocation_log', '!=', '[]');

        if (filled($orderRef)) {
            $query->where('order_ref', (string) $orderRef);
        } else {
            $query->limit($limit);
        }

        $scanned = 0;
        $stripped = 0;

        foreach ($query->cursor() as $order) {
            $scanned++;
            /** @var list<array<string, mixed>>|null $log */
            $log = is_array($order->warehouse_relocation_log) ? $order->warehouse_relocation_log : [];
            if ($log === [] || ! $relocation->logContainsProofJson($log)) {
                continue;
            }

            $stripped++;
            $strippedLog = $relocation->stripProofJsonFromLog($log);

            if ($execute) {
                $order->warehouse_relocation_log = $strippedLog;
                $order->save();
            }
        }

        $mode = $execute ? 'EXECUTE' : 'DRY-RUN';
        $this->info("{$mode}: scanned {$scanned} order(s); would strip proof JSON on {$stripped}.");
        if (! $execute && $stripped > 0) {
            $this->line('Re-run with --execute to persist.');
        }

        return self::SUCCESS;
    }
}
