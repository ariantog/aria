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

        if (! Schema::hasColumn('marketplace_channel_orders', 'shipping_agent')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->string('shipping_agent', 64)->nullable()->default(null);
                $table->index('shipping_agent', 'mco_shipping_agent_idx');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'shipping_agent')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dropIndex('mco_shipping_agent_idx');
                $table->dropColumn('shipping_agent');
            });
        }
    }
};