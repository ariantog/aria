<?php

namespace App\Console\Commands;

use App\Services\Marketplace\MarketplaceOnOrderLedgerSync;
use App\Services\Marketplace\OmnichannelOnOrderReconcileService;
use Illuminate\Console\Command;

class OmnichannelSyncOnOrderFromLedgerCommand extends Command
{
    protected $signature = 'omnichannel:sync-on-order-from-ledger
        {--warehouse-id= : Limit to one physical gudang}
        {--item-id= : Limit to one SKU}
        {--execute : Apply sync (default is dry-run preview only)}';

    protected $description = 'Set warehouse_item.on_order from active marketplace_on_order_reservations ledger (ledger-authoritative sync).';

    public function handle(
        MarketplaceOnOrderLedgerSync $ledgerSync,
        OmnichannelOnOrderReconcileService $reconcile,
    ): int {
        if (! $ledgerSync->ready()) {
            $this->error('warehouse_item.on_order or marketplace_on_order_reservations is not available.');

            return self::FAILURE;
        }

        $warehouseId = $this->option('warehouse-id') !== null
            ? (int) $this->option('warehouse-id')
            : null;
        $itemId = $this->option('item-id') !== null
            ? (int) $this->option('item-id')
            : null;

        $driftBefore = $reconcile->buildDriftRows($warehouseId, $itemId, null);
        $this->line(sprintf(
            'Drift rows before sync: %d',
            $driftBefore->count(),
        ));

        if (! $this->option('execute')) {
            $this->warn('Dry run — pass --execute to assign on_order from active ledger.');
            if ($driftBefore->isNotEmpty()) {
                $this->table(
                    ['warehouse_id', 'item_id', 'item_code', 'current', 'target', 'delta'],
                    $driftBefore->take(25)->map(fn ($row) => [
                        $row->warehouse_id,
                        $row->item_id,
                        $row->item_code,
                        $row->current_on_order,
                        $row->target_on_order,
                        $row->delta,
                    ])->all(),
                );
                if ($driftBefore->count() > 25) {
                    $this->line('… '.($driftBefore->count() - 25).' more rows');
                }
            }

            return self::SUCCESS;
        }

        $stats = $ledgerSync->syncScope($warehouseId, $itemId);
        $this->info(sprintf(
            'Drift pairs: %d · synced: %d (skipped non-physical: %d)',
            $stats['drift_pairs'] ?? 0,
            $stats['synced'],
            $stats['skipped_non_physical'],
        ));

        $driftAfter = $reconcile->buildDriftRows($warehouseId, $itemId, null);
        $this->line(sprintf('Drift rows after sync: %d', $driftAfter->count()));

        return $driftAfter->isEmpty() ? self::SUCCESS : self::FAILURE;
    }
}