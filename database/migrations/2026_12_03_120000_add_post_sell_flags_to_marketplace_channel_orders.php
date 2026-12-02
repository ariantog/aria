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

        Schema::table('marketplace_channel_orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')) {
                $table->boolean('post_sell_shipped')->default(false);
            }
            if (! Schema::hasColumn('marketplace_channel_orders', 'has_sell_invoice')) {
                $table->boolean('has_sell_invoice')->default(false);
            }
        });

        if (
            Schema::hasColumn('marketplace_channel_orders', 'channel')
            && Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')
            && Schema::hasColumn('marketplace_channel_orders', 'has_sell_invoice')
        ) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table): void {
                $table->index(
                    ['channel', 'post_sell_shipped', 'has_sell_invoice'],
                    'mco_post_sell_flags_idx',
                );
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table): void {
                $table->dropIndex('mco_post_sell_flags_idx');
            });
        }

        Schema::table('marketplace_channel_orders', function (Blueprint $table): void {
            if (Schema::hasColumn('marketplace_channel_orders', 'has_sell_invoice')) {
                $table->dropColumn('has_sell_invoice');
            }
            if (Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')) {
                $table->dropColumn('post_sell_shipped');
            }
        });
    }
};