<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OmnichannelOrdersDashboardSnapshot extends Model
{
    public $incrementing = false;

    protected $table = 'omnichannel_orders_dashboard_snapshots';

    protected $primaryKey = 'fingerprint';

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'fingerprint',
        'channel',
        'warehouse_id',
        'shop_ref',
        'order_ref',
        'date_from',
        'date_to',
        'bucket_counts',
        'computed_at',
    ];

    protected function casts(): array
    {
        return [
            'warehouse_id' => 'integer',
            'date_from' => 'date',
            'date_to' => 'date',
            'bucket_counts' => 'array',
            'computed_at' => 'datetime',
        ];
    }
}