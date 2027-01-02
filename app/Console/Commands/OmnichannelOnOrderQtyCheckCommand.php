<?php

namespace App\Console\Commands;

use App\Services\Marketplace\OmnichannelOnOrderQtyConversionService;
use Illuminate\Console\Command;

class OmnichannelOnOrderQtyCheckCommand extends Command
{
    protected $signature = 'omnichannel:on-order-qty-check
                            {--warehouse-id= : Limit to one physical Aria warehouse id}
                            {--item-id= : Limit to one item id}
                            {--json : Machine-readable output}';

    protected $description = 'Read-only check of "reserve moves quantity": per-row and per-item rules that stay true while staff keep working. Exit code 1 when a problem is found.';

    public function handle(OmnichannelOnOrderQtyConversionService $conversion): int
    {
        $warehouseId = $this->positiveInt('warehouse-id');
        $itemId = $this->positiveInt('item-id');

        $result = $conversion->check($warehouseId, $itemId);

        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return $result['ok'] ? self::SUCCESS : self::FAILURE;
        }

        $this->line(sprintf(
            'Reservasi diperiksa: %d · unit yang sudah keluar dari qty: %s',
            $result['rows_checked'],
            $result['units_moved'],
        ));
        $this->line(($result['history_ready'] ?? false)
            ? sprintf('Riwayat on_order: %d baris (14 hari terakhir) dicocokkan dengan reservasi.', $result['history_lines_checked'] ?? 0)
            : 'Riwayat on_order: tabel belum dipasang, tidak diperiksa.');

        if ($result['notes'] !== []) {
            $this->line('Catatan (bukan masalah konversi):');
            $this->table(
                ['Jenis', 'Gudang', 'SKU', 'Order', 'Reservasi', 'Sudah pindah'],
                collect($result['notes'])->take(200)->map(fn (array $n) => [
                    $n['type'], $n['warehouse_id'] ?? '', $n['sku'] ?? '', ($n['channel'] ?? '').':'.($n['order_ref'] ?? ''),
                    $n['qty'] ?? '', $n['qty_moved'] ?? '',
                ])->all(),
            );
            $this->line('short_stock = stok di rak kurang dari reservasi. not_converted = reservasi aturan lama, jalankan omnichannel:on-order-qty-convert --execute.');
        }

        if ($result['ok']) {
            $this->info('OK — tidak ada masalah.');

            return self::SUCCESS;
        }

        $this->error(count($result['problems']).' masalah ditemukan:');
        $this->table(
            ['Jenis', 'Gudang', 'Item/SKU', 'Order', 'Detail'],
            collect($result['problems'])->take(300)->map(fn (array $p) => [
                $p['type'],
                $p['warehouse_id'] ?? '',
                $p['sku'] ?? $p['item_code'] ?? ($p['item_id'] ?? ''),
                isset($p['order_ref']) ? ($p['channel'] ?? '').':'.$p['order_ref'] : '',
                $this->problemDetail($p),
            ])->all(),
        );

        return self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $p
     */
    private function problemDetail(array $p): string
    {
        return match ($p['type']) {
            'on_order_differs_from_ledger' => sprintf('on_order %s, seharusnya %s → omnichannel:reconcile-on-order / Tools → Selisih on order', $p['current_on_order'] ?? '?', $p['target_on_order'] ?? '?'),
            'not_converted' => sprintf('reservasi %s, baru pindah %s → omnichannel:on-order-qty-convert --execute', $p['qty'] ?? '?', $p['qty_moved'] ?? '?'),
            'stale_sell_posted', 'stale_cancelled' => 'reservasi sisa → omnichannel:on-order-qty-convert --execute --clean-stale',
            'moved_more_than_reserved' => sprintf('qty_moved %s > reservasi %s', $p['qty_moved'] ?? '?', $p['qty'] ?? '?'),
            'moved_more_than_on_order' => sprintf('Σ qty_moved %s > on_order %s', $p['moved_sum'] ?? '?', $p['on_order'] ?? '?'),
            'reservation_not_in_order_warehouse' => sprintf('reservasi di gudang #%s, order di gudang #%s → omnichannel:reconcile-on-order --backfill-reservations --execute', $p['warehouse_id'] ?? '?', $p['order_warehouse_id'] ?? '?'),
            'negative_quantity' => 'quantity '.($p['quantity'] ?? '?'),
            'history_no_line' => sprintf('menahan %s unit tanpa baris riwayat → omnichannel:on-order-history-start --execute', $p['qty_moved'] ?? '?'),
            'history_gap', 'history_line_units', 'history_differs_from_reservation' => 'riwayat tidak cocok: '.($p['detail'] ?? ''),
            default => (string) ($p['detail'] ?? ''),
        };
    }

    private function positiveInt(string $option): ?int
    {
        $value = $this->option($option);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }
}
