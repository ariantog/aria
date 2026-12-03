<?php

namespace App\Console\Commands;

use App\Services\JubelioService;
use App\Services\JubelioStockCheckService;
use App\Services\Marketplace\OmnichannelOnOrderJubelioAuditService;
use Illuminate\Console\Command;

class OmnichannelAuditOnOrderVsJubelioCommand extends Command
{
    protected $signature = 'omnichannel:audit-on-order-vs-jubelio
                            {--warehouse-id= : Scope to one Aria warehouse id (jubeliosyncs.warehouse_id)}
                            {--limit= : Max warehouse_item rows to scan (linked SKUs only)}
                            {--jubelio-api : Fetch Jubelio on_hand / on_order / available (requires JUBELIO_ACTIVE)}
                            {--json : Output highlighted rows as JSON}
                            {--print-sql : Print base SQL and exit}';

    protected $description = 'Read-only audit: Aria warehouse_item on_order vs reservation ledger vs optional Jubelio hub stock.';

    public function handle(
        OmnichannelOnOrderJubelioAuditService $audit,
        JubelioStockCheckService $stockCheck,
        JubelioService $jubelioService,
    ): int {
        $warehouseId = $this->parsePositiveInt($this->option('warehouse-id'));
        $limit = $this->parsePositiveInt($this->option('limit'));

        if ($this->option('print-sql')) {
            $pairs = $audit->warehousePairsBaseQuerySql($warehouseId);
            $res = $audit->reservationSumQuerySql();
            $this->line('-- warehouse_item × items (jubelio_item_id > 0)');
            $this->line($this->interpolateSql($pairs['sql'], $pairs['bindings']));
            $this->newLine();
            $this->line('-- marketplace_on_order_reservations SUM(qty) by warehouse_id, item_id');
            $this->line($this->interpolateSql($res['sql'], $res['bindings']));

            return self::SUCCESS;
        }

        $syncs = $audit->syncedWarehouses($warehouseId);
        if ($syncs === []) {
            $this->warn('Tidak ada gudang terpetakan di jubeliosyncs (filter warehouse-id='.($warehouseId ?? '—').').');

            return self::SUCCESS;
        }

        $withApi = (bool) $this->option('jubelio-api');
        if ($withApi && ! config('services.jubelio.active')) {
            $this->error('JUBELIO_ACTIVE=false — lewati --jubelio-api atau aktifkan integrasi Jubelio.');

            return self::FAILURE;
        }

        $fetchIndexed = null;
        if ($withApi) {
            $fetchIndexed = fn (array $ids) => $stockCheck->fetchStocksIndexed($ids);
        }

        $rows = $audit->buildRows($warehouseId, $limit, $withApi, $fetchIndexed);

        if ($this->option('json')) {
            $this->line(json_encode($rows->values()->all(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->info(sprintf(
            '%d baris bermasalah (gudang terpetakan: %d%s).',
            $rows->count(),
            count($syncs),
            $withApi ? ', Jubelio API' : '',
        ));

        if ($rows->isEmpty()) {
            return self::SUCCESS;
        }

        $headers = [
            'SKU',
            'Gudang',
            'Fisik',
            'Aria on_order',
            'Σ reservasi',
            'Δ res−aria',
            'Stale res.',
        ];
        if ($withApi) {
            $headers = array_merge($headers, ['Jub on_hand', 'Jub on_order', 'Jub avail', 'Δ aria−jub']);
        }
        $headers[] = 'Alasan';

        $tableRows = [];
        foreach ($rows as $row) {
            $line = [
                $row->item_code,
                $row->warehouse_name.' (#'.$row->warehouse_id.')',
                $this->fmt($row->aria_physical),
                $this->fmt($row->aria_on_order),
                $this->fmt($row->reservations_sum),
                $this->fmt($row->reservations_vs_on_order_diff),
                $this->fmt($row->stale_reservation_qty),
            ];
            if ($withApi) {
                $line[] = $row->jubelio_on_hand !== null ? $this->fmt($row->jubelio_on_hand) : '—';
                $line[] = $row->jubelio_on_order !== null ? $this->fmt($row->jubelio_on_order) : '—';
                $line[] = $row->jubelio_available !== null ? $this->fmt($row->jubelio_available) : '—';
                $line[] = $row->aria_vs_jubelio_on_order_diff !== null
                    ? $this->fmt($row->aria_vs_jubelio_on_order_diff)
                    : '—';
            }
            $line[] = implode(', ', $row->highlight_reasons);
            $tableRows[] = $line;
        }

        $this->table($headers, $tableRows);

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

    /**
     * @param  list<mixed>  $bindings
     */
    private function interpolateSql(string $sql, array $bindings): string
    {
        foreach ($bindings as $binding) {
            if (is_numeric($binding)) {
                $replacement = (string) $binding;
            } elseif ($binding === null) {
                $replacement = 'NULL';
            } else {
                $replacement = "'".str_replace("'", "''", (string) $binding)."'";
            }
            $sql = preg_replace('/\?/', $replacement, $sql, 1);
        }

        return $sql;
    }
}