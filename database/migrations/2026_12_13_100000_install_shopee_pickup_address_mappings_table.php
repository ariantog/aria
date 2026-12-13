<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('shopee_pickup_address_mappings')) {
            return;
        }

        Schema::create('shopee_pickup_address_mappings', function (Blueprint $table) {
            $table->id();
            $table->string('shop_ref', 64);
            $table->string('shop_name')->default('');
            $table->unsignedInteger('warehouse_id')->default(0);
            $table->unsignedInteger('pickup_address_id')->default(0);
            $table->string('note', 255)->default('');
            $table->timestamps();

            $table->unique(['shop_ref', 'warehouse_id'], 'shopee_pickup_addr_uq');
            $table->index('warehouse_id', 'shopee_pickup_wh_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('shopee_pickup_address_mappings')) {
            Schema::dropIfExists('shopee_pickup_address_mappings');
        }
    }
};