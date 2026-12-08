<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('omnichannel_orders_dashboard_snapshots')) {
            return;
        }

        Schema::create('omnichannel_orders_dashboard_snapshots', function (Blueprint $table) {
            $table->string('fingerprint', 32)->primary();
            $table->string('channel', 20)->default('all');
            $table->unsignedInteger('warehouse_id')->default(0);
            $table->string('shop_ref', 255)->nullable();
            $table->string('order_ref', 255)->nullable();
            $table->date('date_from')->nullable();
            $table->date('date_to')->nullable();
            $table->json('bucket_counts');
            $table->timestamp('computed_at')->useCurrent();
            $table->index(['channel', 'computed_at'], 'omni_dash_snap_ch_computed_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('omnichannel_orders_dashboard_snapshots');
    }
};