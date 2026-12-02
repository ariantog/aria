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
            if (! Schema::hasColumn('marketplace_channel_orders', 'ops_bucket_code')) {
                $table->string('ops_bucket_code', 32)->nullable();
            }
            if (! Schema::hasColumn('marketplace_channel_orders', 'native_marketplace_posted')) {
                $table->boolean('native_marketplace_posted')->default(false);
            }
            if (! Schema::hasColumn('marketplace_channel_orders', 'post_sell_kpi_eligible')) {
                $table->boolean('post_sell_kpi_eligible')->default(false);
            }
            if (! Schema::hasColumn('marketplace_channel_orders', 'post_sell_kpi_error')) {
                $table->boolean('post_sell_kpi_error')->default(false);
            }
        });

        if (
            Schema::hasColumn('marketplace_channel_orders', 'channel')
            && Schema::hasColumn('marketplace_channel_orders', 'ops_bucket_code')
        ) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table): void {
                $table->index(['channel', 'ops_bucket_code'], 'mco_ops_bucket_code_idx');
            });
        }

        if (
            Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')
            && Schema::hasColumn('marketplace_channel_orders', 'native_marketplace_posted')
        ) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table): void {
                $table->index(
                    [
                        'post_sell_shipped',
                        'native_marketplace_posted',
                        'post_sell_kpi_eligible',
                        'post_sell_kpi_error',
                    ],
                    'mco_post_sell_kpi_flags_idx',
                );
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'ops_bucket_code')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table): void {
                $table->dropIndex('mco_ops_bucket_code_idx');
            });
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')) {
            Schema::table('marketplace_channel_orders', function (Blueprint $table): void {
                $table->dropIndex('mco_post_sell_kpi_flags_idx');
            });
        }

        Schema::table('marketplace_channel_orders', function (Blueprint $table): void {
            foreach ([
                'post_sell_kpi_error',
                'post_sell_kpi_eligible',
                'native_marketplace_posted',
                'ops_bucket_code',
            ] as $column) {
                if (Schema::hasColumn('marketplace_channel_orders', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};