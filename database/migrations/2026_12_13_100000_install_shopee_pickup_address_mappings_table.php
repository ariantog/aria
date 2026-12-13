<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pickup address_id for AWB ship_order lives on marketplace_warehouse_syncs (per Shopee location row).
 * Drops the short-lived standalone shopee_pickup_address_mappings table if this PR was deployed earlier.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('marketplace_warehouse_syncs')
            && ! Schema::hasColumn('marketplace_warehouse_syncs', 'pickup_address_id')) {
            Schema::table('marketplace_warehouse_syncs', function (Blueprint $table) {
                $table->unsignedInteger('pickup_address_id')->nullable()->after('warehouse_id');
            });
        }

        if (Schema::hasTable('shopee_pickup_address_mappings')
            && Schema::hasTable('marketplace_warehouse_syncs')
            && Schema::hasColumn('marketplace_warehouse_syncs', 'pickup_address_id')) {
            $legacyRows = DB::table('shopee_pickup_address_mappings')->get(['shop_ref', 'warehouse_id', 'pickup_address_id']);
            foreach ($legacyRows as $legacy) {
                DB::table('marketplace_warehouse_syncs')
                    ->where('channel', 'shopee')
                    ->where('shop_ref', (string) $legacy->shop_ref)
                    ->where('warehouse_id', (int) $legacy->warehouse_id)
                    ->update(['pickup_address_id' => (int) $legacy->pickup_address_id]);
            }
            Schema::dropIfExists('shopee_pickup_address_mappings');
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('marketplace_warehouse_syncs')
            && Schema::hasColumn('marketplace_warehouse_syncs', 'pickup_address_id')) {
            Schema::table('marketplace_warehouse_syncs', function (Blueprint $table) {
                $table->dropColumn('pickup_address_id');
            });
        }
    }
};