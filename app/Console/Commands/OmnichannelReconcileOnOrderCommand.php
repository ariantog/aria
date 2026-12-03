<?php

namespace App\Console\Commands;

use App\Services\Marketplace\OmnichannelOnOrderJubelioAuditService;
use App\Services\Marketplace\OmnichannelOnOrderReconcileService;
use Illuminate\Console\Command;

/**
 * TEMPORARY maintainer tool — remove after on_order drift from pilot cutover is cleared.
 */
class OmnichannelReconcileOnOrderCommand extends Command
{
    protected $signature = 'omnichannel:reconcile-on-order
                            {--execute : Write warehouse_item.on_order (alias: --apply)}
                            {--apply : Same as --execute}
                            {--force : Allow decreasing or zeroing on_order toward the ledger (default: increases only)}
                            {--warehouse-id= : Limit to one physical Aria warehouse id}
                            {--item-id= : Limit to one item id}
                            {--limit= : Max drift rows to process}
                            {--json : Machine-readable output}';

    protected $description = '[TEMPORARY] Set warehouse_item.on_order to active Σ marketplace_on_order_reservations per gudang+SKU. Dry-run by default. --execute writes on_order only (never quantity). --force required for decreases.';

    public function handle(OmnichannelOnOrderReconcileService $reconcile): int
    {
        if (! $reconcile->ready()) {
            $this->error('warehouse_item.on_order or marketplace_on_order_reservations table missing.');

            return self::FAILURE;
        }

        $warehouseId = $this->parsePositiveInt($this->option('warehouse-id'));
        $itemId = $this->parsePositiveInt($this->option('item-id'));
        $limit = $this->parsePositiveInt($this->option('limit'));
        $execute = (bool) $this->option('execute') || (bool) $this->option('apply');
        $force = (bool) $this->option('force');

        $rows = $reconcile->buildDriftRows($warehouseId, $itemId, $limit);

        $forceSkipped = $rows->filter(fn ($row) => $row->requires_force)->count();

        if ($this->option('json')) {
            $payload = [
                'dry_run' => ! $execute,
                'force' => $force,
                'drift_rows' => $rows->values()->all(),
                'rows_requiring_force' => $forceSkipped,
            ];
            if ($execute && $rows->isNotEmpty()) {
                $payload['applied'] = $reconcile->applyRows($rows, $force);
            }
            $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->line('[TEMPORARY] omnichannel:reconcile-on-order — align Aria on_order with active reservation ledger.');
        $this->line($execute
            ? 'Mode: EXECUTE (writes on_order only).'
            : 'Mode: dry-run (pass --execute to write).');
        if (! $force) {
            $this->line('Without --force: increases only; '.$forceSkipped.' row(s) need --force to decrease.');
        }

        if ($rows->isEmpty()) {
            $this->info('No drift rows — warehouse_item.on_order matches active reservation sums (physical gudang).');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            '%d drift row(s) (target = Σ reservasi − stale posted − cancelled).',
            $rows->count(),
        ));

        $tableRows = [];
        foreach ($rows as $row) {
            $staleNote = $row->stale_reservation_qty > OmnichannelOnOrderJubelioAuditService::QTY_EPSILON
                ? $this->fmt($row->stale_reservation_qty)
                : '—';
            $cancelNote = $row->cancelled_reservation_qty > OmnichannelOnOrderJubelioAuditService::QTY_EPSILON
                ? $this->fmt($row->cancelled_reservation_qty)
                : '—';
            $tableRows[] = [
                $row->item_code,
                '#'.$row->warehouse_id,
                $this->fmt($row->current_on_order),
                $this->fmt($row->target_on_order),
                $this->fmt($row->delta),
                $row->requires_force ? 'yes' : '—',
                $staleNote,
                $cancelNote,
            ];
        }

        $this->table(
            ['SKU', 'Gudang', 'Current', 'Target', 'Δ', 'Needs --force', 'Stale excl.', 'Cancel excl.'],
            $tableRows,
        );

        if (! $execute) {
            $this->warn('Dry-run — no database writes. Re-run with --execute after reviewing.');

            return self::SUCCESS;
        }

        $stats = $reconcile->applyRows($rows, $force);
        $this->info(sprintf(
            'Applied: %d updated, %d created. Skipped (needs --force): %d. Skipped (non-physical gudang): %d.',
            $stats['updated'],
            $stats['created'],
            $stats['skipped_requires_force'],
            $stats['skipped_non_physical'],
        ));
        $this->line('Audit again: php artisan omnichannel:audit-on-order-vs-jubelio');

        return self::SUCCESS;
    }

    private function parsePositiveInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $int = (int) $value;

        return $int > 0 ? $int : null;
    }

    private function fmt(float $n): string
    {
        if (abs($n - round($n)) < OmnichannelOnOrderJubelioAuditService::QTY_EPSILON) {
            return (string) (int) round($n);
        }

        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }
}