<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Queue row when on_order reserve could not resolve an Aria item but marketplace line ids exist.
 */
class MarketplaceOnOrderPendingLine extends Model
{
    protected $table = 'marketplace_on_order_pending_lines';

    protected $guarded = [];

    protected $casts = [
        'qty' => 'decimal:2',
        'resolved_at' => 'datetime',
    ];

    public function isOpen(): bool
    {
        return $this->resolved_at === null;
    }
}