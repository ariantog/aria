<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One line of the on_order history: a marketplace order took units out of warehouse_item.quantity
 * (units > 0) or gave them back (units < 0). Written only by
 * {@see \App\Services\Marketplace\MarketplaceOnOrderMoveHistory}, never edited or deleted.
 *
 * Nothing reads these lines to decide stock. held_before / held_after are the units this order line
 * held out of quantity (its reservation's qty_moved); they are not warehouse_item.on_order, which is
 * still recalculated from the reservations.
 */
class MarketplaceOnOrderMove extends Model
{
    /** Units were already held when the history started. */
    public const REASON_OPENING = 'opening';

    /** A new order (or a new line of it) took its units. */
    public const REASON_RESERVED = 'reserved';

    /** An existing reservation took more units (its qty was raised, or stock arrived for a short one). */
    public const REASON_TOPPED_UP = 'topped_up';

    /** The SELL posted: the units go back to quantity and the SELL deducts them in the same posting. */
    public const REASON_SOLD = 'sold';

    public const REASON_CANCELLED = 'cancelled';

    public const REASON_PARTIAL_CANCEL = 'partial_cancel';

    /** Leftover of an order that was already sold or finished. */
    public const REASON_FINISHED = 'finished';

    /** The order moved to another gudang: given back in the old one, taken in the new one. */
    public const REASON_WAREHOUSE_CHANGED = 'warehouse_changed';

    /** The SKU link of the order line was removed or changed. */
    public const REASON_LINK_CHANGED = 'link_changed';

    /** A maintainer correction command. */
    public const REASON_CORRECTION = 'correction';

    /** Given back with no more specific reason recorded. */
    public const REASON_RELEASED = 'released';

    public const UPDATED_AT = null;

    protected $table = 'marketplace_on_order_moves';

    protected $guarded = [];

    protected $casts = [
        'units' => 'decimal:2',
        'quantity_before' => 'decimal:2',
        'quantity_after' => 'decimal:2',
        'held_before' => 'decimal:2',
        'held_after' => 'decimal:2',
        'created_at' => 'datetime',
    ];

    /**
     * @return array<string, string> reason => label shown on the item page
     */
    public static function reasonLabels(): array
    {
        return [
            self::REASON_OPENING => 'Already held when the history started',
            self::REASON_RESERVED => 'Order arrived',
            self::REASON_TOPPED_UP => 'More units taken for the order',
            self::REASON_SOLD => 'Sale posted',
            self::REASON_CANCELLED => 'Order cancelled',
            self::REASON_PARTIAL_CANCEL => 'Part of the order cancelled',
            self::REASON_FINISHED => 'Leftover of a finished order',
            self::REASON_WAREHOUSE_CHANGED => 'Order moved to another warehouse',
            self::REASON_LINK_CHANGED => 'SKU link changed',
            self::REASON_CORRECTION => 'Correction',
            self::REASON_RELEASED => 'Given back',
        ];
    }

    public function reasonLabel(): string
    {
        return self::reasonLabels()[(string) $this->reason] ?? (string) $this->reason;
    }
}
