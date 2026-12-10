<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        if (! Schema::hasColumn('marketplace_channel_orders', 'warehouse_relocation_log')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->json('warehouse_relocation_log')->nullable()->after('aria_warehouse_id');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'warehouse_relocation_log')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dropColumn('warehouse_relocation_log');
            });
        }
    }
};