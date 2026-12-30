<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('item_marketplace_links')) {
            return;
        }

        Schema::table('item_marketplace_links', function (Blueprint $table) {
            if (! Schema::hasColumn('item_marketplace_links', 'marketplace_seller_sku')) {
                $table->string('marketplace_seller_sku', 128)->nullable()->after('label');
            }
            if (! Schema::hasColumn('item_marketplace_links', 'marketplace_product_name')) {
                $table->string('marketplace_product_name', 255)->nullable()->after('marketplace_seller_sku');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('item_marketplace_links')) {
            return;
        }

        Schema::table('item_marketplace_links', function (Blueprint $table) {
            if (Schema::hasColumn('item_marketplace_links', 'marketplace_product_name')) {
                $table->dropColumn('marketplace_product_name');
            }
            if (Schema::hasColumn('item_marketplace_links', 'marketplace_seller_sku')) {
                $table->dropColumn('marketplace_seller_sku');
            }
        });
    }
};