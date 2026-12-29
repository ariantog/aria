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

        if (! Schema::hasColumn('marketplace_channel_orders', 'order_line_qty_total')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->unsignedInteger('order_line_qty_total')->nullable()->default(null);
            });
        }

        if (! Schema::hasColumn('marketplace_channel_orders', 'order_payment_received')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->decimal('order_payment_received', 14, 2)->nullable()->default(null);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'order_payment_received')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dropColumn('order_payment_received');
            });
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'order_line_qty_total')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dropColumn('order_line_qty_total');
            });
        }
    }
};