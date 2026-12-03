<?php

namespace App\Console\Commands;

use App\Services\Marketplace\OmnichannelOnOrderJubelioAuditService;
use App\Services\Marketplace\OmnichannelOnOrderReconcileDiagnostics;
use App\Services\Marketplace\OmnichannelOnOrderReconcileService;
use App\Services\Marketplace\OmnichannelOnOrderReservationBackfillService;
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
                            {--backfill-reservations : Create missing reservation rows from open channel orders (stored lines only unless --fetch-order-lines)}
                            {--fetch-order-lines : Allow live Get Order Detail when backfilling (TikTok/Shopee API)}
                            {--warehouse-id= : Limit to one physical Aria warehouse id}
                            {--item-id= : Limit to one item id}
                            {--limit= : Max drift rows or backfill orders to process}
                            {--json : Machine-readable output}';

    protected $description = '[TEMPORARY] Align warehouse_item.on_order with marketplace_on_order_reservations ledger. Reconcile does not invent qty from omnichannel orders alone — use --backfill-reservations first when ledger is empty. Dry-run by default.';

    public function handle(
        OmnichannelOnOrderReconcileService $reconcile,
        OmnichannelOnOrderReconcileDiagnostics $diagnostics,
        OmnichannelOnOrderReservationBackfillService $backfill,
    ): int {
        if (! $reconcile->ready()) {
            $this->error('warehouse_item.on_order or marketplace_on_order_reservations table missing.');

            return self::FAILURE;
        }

        $warehouseId = $this->parsePositiveInt($this->option('warehouse-id'));
        $itemId = $this->parsePositiveInt($this->option('item-id'));
        $limit = $this->parsePositiveInt($this->option('limit'));
        $execute = (bool) $this->option('execute') || (bool) $this->option('apply');
        $force = (bool) $this->option('force');
        $backfillReservations = (bool) $this->option('backfill-reservations');
        $fetchLines = (bool) $this->option('fetch-order-lines');

        $summary = $diagnostics->summarize($warehouseId);

        if ($backfillReservations) {
            if (! $backfill->enabled()) {
                $this->error('Backfill requires MARKETPLACE_ON_ORDER_ENABLED and marketplace tables.');

                return self::FAILURE;
            }

            $backfillStats = $backfill->backfill($warehouseId, $limit, $execute, $fetchLines);

            if ($this->option('json')) {
                $this->line(json_encode([
                    'backfill' => $backfillStats,
                    'diagnostics' => $summary,
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

                return self::SUCCESS;
            }

            $this->line('[TEMPORARY] Backfill reservation ledger from open channel orders (unpaid / awaiting shipment).');
            $this->renderDiagnostics($summary);
            $this->info(sprintf(
                'Backfill: scanned %d, eligible %d, with lines %d (%d lines), skipped existing res. %d, no lines %d%s.',
                $backfillStats['orders_scanned'],
                $backfillStats['orders_eligible'],
                $backfillStats['orders_with_lines'],
                $backfillStats['reservation_lines'],
                $backfillStats['skipped_has_reservations'],
                $backfillStats['skipped_no_lines'],
                $execute ? ' — APPLIED' : ' — dry-run (add --execute)',
            ));

            if (! $execute) {
                $this->warn('Re-run with --execute to write reservations + on_order via live webhook path, then run reconcile without --backfill-reservations.');
            }

            return self::SUCCESS;
        }

        $rows = $reconcile->buildDriftRows($warehouseId, $itemId, $limit);

        $forceSkipped = $rows->filter(fn ($row) => $row->requires_force)->count();

        if ($this->option('json')) {
            $payload = [
                'dry_run' => ! $execute,
                'force' => $force,
                'drift_rows' => $rows->values()->all(),
                'rows_requiring_force' => $forceSkipped,
                'diagnostics' => $summary,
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

        $this->renderDiagnostics($summary);

        if ($rows->isEmpty()) {
            if ((float) ($summary['reservation_qty_active_sum'] ?? 0) <= OmnichannelOnOrderJubelioAuditService::QTY_EPSILON
                && (int) ($summary['open_orders_without_reservation_rows'] ?? 0) > 0) {
                $this->warn(sprintf(
                    'Ledger has ~0 active reservations but %d open channel order(s) have no reservation rows — reconcile cannot invent on_order from orders alone.',
                    (int) $summary['open_orders_without_reservation_rows'],
                ));
                $this->line('Next: php artisan omnichannel:reconcile-on-order --backfill-reservations [--fetch-order-lines] --execute');
                $this->line('Then: php artisan omnichannel:reconcile-on-order --execute');
                $this->line('Ensure MARKETPLACE_ON_ORDER_ENABLED=true and queue workers for new webhooks.');
            } else {
                $this->info('No drift — warehouse_item.on_order matches active reservation Σ (physical gudang; same scope as item list active_on_order).');
            }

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

    /**
     * @param  array<string, mixed>  $summary
     */
    private function renderDiagnostics(array $summary): void
    {
        $this->newLine();
        $this->line('Diagnostics (physical gudang / forAvailableStock — same as item list Aria on order):');
        $this->line(sprintf(
            '  reservation ledger rows: %d | raw Σ qty: %s | active Σ (reconcile target): %s',
            (int) ($summary['reservation_ledger_rows'] ?? 0),
            $this->fmt((float) ($summary['reservation_qty_raw_sum'] ?? 0)),
            $this->fmt((float) ($summary['reservation_qty_active_sum'] ?? 0)),
        ));
        $this->line(sprintf(
            '  warehouse_item on_order Σ: %s (%d pair(s) > 0)',
            $this->fmt((float) ($summary['warehouse_item_on_order_sum'] ?? 0)),
            (int) ($summary['warehouse_item_pairs_on_order_gt_zero'] ?? 0),
        ));
        $this->line(sprintf(
            '  open channel orders (unpaid/awaiting_shipment, mapped gudang): %d | without any reservation row: %d',
            (int) ($summary['open_channel_orders_reserve_bucket'] ?? 0),
            (int) ($summary['open_orders_without_reservation_rows'] ?? 0),
        ));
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