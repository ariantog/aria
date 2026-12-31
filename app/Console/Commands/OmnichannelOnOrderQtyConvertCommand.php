<?php

namespace App\Console\Commands;

use App\Services\Marketplace\OmnichannelOnOrderQtyConversionService;
use Illuminate\Console\Command;

class OmnichannelOnOrderQtyConvertCommand extends Command
{
    protected $signature = 'omnichannel:on-order-qty-convert
                            {--execute : Really take the units out of warehouse_item.quantity (default: dry run)}
                            {--clean-stale : With --execute, also release leftover rows (SELL already posted / cancelled before leaving)}
                            {--warehouse-id= : Limit to one physical Aria warehouse id}
                            {--item-id= : Limit to one item id}
                            {--limit= : Max reservation rows to look at}
                            {--json : Machine-readable output}';

    protected $description = 'Convert open marketplace reservations to "reserve moves quantity": quantity -= reserved units, recorded per row in qty_moved. Dry run by default; safe to run twice.';

    public function handle(OmnichannelOnOrderQtyConversionService $conversion): int
    {
        if (! $conversion->ready()) {
            $this->error('Kolom marketplace_on_order_reservations.qty_moved belum ada — jalankan php artisan migrate.');

            return self::FAILURE;
        }

        $warehouseId = $this->positiveInt('warehouse-id');
        $itemId = $this->positiveInt('item-id');
        $limit = $this->positiveInt('limit');
        $execute = (bool) $this->option('execute');
        $cleanStale = (bool) $this->option('clean-stale');

        if ($execute && ! $conversion->switchEnabled()) {
            $this->error('Switch "Order masuk mengurangi qty gudang" masih OFF. Aktifkan dulu di Omnichannel → Settings → Fulfillment, baru jalankan --execute (dry run boleh kapan saja).');

            return self::FAILURE;
        }

        $plan = $conversion->plan($warehouseId, $itemId, $limit);
        $toConvert = $plan->where('action', OmnichannelOnOrderQtyConversionService::ACTION_CONVERT);
        $stale = $plan->whereIn('action', [
            OmnichannelOnOrderQtyConversionService::ACTION_STALE_POSTED,
            OmnichannelOnOrderQtyConversionService::ACTION_STALE_CANCELLED,
        ]);

        $summary = [
            'dry_run' => ! $execute,
            'switch_enabled' => $conversion->switchEnabled(),
            'rows_seen' => $plan->count(),
            'rows_to_convert' => $toConvert->count(),
            'units_to_take' => round((float) $toConvert->sum('would_take'), 2),
            'rows_short' => $toConvert->where('short', '>', 0)->count(),
            'units_short' => round((float) $toConvert->sum('short'), 2),
            'rows_already_moved' => $plan->where('action', OmnichannelOnOrderQtyConversionService::ACTION_ALREADY)->count(),
            'rows_stale' => $stale->count(),
        ];

        $applied = null;
        if ($execute) {
            $applied = $conversion->convert($warehouseId, $itemId, $limit, $cleanStale);
        }

        if ($this->option('json')) {
            $this->line(json_encode([
                'summary' => $summary,
                'convert_rows' => $toConvert->values()->all(),
                'stale_rows' => $stale->values()->all(),
                'applied' => $applied === null ? null : collect($applied)->except('lines')->all(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->line($execute ? 'Mode: EXECUTE — quantity dikurangi sesuai reservasi.' : 'Mode: DRY RUN — tidak ada yang diubah (tambahkan --execute).');
        $this->line(sprintf(
            'Reservasi dilihat: %d · sudah dipindah: %d · akan dikonversi: %d (%s unit) · stok kurang: %d baris (%s unit) · sisa/usang: %d',
            $summary['rows_seen'],
            $summary['rows_already_moved'],
            $summary['rows_to_convert'],
            $summary['units_to_take'],
            $summary['rows_short'],
            $summary['units_short'],
            $summary['rows_stale'],
        ));

        if ($toConvert->isNotEmpty()) {
            $this->table(
                ['Gudang', 'SKU', 'Order', 'Status', 'Reservasi', 'Sudah pindah', 'Diambil dari qty', 'Kurang'],
                $toConvert->take(200)->map(fn (array $r) => [
                    $r['warehouse_id'], $r['sku'] ?? '#'.$r['item_id'], $r['channel'].':'.$r['order_ref'],
                    $r['order_status'] ?? '—', $r['qty'], $r['qty_moved'], $r['would_take'], $r['short'],
                ])->all(),
            );
            if ($toConvert->count() > 200) {
                $this->line('… '.($toConvert->count() - 200).' baris lagi (pakai --json untuk semua).');
            }
        }

        if ($stale->isNotEmpty()) {
            $this->warn('Reservasi sisa (TIDAK dikonversi): SELL sudah diposting, atau order batal sebelum keluar gudang.');
            $this->table(
                ['Gudang', 'SKU', 'Order', 'Status', 'Reservasi', 'Alasan'],
                $stale->take(200)->map(fn (array $r) => [
                    $r['warehouse_id'], $r['sku'] ?? '#'.$r['item_id'], $r['channel'].':'.$r['order_ref'],
                    $r['order_status'] ?? '—', $r['qty'], $r['action'],
                ])->all(),
            );
            if (! $cleanStale || ! $execute) {
                $this->line('Bersihkan dengan: --execute --clean-stale (memakai release yang sudah ada), atau Tools → Selisih on order.');
            }
        }

        if ($applied !== null) {
            $this->info(sprintf(
                'SELESAI: %d baris dikonversi, %s unit keluar dari qty; %d baris masih kurang stok (%s unit); %d sisa dibersihkan.',
                $applied['converted'],
                round($applied['units_taken'], 2),
                $applied['short_rows'],
                round($applied['units_short'], 2),
                $applied['stale_cleaned'],
            ));
            if ($applied['log_path'] !== null) {
                $this->line('Log sebelum/sesudah per baris: storage/app/'.$applied['log_path']);
            }
            $this->line('Lanjutkan dengan: php artisan omnichannel:on-order-qty-check');
        }

        return self::SUCCESS;
    }

    private function positiveInt(string $option): ?int
    {
        $value = $this->option($option);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }
}
