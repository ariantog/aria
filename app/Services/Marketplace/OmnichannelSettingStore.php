<?php

namespace App\Services\Marketplace;

use App\Models\OmnichannelSetting;
use Illuminate\Support\Facades\Schema;

class OmnichannelSettingStore
{
    public const KEY_SHOPEE_LOW_STOCK_THRESHOLD = 'shopee_low_stock_threshold';

    public const KEY_TOKOPEDIA_STORE_ID = 'tokopedia_store_id';

    public const KEY_TOKOPEDIA_NOTES = 'tokopedia_notes';

    public const KEY_FLEXI_STAGING_WAREHOUSE_ID = 'flexi_staging_warehouse_id';

    public const KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC = 'on_order_cross_channel_listing_sync';

    /** TikTok/Tokopedia listing follow-up after Shopee pickup gudang realign (hook 2). Unset = off. */
    public const KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC_SHOPEE_PICKUP_REALIGN = 'on_order_cross_channel_listing_sync_shopee_pickup_realign';

    public const KEY_FLEXI_STAGING_MOVE_SYNC_JUBELIO = 'flexi_staging_move_sync_jubelio';

    public const KEY_FLEXI_STAGING_MOVE_SYNC_TIKTOK = 'flexi_staging_move_sync_tiktok';

    /** Legacy DB key — return auto-listing removed; value ignored if present. */
    public const KEY_RETURN_VERIFY_BUNDLE_POST_AND_LISTING = 'return_verify_bundle_post_and_listing';

    /** '1' = a new on_order reservation also takes its units out of warehouse_item.quantity. Default off. */
    public const KEY_ON_ORDER_MOVES_QTY = 'on_order_moves_qty';

    public const KEY_POST_SELL_GATE = 'post_sell_gate';

    public const POST_SELL_GATE_SHIPPED = 'shipped';

    public const POST_SELL_GATE_AWB_PRINTED = 'awb_printed';

    public function tableExists(): bool
    {
        return Schema::hasTable('omnichannel_settings');
    }

    public function getString(string $key, ?string $default = null): ?string
    {
        if (! $this->tableExists()) {
            return $default;
        }

        $row = OmnichannelSetting::query()->where('key', $key)->first();

        return $row !== null ? (string) $row->value : $default;
    }

    public function getInt(string $key, int $default = 0): int
    {
        $raw = $this->getString($key, (string) $default);

        return is_numeric($raw) ? (int) $raw : $default;
    }

    public function set(string $key, string $value): void
    {
        if (! $this->tableExists()) {
            return;
        }

        OmnichannelSetting::query()->updateOrCreate(
            ['key' => $key],
            ['value' => $value],
        );
    }

    /**
     * Native SELL always posts on platform shipped (ops AWB print does not control posting).
     */
    public function resolvePostSellGate(): string
    {
        $stored = strtolower(trim((string) $this->getString(self::KEY_POST_SELL_GATE, '')));
        if ($stored === self::POST_SELL_GATE_AWB_PRINTED) {
            $this->set(self::KEY_POST_SELL_GATE, self::POST_SELL_GATE_SHIPPED);
        }

        return self::POST_SELL_GATE_SHIPPED;
    }

    /**
     * Seed maintainer default for native SELL cutover — writes only when key missing or invalid.
     */
    public function seedPostSellGateShippedIfUnset(): bool
    {
        if (! $this->tableExists()) {
            return false;
        }

        $stored = strtolower(trim((string) $this->getString(self::KEY_POST_SELL_GATE, '')));
        if ($stored === self::POST_SELL_GATE_SHIPPED) {
            return false;
        }

        $this->set(self::KEY_POST_SELL_GATE, self::POST_SELL_GATE_SHIPPED);

        return true;
    }
}
