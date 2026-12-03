<?php

namespace App\Console\Commands;

use App\Models\ShopeeFlexiShop;
use App\Services\Marketplace\ShopeeFlexiEscrowSellPoster;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class PostShopeeFlexiEscrowSellsCommand extends Command
{
    protected $signature = 'shopee:flexi-post-escrow-sells
                            {--shop-id= : Hanya shop FLEXI tertentu}
                            {--order-ref= : Satu order_sn saja}';

    protected $description = 'Post SELL dari gudang staging FLEXI setelah COMPLETED + escrow (butuh SHOPEE_FLEXI_AUTO_POST_ESCROW_SELL=true).';

    public function handle(ShopeeFlexiEscrowSellPoster $poster): int
    {
        if (! $poster->enabled()) {
            $this->comment('SHOPEE_FLEXI_AUTO_POST_ESCROW_SELL=false — tidak ada yang dijalankan.');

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

        if (! Schema::hasTable('shopee_flexi_shops')) {
            $this->comment('shopee_flexi_shops kosong.');

            return self::SUCCESS;
        }

        $query = ShopeeFlexiShop::query()->where('shop_id', '>', 0);
        if ($onlyShopId > 0) {
            $query->where('shop_id', $onlyShopId);
        }

        $this->warn('Batch tanpa order list belum diimplementasi — gunakan --order-ref= + --shop-id= atau shopee:poll-orders (COMPLETED).');

        return self::SUCCESS;
    }
}