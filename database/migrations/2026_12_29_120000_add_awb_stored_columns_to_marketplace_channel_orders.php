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

        if (! Schema::hasColumn('marketplace_channel_orders', 'awb_stored_path')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->string('awb_stored_path', 255)->nullable();
            });
        }

        if (! Schema::hasColumn('marketplace_channel_orders', 'awb_stored_at')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dateTime('awb_stored_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'awb_stored_at')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dropColumn('awb_stored_at');
            });
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'awb_stored_path')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dropColumn('awb_stored_path');
            });
        }
    }
};