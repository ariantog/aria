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

        if (! Schema::hasColumn('marketplace_channel_orders', 'return_excluded_line_keys')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->json('return_excluded_line_keys')->nullable()->after('return_verify_note');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'return_excluded_line_keys')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table) {
                $table->dropColumn('return_excluded_line_keys');
            });
        }
    }
};