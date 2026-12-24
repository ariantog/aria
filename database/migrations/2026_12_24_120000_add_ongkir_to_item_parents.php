<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('item_parents') || Schema::hasColumn('item_parents', 'ongkir')) {
            return;
        }

        Schema::table('item_parents', function (Blueprint $table) {
            $table->decimal('ongkir', 20, 2)->default(0)->after('cost_cnh');
        });
    }

    public function down(): void
    {
        // Live production tables — do not drop columns.
    }
};