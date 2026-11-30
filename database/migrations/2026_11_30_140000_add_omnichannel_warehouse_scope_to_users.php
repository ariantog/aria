<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'all_omnichannel_warehouses')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('all_omnichannel_warehouses')->default(true)->after('location_id');
            });
        }

        if (! Schema::hasTable('user_omnichannel_warehouses')) {
            Schema::create('user_omnichannel_warehouses', function (Blueprint $table) {
                $table->unsignedInteger('user_id');
                $table->unsignedInteger('warehouse_id');
                $table->timestamps();

                $table->primary(['user_id', 'warehouse_id'], 'user_omni_wh_pk');
                $table->index('warehouse_id', 'user_omni_wh_wh_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('user_omnichannel_warehouses')) {
            Schema::dropIfExists('user_omnichannel_warehouses');
        }

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'all_omnichannel_warehouses')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('all_omnichannel_warehouses');
            });
        }
    }
};