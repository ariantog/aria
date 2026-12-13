<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopeePickupAddressMapping extends Model
{
    protected $table = 'shopee_pickup_address_mappings';

    protected $fillable = [
        'shop_ref',
        'shop_name',
        'warehouse_id',
        'pickup_address_id',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'warehouse_id' => 'integer',
            'pickup_address_id' => 'integer',
        ];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Addrbook::class, 'warehouse_id')->withTrashed();
    }
}