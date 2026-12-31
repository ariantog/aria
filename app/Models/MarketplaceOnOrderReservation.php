<?php

namespace App\Models;

use App\Services\Marketplace\MarketplaceOnOrderQtyMover;
use Illuminate\Database\Eloquent\Model;

/**
 * Idempotency ledger for marketplace on_order increments (per order line).
 *
 * qty_moved = units of this row already taken out of warehouse_item.quantity. It is written only by
 * {@see MarketplaceOnOrderQtyMover}, driven by the model events below — so create / update / delete
 * rows through Eloquent model instances, never with a mass query-builder update or delete.
 */
class MarketplaceOnOrderReservation extends Model
{
    protected $table = 'marketplace_on_order_reservations';

    protected $guarded = [];

    protected $casts = [
        'qty' => 'decimal:2',
        'qty_moved' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::created(function (MarketplaceOnOrderReservation $row): void {
            app(MarketplaceOnOrderQtyMover::class)->afterReservationSaved($row);
        });

        static::updating(function (MarketplaceOnOrderReservation $row): void {
            // A row re-pointed to another gudang / item gives its units back where they were taken.
            if ($row->isDirty('warehouse_id') || $row->isDirty('item_id')) {
                app(MarketplaceOnOrderQtyMover::class)->beforeReservationDeleted($row);
            }
        });

        static::updated(function (MarketplaceOnOrderReservation $row): void {
            if ($row->wasChanged(['qty', 'warehouse_id', 'item_id'])) {
                app(MarketplaceOnOrderQtyMover::class)->afterReservationSaved($row);
            }
        });

        static::deleting(function (MarketplaceOnOrderReservation $row): void {
            app(MarketplaceOnOrderQtyMover::class)->beforeReservationDeleted($row);
        });
    }
}
