<?php

namespace App\Observers;

use App\Models\Item;
use App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher;

class ItemPostSellFlagsObserver
{
    private const LINK_KEYS = [
        'shopee_item_id',
        'shopee_model_id',
        'tiktok_shop_product_id',
        'tiktok_shop_sku_id',
    ];

    public function __construct(
        private OmnichannelPostSellOrderFlagsRefresher $refresher,
    ) {}

    public function saved(Item $item): void
    {
        if ($item->wasRecentlyCreated) {
            return;
        }

        $changed = [];
        foreach (self::LINK_KEYS as $key) {
            if ($item->wasChanged($key)) {
                $changed[] = $key;
            }
        }

        if ($changed === []) {
            return;
        }

        $this->refresher->refreshOrdersAffectedByItemLinkChange($item, $changed);
    }
}