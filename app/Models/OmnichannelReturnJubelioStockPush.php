<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OmnichannelReturnJubelioStockPush extends Model
{
    protected $table = 'omnichannel_return_jubelio_stock_pushes';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'marketplace_channel_order_id' => 'integer',
            'return_transaction_id' => 'integer',
            'jubelio_reference_id' => 'integer',
            'pushed_by' => 'integer',
            'pushed_at' => 'datetime',
        ];
    }

    public function marketplaceChannelOrder(): BelongsTo
    {
        return $this->belongsTo(MarketplaceChannelOrder::class);
    }

    public function returnTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'return_transaction_id');
    }
}