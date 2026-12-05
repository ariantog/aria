<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('marketplace_on_order_pending_lines')) {
            return;
        }

        Schema::create('marketplace_on_order_pending_lines', function (Blueprint $table) {
            $table->id();
            $table->string('channel', 16);
            $table->string('order_ref', 64);
            $table->unsignedInteger('aria_warehouse_id');
            $table->unsignedBigInteger('shopee_item_id')->default(0);
            $table->unsignedBigInteger('shopee_model_id')->default(0);
            $table->string('tiktok_shop_product_id', 64)->default('');
            $table->string('tiktok_shop_sku_id', 64)->default('');
            $table->string('seller_sku', 128)->default('');
            $table->decimal('qty', 14, 2)->default(0);
            $table->unsignedInteger('item_id')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->unique(
                [
                    'channel',
                    'order_ref',
                    'aria_warehouse_id',
                    'shopee_item_id',
                    'shopee_model_id',
                    'tiktok_shop_product_id',
                    'tiktok_shop_sku_id',
                    'seller_sku',
                ],
                'mkt_ood_pend_uq',
            );
            $table->index(['channel', 'order_ref', 'resolved_at'], 'mkt_ood_pend_ord_idx');
            $table->index(['shopee_item_id', 'shopee_model_id', 'resolved_at'], 'mkt_ood_pend_shp_idx');
            $table->index(['tiktok_shop_product_id', 'tiktok_shop_sku_id', 'resolved_at'], 'mkt_ood_pend_tts_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('marketplace_on_order_pending_lines')) {
            Schema::dropIfExists('marketplace_on_order_pending_lines');
        }
    }
};