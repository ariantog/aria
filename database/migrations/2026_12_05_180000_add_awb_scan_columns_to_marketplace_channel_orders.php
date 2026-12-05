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

        if (! Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dateTime('awb_scanned_at')->nullable();
            });
        }

        if (! Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_by')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->unsignedInteger('awb_scanned_by')->nullable();
                $table->index('awb_scanned_by', 'mkt_ch_ord_awb_scan_by_idx');
            });
        }

        if (! Schema::hasColumn('marketplace_channel_orders', 'tracking_number')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->string('tracking_number', 128)->nullable();
                $table->index('tracking_number', 'mkt_ch_ord_tracking_num_idx');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'tracking_number')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dropIndex('mkt_ch_ord_tracking_num_idx');
                $table->dropColumn('tracking_number');
            });
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_by')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dropIndex('mkt_ch_ord_awb_scan_by_idx');
                $table->dropColumn('awb_scanned_by');
            });
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dropColumn('awb_scanned_at');
            });
        }
    }
};