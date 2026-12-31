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

        if (! Schema::hasColumn('marketplace_channel_orders', 'order_payment_method')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->string('order_payment_method', 64)->nullable()->default(null);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'order_payment_method')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dropColumn('order_payment_method');
            });
        }
    }
};