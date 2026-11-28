<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketplaceListingStockPush extends Model
{
    protected $table = 'marketplace_listing_stock_pushes';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'item_id' => 'integer',
            'requested_qty' => 'integer',
            'marketplace_qty_before' => 'integer',
            'marketplace_qty_after' => 'integer',
            'http_status' => 'integer',
            'shopee_push_code' => 'integer',
            'pushed_at' => 'datetime',
            'read_at' => 'datetime',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}