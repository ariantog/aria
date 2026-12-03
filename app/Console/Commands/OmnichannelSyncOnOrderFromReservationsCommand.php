<?php

namespace App\Console\Commands;

use App\Models\WarehouseItem;
use App\Services\Marketplace\OmnichannelOnOrderJubelioAuditService;
use Illuminate\Console\Command;

class OmnichannelSyncOnOrderFromReservationsCommand extends Command
{
    protected $signature = 'omnichannel:sync-on-order-from-reservations
                            {--warehouse-id= : Scope to one Aria warehouse id (jubeliosyncs.warehouse_id)}
                            {--item-id= : Scope to one item id}
                            {--limit= : Max mismatch rows to process}
                            {--fix : Apply on_order deltas (default dry-run)}
                            {--json : Output rows as JSON}';

    protected $description = 'Align warehouse_item.on_order to SUM(marketplace_on_order_reservations) when they diverge (ledger source of truth).';

    public function handle(OmnichannelOnOrderJubelioAuditService $audit): int
    {
        $warehouseId = $this->parsePositiveInt($this->option('warehouse-id'));
        $itemId = $this->parsePositiveInt($this->option('item-id'));
        $limit = $this->parsePositiveInt($this->option('limit'));
        $fix = (bool) $this->option('fix');

        $rows = $audit->buildOnOrderLedgerMismatchRows($warehouseId, $itemId, $limit);

        if ($this->option('json')) {
            $this->line(json_encode([
                'dry_run' => ! $fix,
                'count' => $rows->count(),
                'rows' => $rows->all(),
            ], JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        if ($rows->isEmpty()) {
            $this->info('Tidak ada mismatch on_order vs ledger reservasi.');

            return self::SUCCESS;
        }

        $this->line($fix ? 'MODE: fix (apply deltas)' : 'MODE: dry-run (no writes)');
        $this->newLine();

        $fixed = 0;
        foreach ($rows as $row) {
            $delta = (float) $row->delta;
            if (abs($delta) <= OmnichannelOnOrderJubelioAuditService::QTY_EPSILON) {
                continue;
            }

            $this->line(sprintf(
                'WH %d (%s) item %s (#%d): on_order %.4f → ledger %.4f (Δ %+.4f)',
                (int) $row->warehouse_id,
                $row->warehouse_name,
                $row->item_code,
                (int) $row->item_id,
                (float) $row->aria_on_order,
                (float) $row->reservations_sum,
                $delta,
            ));

            if ($fix) {
                WarehouseItem::applyOnOrderDelta((int) $row->warehouse_id, (int) $row->item_id, $delta);
                $fixed++;
            }
        }

        if (! $fix) {
            $this->newLine();
            $this->comment('Dry-run selesai — ulang dengan --fix untuk menyesuaikan on_order.');
        } else {
            $this->newLine();
            $this->info("Diperbarui {$fixed} baris warehouse_item.on_order.");
        }

        return self::SUCCESS;
    }

    private function parsePositiveInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $n = (int) $value;

        return $n > 0 ? $n : null;
    }
}