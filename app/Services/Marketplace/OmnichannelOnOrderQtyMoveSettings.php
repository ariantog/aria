<?php

namespace App\Services\Marketplace;

/**
 * Switch for "reserve moves quantity": when on, a new marketplace reservation takes its units out of
 * warehouse_item.quantity (10 → 8) as well as raising on_order (0 → 2).
 *
 * Reads only {@see OmnichannelSettingStore::KEY_ON_ORDER_MOVES_QTY}. Default off when unset or '0'.
 * The switch only controls TAKING units; units already taken are always given back on release,
 * whatever the switch says, so turning it off never strands stock.
 */
class OmnichannelOnOrderQtyMoveSettings
{
    public function __construct(
        private OmnichannelSettingStore $settings,
    ) {}

    public function enabled(): bool
    {
        if (! $this->settings->tableExists()) {
            return false;
        }

        return $this->settings->getString(OmnichannelSettingStore::KEY_ON_ORDER_MOVES_QTY, '0') === '1';
    }
}
