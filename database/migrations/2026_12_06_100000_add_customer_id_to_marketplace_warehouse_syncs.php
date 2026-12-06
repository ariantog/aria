<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('marketplace_warehouse_syncs')
            && ! Schema::hasColumn('marketplace_warehouse_syncs', 'customer_id')) {
            Schema::table('marketplace_warehouse_syncs', function (Blueprint $table) {
                $table->unsignedInteger('customer_id')->default(0)->after('warehouse_id');
                $table->index(['channel', 'shop_ref', 'customer_id'], 'mkt_wh_sync_ch_shop_cust_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('marketplace_warehouse_syncs')
            && Schema::hasColumn('marketplace_warehouse_syncs', 'customer_id')) {
            Schema::table('marketplace_warehouse_syncs', function (Blueprint $table) {
                $table->dropIndex('mkt_wh_sync_ch_shop_cust_idx');
                $table->dropColumn('customer_id');
            });
        }
    }
};