<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ItemMarketplaceLink extends Model
{
    public const LINK_TYPE_SIMPLE = 'simple';

    protected $table = 'item_marketplace_links';

    protected $fillable = [
        'channel',
        'shop_ref',
        'shopee_item_id',
        'shopee_model_id',
        'tiktok_shop_product_id',
        'tiktok_shop_sku_id',
        'item_id',
        'label',
        'marketplace_seller_sku',
        'marketplace_product_name',
        'link_type',
    ];

    protected function casts(): array
    {
        return [
            'shopee_item_id' => 'integer',
            'shopee_model_id' => 'integer',
            'item_id' => 'integer',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'item_id');
    }
}