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

        if (! Schema::hasColumn('marketplace_channel_orders', 'shopee_shipping_parameter_snapshot')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->json('shopee_shipping_parameter_snapshot')->nullable()->after('warehouse_relocation_log');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'shopee_shipping_parameter_snapshot')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dropColumn('shopee_shipping_parameter_snapshot');
            });
        }
    }
};