<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('transaction_marketplace_listing_sync_runs')) {
            Schema::create('transaction_marketplace_listing_sync_runs', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('transaction_id');
                $table->unsignedTinyInteger('side')->default(1);
                $table->unsignedInteger('warehouse_id')->default(0);
                $table->unsignedInteger('user_id')->nullable();
                $table->string('mode', 32)->default('all');
                $table->string('outcome', 32)->default('pending');
                $table->text('summary_message')->nullable();
                $table->unsignedSmallInteger('pushed_count')->default(0);
                $table->unsignedSmallInteger('skipped_count')->default(0);
                $table->unsignedSmallInteger('failed_count')->default(0);
                $table->timestamps();

                $table->index(['transaction_id', 'side'], 'tx_mkt_lst_sync_tx_side_idx');
                $table->index(['warehouse_id', 'created_at'], 'tx_mkt_lst_sync_wh_idx');
            });
        }

        if (! Schema::hasTable('transaction_marketplace_listing_sync_run_lines')) {
            Schema::create('transaction_marketplace_listing_sync_run_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('sync_run_id')
                    ->constrained('transaction_marketplace_listing_sync_runs')
                    ->cascadeOnDelete();
                $table->unsignedInteger('item_id');
                $table->string('item_code', 64)->default('');
                $table->string('channel', 16)->default('');
                $table->string('outcome', 32);
                $table->text('detail')->nullable();
                $table->unsignedBigInteger('listing_push_id')->nullable();
                $table->timestamps();

                $table->index(['sync_run_id', 'outcome'], 'tx_mkt_lst_sync_ln_run_idx');
                $table->index(['item_id', 'channel'], 'tx_mkt_lst_sync_ln_item_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('transaction_marketplace_listing_sync_run_lines')) {
            Schema::dropIfExists('transaction_marketplace_listing_sync_run_lines');
        }

        if (Schema::hasTable('transaction_marketplace_listing_sync_runs')) {
            Schema::dropIfExists('transaction_marketplace_listing_sync_runs');
        }
    }
};