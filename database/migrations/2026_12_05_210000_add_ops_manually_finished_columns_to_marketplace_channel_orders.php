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

        if (! Schema::hasColumn('marketplace_channel_orders', 'ops_manually_finished_at')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dateTime('ops_manually_finished_at')->nullable();
            });
        }

        if (! Schema::hasColumn('marketplace_channel_orders', 'ops_manually_finished_by')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->unsignedInteger('ops_manually_finished_by')->default(0);
                $table->index('ops_manually_finished_by', 'mkt_ch_ord_ops_fin_by_idx');
            });
        }

        if (! Schema::hasColumn('marketplace_channel_orders', 'ops_manually_finished_note')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->string('ops_manually_finished_note', 255)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'ops_manually_finished_note')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dropColumn('ops_manually_finished_note');
            });
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'ops_manually_finished_by')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dropIndex('mkt_ch_ord_ops_fin_by_idx');
                $table->dropColumn('ops_manually_finished_by');
            });
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'ops_manually_finished_at')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dropColumn('ops_manually_finished_at');
            });
        }
    }
};