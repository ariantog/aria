<?php

namespace App\Console\Commands;

use App\Services\Marketplace\ShopeeFlexiEscrowSellBatchService;
use App\Services\Marketplace\ShopeeFlexiEscrowSellPoster;
use Illuminate\Console\Command;

class PostShopeeFlexiEscrowSellsCommand extends Command
{
    protected $signature = 'shopee:flexi-post-escrow-sells
                            {--shop-id= : Hanya shop FLEXI tertentu}
                            {--order-ref= : Satu order_sn saja}';

    protected $description = 'Post SELL dari gudang staging FLEXI untuk order COMPLETED yang nominal rupiah (escrow) sudah ada di Shopee.';

    public function handle(
        ShopeeFlexiEscrowSellPoster $poster,
        ShopeeFlexiEscrowSellBatchService $batch,
    ): int {
        if (! $poster->enabled()) {
            $this->comment('OMNICHANNEL_POST_SELLS=false — tidak ada yang dijalankan.');

            return self::SUCCESS;
        }

        $orderRef = $this->option('order-ref');
        $orderRef = is_string($orderRef) ? trim($orderRef) : '';
        $shopIdOpt = $this->option('shop-id');
        $onlyShopId = is_numeric($shopIdOpt) ? (int) $shopIdOpt : 0;

        if ($orderRef !== '') {
            if ($onlyShopId <= 0) {
                $this->error('--order-ref membutuhkan --shop-id= FLEXI.');

                return self::FAILURE;
            }
            $result = $poster->postIfEligible($onlyShopId, $orderRef);
            $this->line(json_encode($result, JSON_PRETTY_PRINT));

            return ($result['posted'] ?? false) || ($result['skipped'] ?? false)
                ? self::SUCCESS
                : self::FAILURE;
        }

        $summary = $batch->run($onlyShopId > 0 ? $onlyShopId : null);

        $this->info(sprintf(
            'Batch FLEXI escrow SELL: candidates=%d processed=%d posted=%d waiting=%d skipped=%d errors=%d',
            $summary['candidates'],
            $summary['processed'],
            $summary['posted'],
            $summary['waiting'],
            $summary['skipped'],
            $summary['errors'],
        ));

        foreach ($summary['error_samples'] as $line) {
            $this->warn($line);
        }

        return self::SUCCESS;
    }
}
