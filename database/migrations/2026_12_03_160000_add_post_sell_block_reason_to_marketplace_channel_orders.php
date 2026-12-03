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

        Schema::table('marketplace_channel_orders', function (Blueprint $table) {
            if (! Schema::hasColumn('marketplace_channel_orders', 'post_sell_block_reason')) {
                $table->string('post_sell_block_reason', 255)->nullable()->after('post_sell_kpi_error');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        Schema::table('marketplace_channel_orders', function (Blueprint $table) {
            if (Schema::hasColumn('marketplace_channel_orders', 'post_sell_block_reason')) {
                $table->dropColumn('post_sell_block_reason');
            }
        });
    }
};