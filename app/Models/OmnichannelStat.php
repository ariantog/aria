<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OmnichannelStat extends Model
{
    public $timestamps = false;

    protected $table = 'omnichannel_stats';

    protected $fillable = [
        'channel',
        'warehouse_id',
        'shop_ref',
        'order_ref',
        'date_from',
        'date_to',
        'stat_code',
        'count',
        'refreshed_at',
    ];

    protected function casts(): array
    {
        return [
            'warehouse_id' => 'integer',
            'count' => 'integer',
            'date_from' => 'date',
            'date_to' => 'date',
            'refreshed_at' => 'datetime',
        ];
    }
}