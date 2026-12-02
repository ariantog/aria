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

        if (! Schema::hasColumn('marketplace_channel_orders', 'expected_sell_invoice')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->string('expected_sell_invoice', 96)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'expected_sell_invoice')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dropColumn('expected_sell_invoice');
            });
        }
    }
};