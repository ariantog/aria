<?php

namespace Database\Seeders;

use App\Services\Marketplace\OmnichannelSettingStore;
use Illuminate\Database\Seeder;

/**
 * Idempotent omnichannel_settings defaults for new installs and bootstrap.
 *
 * Only inserts keys when unset — never overwrites operator-saved values.
 */
class OmnichannelSettingSeeder extends Seeder
{
    public function run(): void
    {
        $store = app(OmnichannelSettingStore::class);
        if (! $store->tableExists()) {
            return;
        }

        if ($store->seedPostSellGateShippedIfUnset()) {
            $this->command?->info('omnichannel_settings.post_sell_gate → shipped (default).');
        }
    }
}