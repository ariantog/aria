<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        if (! Schema::hasColumn('marketplace_channel_orders', 'fulfilment_warehouse_frozen_at')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->timestamp('fulfilment_warehouse_frozen_at')->nullable()->after('warehouse_relocation_log');
            });
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'fulfilment_warehouse_frozen_at')
            && Schema::hasColumn('marketplace_channel_orders', 'aria_warehouse_id')) {
            $now = now();
            DB::table('marketplace_channel_orders')
                ->where('channel', 'shopee')
                ->where('aria_warehouse_id', '>', 0)
                ->whereNull('fulfilment_warehouse_frozen_at')
                ->orderBy('id')
                ->lazyById()
                ->each(function (object $row) use ($now): void {
                    $frozenAt = $row->detail_enriched_at ?? $row->updated_at ?? $now;
                    DB::table('marketplace_channel_orders')
                        ->where('id', $row->id)
                        ->update(['fulfilment_warehouse_frozen_at' => $frozenAt]);
                });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'fulfilment_warehouse_frozen_at')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dropColumn('fulfilment_warehouse_frozen_at');
            });
        }
    }
};