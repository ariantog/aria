<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('items')) {
            return;
        }

        if (Schema::hasColumn('items', 'shopee_item_id')
            && Schema::hasColumn('items', 'shopee_model_id')
            && ! $this->indexExists('items_shopee_link_idx')) {
            Schema::table('items', function (Blueprint $table) {
                $table->index(['shopee_item_id', 'shopee_model_id'], 'items_shopee_link_idx');
            });
        }

        if (Schema::hasColumn('items', 'tiktok_shop_product_id')
            && Schema::hasColumn('items', 'tiktok_shop_sku_id')
            && ! $this->indexExists('items_tts_link_idx')) {
            Schema::table('items', function (Blueprint $table) {
                $table->index(['tiktok_shop_product_id', 'tiktok_shop_sku_id'], 'items_tts_link_idx');
            });
        }

        if (Schema::hasColumn('items', 'jubelio_item_id')
            && ! $this->indexExists('items_jubelio_item_idx')) {
            Schema::table('items', function (Blueprint $table) {
                $table->index('jubelio_item_id', 'items_jubelio_item_idx');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('items')) {
            return;
        }

        Schema::table('items', function (Blueprint $table) {
            if ($this->indexExists('items_shopee_link_idx')) {
                $table->dropIndex('items_shopee_link_idx');
            }
            if ($this->indexExists('items_tts_link_idx')) {
                $table->dropIndex('items_tts_link_idx');
            }
            if ($this->indexExists('items_jubelio_item_idx')) {
                $table->dropIndex('items_jubelio_item_idx');
            }
        });
    }

    private function indexExists(string $name): bool
    {
        foreach (Schema::getIndexes('items') as $index) {
            if (($index['name'] ?? '') === $name) {
                return true;
            }
        }

        return false;
    }
};