<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('marketplace_reconciled_orders')) {
            return;
        }

        Schema::create('marketplace_reconciled_orders', function (Blueprint $table) {
            $table->increments('id');
            $table->string('channel', 32);
            $table->string('shop_ref', 64)->nullable();
            $table->string('order_ref', 128);
            $table->string('order_status_at_detect', 64)->nullable();
            $table->timestamp('platform_created_at')->nullable();
            $table->timestamp('platform_update_at')->nullable();
            $table->timestamp('detected_at')->nullable();
            $table->timestamp('ingested_at');
            $table->unsignedBigInteger('aria_channel_order_id')->nullable();
            $table->timestamp('aria_order_first_received_at')->nullable();
            $table->string('ingest_via', 16);
            $table->string('reconcile_run_id', 36)->nullable();
            $table->unsignedInteger('missed_push_gap_id')->nullable();
            $table->timestamps();

            $table->unique(['channel', 'order_ref'], 'mkt_reconciled_ord_ch_ord_uq');
            $table->index(['ingested_at', 'channel'], 'mkt_reconciled_ord_ing_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('marketplace_reconciled_orders')) {
            return;
        }

        Schema::dropIfExists('marketplace_reconciled_orders');
    }
};
