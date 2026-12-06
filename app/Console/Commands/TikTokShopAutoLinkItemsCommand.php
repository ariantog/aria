<?php

namespace App\Console\Commands;

use App\Services\TikTokShop\TikTokShopItemAutoLinkService;
use Illuminate\Console\Command;

class TikTokShopAutoLinkItemsCommand extends Command
{
    protected $signature = 'app:tiktok-shop-auto-link-items
                            {--limit= : Max items to process this run}';

    protected $description = 'Auto-link Aria SKUs to TikTok Shop products when seller_sku matches exactly';

    public function handle(TikTokShopItemAutoLinkService $service): int
    {
        if (! $service->isEnabled()) {
            $this->comment('TikTok Shop item auto-link disabled (MARKETPLACE_TIKTOK_ITEM_AUTO_LINK_ENABLED=false).');

            return self::SUCCESS;
        }

        $limit = (int) ($this->option('limit') ?: TikTokShopItemAutoLinkService::DEFAULT_BATCH_PER_RUN);
        $result = $service->processBatch($limit);

        $this->info(sprintf(
            'TikTok auto-link: %d processed, %d linked, %d API budget remaining this hour.',
            $result['processed'],
            $result['linked'],
            $result['remaining_budget'],
        ));

        return self::SUCCESS;
    }
}