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

        if (! Schema::hasColumn('marketplace_channel_orders', 'detail_enriched_at')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dateTime('detail_enriched_at')->nullable()->after('aria_warehouse_id');
            });
        }

        if (! Schema::hasColumn('marketplace_channel_orders', 'detail_enrich_error')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->string('detail_enrich_error', 255)->nullable()->default(null)->after('detail_enriched_at');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'detail_enrich_error')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dropColumn('detail_enrich_error');
            });
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'detail_enriched_at')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dropColumn('detail_enriched_at');
            });
        }
    }
};