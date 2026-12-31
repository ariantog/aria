<?php

namespace App\Console\Commands;

use App\Services\Marketplace\OmnichannelOnOrderQtyConversionService;
use Illuminate\Console\Command;

class OmnichannelOnOrderQtyRevertCommand extends Command
{
    protected $signature = 'omnichannel:on-order-qty-revert
                            {--execute : Really give the moved units back to warehouse_item.quantity (default: dry run)}
                            {--warehouse-id= : Limit to one physical Aria warehouse id}
                            {--item-id= : Limit to one item id}
                            {--limit= : Max reservation rows to revert}
                            {--json : Machine-readable output}';

    protected $description = 'Undo "reserve moves quantity": every unit recorded in qty_moved goes back to quantity. Requires the settings switch to be OFF. Dry run by default.';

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

        if ($execute && $conversion->switchEnabled()) {
            $this->error('Switch "Order masuk mengurangi qty gudang" masih ON — order baru akan terus memindahkan qty. Matikan dulu di Omnichannel → Settings → Fulfillment, baru jalankan --execute.');

            return self::FAILURE;
        }

        $plan = $conversion->revertPlan($warehouseId, $itemId, $limit);
        $applied = $execute ? $conversion->revert($warehouseId, $itemId, $limit) : null;

        if ($this->option('json')) {
            $this->line(json_encode([
                'dry_run' => ! $execute,
                'rows' => $plan->values()->all(),
                'units' => round((float) $plan->sum('would_give_back'), 2),
                'applied' => $applied === null ? null : collect($applied)->except('lines')->all(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->line($execute ? 'Mode: EXECUTE — unit dikembalikan ke qty.' : 'Mode: DRY RUN — tidak ada yang diubah (tambahkan --execute).');
        $this->line(sprintf('Baris dengan qty_moved > 0: %d (%s unit).', $plan->count(), round((float) $plan->sum('would_give_back'), 2)));

        if ($plan->isNotEmpty()) {
            $this->table(
                ['Gudang', 'SKU', 'Order', 'Reservasi', 'Kembali ke qty'],
                $plan->take(200)->map(fn (array $r) => [
                    $r['warehouse_id'], $r['sku'] ?? '#'.$r['item_id'], $r['channel'].':'.$r['order_ref'], $r['qty'], $r['would_give_back'],
                ])->all(),
            );
        }

        if ($applied !== null) {
            $this->info(sprintf('SELESAI: %d baris, %s unit kembali ke qty.', $applied['reverted'], round($applied['units_given_back'], 2)));
            if ($applied['log_path'] !== null) {
                $this->line('Log sebelum/sesudah per baris: storage/app/'.$applied['log_path']);
            }
        }

        return self::SUCCESS;
    }

    private function positiveInt(string $option): ?int
    {
        $value = $this->option($option);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }
}
