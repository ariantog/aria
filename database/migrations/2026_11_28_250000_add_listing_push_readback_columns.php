<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('marketplace_listing_stock_pushes')) {
            return;
        }

        Schema::table('marketplace_listing_stock_pushes', function (Blueprint $table) {
            if (! Schema::hasColumn('marketplace_listing_stock_pushes', 'marketplace_qty_before')) {
                $table->integer('marketplace_qty_before')->nullable()->after('requested_qty');
            }
            if (! Schema::hasColumn('marketplace_listing_stock_pushes', 'marketplace_qty_after')) {
                $table->integer('marketplace_qty_after')->nullable()->after('marketplace_qty_before');
            }
            if (! Schema::hasColumn('marketplace_listing_stock_pushes', 'read_at')) {
                $table->timestamp('read_at')->nullable()->after('marketplace_qty_after');
            }
            if (! Schema::hasColumn('marketplace_listing_stock_pushes', 'shopee_push_code')) {
                $table->unsignedSmallInteger('shopee_push_code')->nullable()->after('order_ref');
            }
        });
    }

    public function down(): void
    {
        // Live prod table — additive only; do not drop columns on rollback.
    }
};