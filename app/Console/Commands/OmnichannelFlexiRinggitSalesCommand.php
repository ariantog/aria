<?php

namespace App\Console\Commands;

use App\Models\Transaction;
use App\Services\Marketplace\ShopeeFlexiEscrowAutoPostBlock;
use Illuminate\Console\Command;

/**
 * Until 2026-12-31 omnichannel:post-shipped-orders wrote the ringgit amount of a FLEXI order as rupiah.
 */
class OmnichannelFlexiRinggitSalesCommand extends Command
{
    /** One ringgit is about Rp 3.700, so a ringgit amount stays far below 1% of the rupiah value. */
    private const FOREIGN_AMOUNT_BELOW_CATALOG_SHARE = 0.01;

    private const FOREIGN_AMOUNT_BELOW_RUPIAH_PER_UNIT = 1000;

    protected $signature = 'omnichannel:flexi-ringgit-sales';

    protected $description = 'List Shopee FLEXI sales posted with the ringgit amount as rupiah. Only lists, changes nothing.';

    public function handle(ShopeeFlexiEscrowAutoPostBlock $flexiInvoices): int
    {
        $prefixes = $flexiInvoices->flexiInvoicePrefixes();
        if ($prefixes === []) {
            $this->info('Tidak ada prefix invoice FLEXI.');

            return self::SUCCESS;
        }

        $rows = [];
        $checked = 0;
        $postedSum = 0.0;
        $catalogSum = 0.0;

        Transaction::query()
            ->where('type', Transaction::TYPE_SELL)
            ->where(function ($query) use ($prefixes): void {
                foreach ($prefixes as $prefix) {
                    $query->orWhere('invoice', 'like', $prefix.'-%');
                }
            })
            ->with('details.item')
            ->chunkById(500, function ($sales) use (&$rows, &$checked, &$postedSum, &$catalogSum): void {
                foreach ($sales as $sale) {
                    $checked++;
                    $posted = abs((float) $sale->total);
                    $units = (float) $sale->details->sum('quantity');
                    $catalog = (float) $sale->details->sum(
                        fn ($line): float => (float) $line->quantity * (float) ($line->item?->effectivePrice() ?? 0),
                    );
                    if (! $this->looksForeign($posted, $units, $catalog)) {
                        continue;
                    }

                    $postedSum += $posted;
                    $catalogSum += $catalog;
                    $rows[] = [
                        $sale->id,
                        $sale->date?->format('Y-m-d') ?? '',
                        $sale->invoice,
                        $units,
                        number_format($posted, 2, '.', ','),
                        $catalog > 0 ? number_format($catalog, 0, '.', ',') : '-',
                    ];
                }
            });

        $this->line($checked.' SELL FLEXI dicek ('.implode(', ', $prefixes).').');
        if ($rows === []) {
            $this->info('Tidak ada SELL FLEXI dengan nominal ringgit.');

            return self::SUCCESS;
        }

        $this->table(['Transaksi', 'Tanggal', 'Invoice', 'Unit', 'Total diposting', 'Nilai harga Aria (Rp)'], $rows);
        $this->warn(sprintf(
            '%d SELL terlihat memakai nominal ringgit: total diposting %s, nilai harga Aria Rp %s. Tidak ada yang diubah.',
            count($rows),
            number_format($postedSum, 2, '.', ','),
            number_format($catalogSum, 0, '.', ','),
        ));

        return self::SUCCESS;
    }

    private function looksForeign(float $posted, float $units, float $catalog): bool
    {
        return $catalog > 0
            ? $posted < $catalog * self::FOREIGN_AMOUNT_BELOW_CATALOG_SHARE
            : $posted < max(1.0, $units) * self::FOREIGN_AMOUNT_BELOW_RUPIAH_PER_UNIT;
    }
}
