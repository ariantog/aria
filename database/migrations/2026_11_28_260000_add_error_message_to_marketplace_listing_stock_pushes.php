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
            if (! Schema::hasColumn('marketplace_listing_stock_pushes', 'error_message')) {
                $table->text('error_message')->nullable()->after('response_snippet');
            }
        });
    }

    public function down(): void
    {
        // Live prod table — additive only; do not drop columns on rollback.
    }
};