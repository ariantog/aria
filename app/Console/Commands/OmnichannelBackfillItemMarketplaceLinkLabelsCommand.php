<?php

namespace App\Console\Commands;

use App\Services\Marketplace\ItemMarketplaceLinkLabelBackfillService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Temporary maintainer tool — backfill Shopee/TikTok listing SKU + title on item_marketplace_links.
 * New links should pick these up via Link SKU appliers; remove this command when legacy rows are filled.
 */
class OmnichannelBackfillItemMarketplaceLinkLabelsCommand extends Command
{
    protected $signature = 'omnichannel:backfill-item-marketplace-link-labels
                            {--item-id= : Hanya baris link untuk item Aria ini}
                            {--start-from-id= : Mulai dari link id ini ke atas (lanjutkan backfill, lewati id lebih rendah)}
                            {--limit=0 : Batas jumlah baris diproses (0 = tanpa batas)}
                            {--chunk=100 : Baris per batch query}
                            {--dry-run : Tampilkan rencana tanpa menulis DB}';

    protected $description = '[Maintainer/temporary] Isi marketplace_seller_sku & marketplace_product_name pada item_marketplace_links yang sudah terhubung (Shopee/TikTok API)';

    public function handle(ItemMarketplaceLinkLabelBackfillService $backfill): int
    {
        if (! $backfill->columnsReady()) {
            $this->warn('Kolom marketplace_seller_sku / marketplace_product_name belum ada — jalankan migrasi PR #1624.');

            return self::FAILURE;
        }

        $itemId = $this->option('item-id');
        $itemId = $itemId !== null && $itemId !== '' ? (int) $itemId : null;
        $startFromId = $this->option('start-from-id');
        $startFromId = $startFromId !== null && $startFromId !== '' ? max(1, (int) $startFromId) : null;
        $limit = max(0, (int) $this->option('limit'));
        $chunk = max(1, (int) $this->option('chunk'));
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->info('Dry-run — tidak ada baris yang ditulis.');
        }

        $this->line('Saluran didukung: Shopee (get_item_base_info + model SKU), TikTok Shop (search by seller_sku).');
        $this->line('Baris channel lain / Jubelio ID-only: dilewati (tidak ada enrich API).');
        $this->line('Lewati baris yang sudah punya SKU dan nama marketplace terisi.');

        if ($startFromId !== null) {
            $this->line(sprintf('Hanya link dengan id >= %d.', $startFromId));
        }

        $query = $backfill->eligibleQuery($itemId, $startFromId);

        $processed = 0;
        $totals = ['updated' => 0, 'api_miss' => 0, 'skipped_channel' => 0];

        $query->chunkById($chunk, function (Collection $links) use (
            $backfill,
            $dryRun,
            $limit,
            &$processed,
            &$totals,
        ): bool {
            if ($limit > 0 && $processed >= $limit) {
                return false;
            }

            if ($limit > 0) {
                $remaining = $limit - $processed;
                if ($links->count() > $remaining) {
                    $links = $links->take($remaining);
                }
            }

            $batch = $backfill->backfillLinks($links, $dryRun);
            foreach ($batch as $key => $value) {
                $totals[$key] += $value;
            }

            $processed += $links->count();
            $lastId = (int) $links->last()->id;
            $this->line(sprintf(
                'Batch hingga link id %d — diproses %d baris (total %d).',
                $lastId,
                $links->count(),
                $processed,
            ));

            return ! ($limit > 0 && $processed >= $limit);
        });

        $this->newLine();
        $this->info(sprintf(
            'Selesai. Diproses: %d | Diperbarui%s: %d | API tidak mengisi kolom kosong: %d | Channel tidak didukung: %d',
            $processed,
            $dryRun ? ' (dry-run)' : '',
            $totals['updated'],
            $totals['api_miss'],
            $totals['skipped_channel'],
        ));

        return self::SUCCESS;
    }
}