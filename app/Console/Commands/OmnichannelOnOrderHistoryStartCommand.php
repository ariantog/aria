<?php

namespace App\Console\Commands;

use App\Models\Item;
use App\Services\Marketplace\MarketplaceOnOrderMoveHistory;
use Illuminate\Console\Command;

class OmnichannelOnOrderHistoryStartCommand extends Command
{
    protected $signature = 'omnichannel:on-order-history-start
                            {--warehouse-id= : Limit to one Aria warehouse id}
                            {--item-id= : Limit to one item id}
                            {--execute : Write the opening lines (without this the command only lists)}';

    protected $description = 'On_order history: list reservations that already hold units but have no history line yet; --execute writes one opening line for each. Changes no stock. Safe to run again.';

    public function handle(MarketplaceOnOrderMoveHistory $history): int
    {
        $execute = (bool) $this->option('execute');

        $result = $history->writeOpeningLines(
            $execute,
            $this->positiveInt('warehouse-id'),
            $this->positiveInt('item-id'),
        );

        if (! $result['ready']) {
            $this->error('Tabel riwayat on_order belum ada. Jalankan dulu: migrate --path=database/migrations/2027_01_02_230000_install_marketplace_on_order_moves_table.php');

            return self::FAILURE;
        }

        if ($result['lines'] === []) {
            $this->info('Tidak ada yang perlu ditulis: semua reservasi yang menahan unit sudah punya baris riwayat.');

            return self::SUCCESS;
        }

        $skus = Item::query()
            ->whereIn('id', array_values(array_unique(array_column($result['lines'], 'item_id'))))
            ->pluck('code', 'id');

        $this->table(
            ['Gudang', 'SKU', 'Order', $execute ? 'Unit (baris pembuka ditulis)' : 'Unit yang ditahan'],
            collect($result['lines'])->take(300)->map(fn (array $line): array => [
                '#'.$line['warehouse_id'],
                (string) ($skus[$line['item_id']] ?? '#'.$line['item_id']),
                $line['channel'].':'.$line['order_ref'],
                $this->fmt($line['units']),
            ])->all(),
        );

        $this->line(sprintf(
            '%d reservasi · %s unit yang sudah keluar dari qty.',
            $result['reservations'],
            $this->fmt($result['units']),
        ));

        if ($execute) {
            $this->info(sprintf('%d baris pembuka ditulis. Stok tidak diubah.', $result['written']));
        } else {
            $this->warn('Belum ada yang ditulis. Jalankan dengan --execute untuk menulis baris pembuka (stok tidak diubah).');
        }

        return self::SUCCESS;
    }

    private function positiveInt(string $option): ?int
    {
        $value = $this->option($option);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private function fmt(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
