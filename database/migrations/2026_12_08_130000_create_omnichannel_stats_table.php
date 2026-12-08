<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('omnichannel_stats')) {
            return;
        }

        Schema::create('omnichannel_stats', function (Blueprint $table) {
            $table->id();
            $table->string('channel', 20)->default('all');
            $table->unsignedInteger('warehouse_id')->default(0);
            $table->string('shop_ref', 255)->default('');
            $table->string('order_ref', 255)->default('');
            $table->date('date_from')->nullable();
            $table->date('date_to')->nullable();
            $table->string('stat_code', 32);
            $table->unsignedInteger('count')->default(0);
            $table->timestamp('refreshed_at')->useCurrent();
            $table->unique(
                ['channel', 'warehouse_id', 'shop_ref', 'order_ref', 'date_from', 'date_to', 'stat_code'],
                'omni_stats_scope_stat_uq',
            );
            $table->index(['channel', 'refreshed_at'], 'omni_stats_ch_refreshed_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('omnichannel_stats');
    }
};