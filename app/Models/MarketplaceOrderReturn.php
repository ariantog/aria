<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A return the marketplace opened on an order, with the last status the marketplace reported for it.
 * Written only by {@see \App\Services\Marketplace\TikTokOrderReturnNotices}.
 */
class MarketplaceOrderReturn extends Model
{
    protected $table = 'marketplace_order_returns';

    protected $fillable = [
        'channel',
        'order_ref',
        'return_ref',
        'return_type',
        'return_status',
        'return_role',
        'marketplace_updated_at',
    ];

    protected function casts(): array
    {
        return [
            'marketplace_updated_at' => 'datetime',
        ];
    }
}
