<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TransactionJubelioStockPush extends Model
{
    protected $table = 'transaction_jubelio_stock_pushes';

    protected $fillable = [
        'transaction_id',
        'side',
        'warehouse_id',
        'order_ref',
        'outcome',
        'error_message',
        'jubelio_reference_id',
        'pushed_by',
        'pushed_at',
    ];

    protected function casts(): array
    {
        return [
            'transaction_id' => 'integer',
            'side' => 'integer',
            'warehouse_id' => 'integer',
            'jubelio_reference_id' => 'integer',
            'pushed_by' => 'integer',
            'pushed_at' => 'datetime',
        ];
    }
}