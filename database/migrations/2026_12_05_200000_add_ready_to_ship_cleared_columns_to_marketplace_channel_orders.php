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

        if (! Schema::hasColumn('marketplace_channel_orders', 'ready_to_ship_cleared_at')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dateTime('ready_to_ship_cleared_at')->nullable();
            });
        }

        if (! Schema::hasColumn('marketplace_channel_orders', 'ready_to_ship_cleared_by')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->unsignedInteger('ready_to_ship_cleared_by')->nullable();
                $table->index('ready_to_ship_cleared_by', 'mkt_ch_ord_rts_clear_by_idx');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'ready_to_ship_cleared_by')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dropIndex('mkt_ch_ord_rts_clear_by_idx');
                $table->dropColumn('ready_to_ship_cleared_by');
            });
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'ready_to_ship_cleared_at')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dropColumn('ready_to_ship_cleared_at');
            });
        }
    }
};