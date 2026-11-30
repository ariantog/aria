<?php

use App\Models\OmnichannelSetting;
use App\Services\Marketplace\OmnichannelSettingStore;
use Database\Seeders\OmnichannelSettingSeeder;

it('seeds post_sell_gate shipped when unset', function () {
    OmnichannelSetting::query()->where('key', OmnichannelSettingStore::KEY_POST_SELL_GATE)->delete();

    $this->seed(OmnichannelSettingSeeder::class);

    $store = app(OmnichannelSettingStore::class);
    expect($store->getString(OmnichannelSettingStore::KEY_POST_SELL_GATE))->toBe('shipped')
        ->and($store->resolvePostSellGate())->toBe('shipped');
});

it('does not overwrite existing post_sell_gate on seed', function () {
    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_POST_SELL_GATE,
        OmnichannelSettingStore::POST_SELL_GATE_AWB_PRINTED,
    );

    $this->seed(OmnichannelSettingSeeder::class);

    $store = app(OmnichannelSettingStore::class);
    expect($store->getString(OmnichannelSettingStore::KEY_POST_SELL_GATE))->toBe('awb_printed')
        ->and($store->resolvePostSellGate())->toBe('awb_printed');
});

it('seedPostSellGateShippedIfUnset is idempotent', function () {
    OmnichannelSetting::query()->where('key', OmnichannelSettingStore::KEY_POST_SELL_GATE)->delete();

    $store = app(OmnichannelSettingStore::class);
    expect($store->seedPostSellGateShippedIfUnset())->toBeTrue()
        ->and($store->seedPostSellGateShippedIfUnset())->toBeFalse();
});