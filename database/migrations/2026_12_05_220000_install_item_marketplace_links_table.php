<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('item_marketplace_links')) {
            Schema::create('item_marketplace_links', function (Blueprint $table) {
                $table->id();
                $table->string('channel', 16);
                $table->string('shop_ref', 64)->default('');
                $table->unsignedBigInteger('shopee_item_id')->default(0);
                $table->unsignedBigInteger('shopee_model_id')->default(0);
                $table->string('tiktok_shop_product_id', 64)->default('');
                $table->string('tiktok_shop_sku_id', 64)->default('');
                $table->unsignedInteger('item_id');
                $table->string('label', 128)->nullable();
                $table->string('link_type', 32)->default('simple');
                $table->timestamps();

                $table->unique(
                    [
                        'channel',
                        'shop_ref',
                        'shopee_item_id',
                        'shopee_model_id',
                        'tiktok_shop_product_id',
                        'tiktok_shop_sku_id',
                    ],
                    'iml_ext_pair_uq',
                );
                $table->index('item_id', 'iml_item_id_idx');
            });
        }

        $this->backfillFromItems();
    }

    public function down(): void
    {
        if (Schema::hasTable('item_marketplace_links')) {
            Schema::dropIfExists('item_marketplace_links');
        }
    }

    private function backfillFromItems(): void
    {
        if (! Schema::hasTable('items') || ! Schema::hasTable('item_marketplace_links')) {
            return;
        }

        $now = now();

        if (Schema::hasColumn('items', 'shopee_item_id') && Schema::hasColumn('items', 'shopee_model_id')) {
            DB::table('items')
                ->select(['id', 'shopee_item_id', 'shopee_model_id'])
                ->where('shopee_item_id', '>', 0)
                ->where('shopee_model_id', '>', 0)
                ->orderBy('id')
                ->chunkById(500, function ($rows) use ($now) {
                    $inserts = [];
                    foreach ($rows as $row) {
                        $inserts[] = [
                            'channel' => 'shopee',
                            'shop_ref' => '',
                            'shopee_item_id' => (int) $row->shopee_item_id,
                            'shopee_model_id' => (int) $row->shopee_model_id,
                            'tiktok_shop_product_id' => '',
                            'tiktok_shop_sku_id' => '',
                            'item_id' => (int) $row->id,
                            'label' => null,
                            'link_type' => 'simple',
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }
                    if ($inserts !== []) {
                        DB::table('item_marketplace_links')->insertOrIgnore($inserts);
                    }
                });
        }

        if (Schema::hasColumn('items', 'tiktok_shop_product_id') && Schema::hasColumn('items', 'tiktok_shop_sku_id')) {
            DB::table('items')
                ->select(['id', 'tiktok_shop_product_id', 'tiktok_shop_sku_id'])
                ->whereNotNull('tiktok_shop_product_id')
                ->where('tiktok_shop_product_id', '!=', '')
                ->whereNotNull('tiktok_shop_sku_id')
                ->where('tiktok_shop_sku_id', '!=', '')
                ->orderBy('id')
                ->chunkById(500, function ($rows) use ($now) {
                    $inserts = [];
                    foreach ($rows as $row) {
                        $inserts[] = [
                            'channel' => 'tiktok',
                            'shop_ref' => '',
                            'shopee_item_id' => 0,
                            'shopee_model_id' => 0,
                            'tiktok_shop_product_id' => (string) $row->tiktok_shop_product_id,
                            'tiktok_shop_sku_id' => (string) $row->tiktok_shop_sku_id,
                            'item_id' => (int) $row->id,
                            'label' => null,
                            'link_type' => 'simple',
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }
                    if ($inserts !== []) {
                        DB::table('item_marketplace_links')->insertOrIgnore($inserts);
                    }
                });
        }
    }
};