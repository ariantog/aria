<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * qty_moved = units of this reservation that were already taken out of warehouse_item.quantity.
 *
 * Existing rows default to 0 (reserved under the old rule: on_order only, quantity untouched).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('marketplace_on_order_reservations')
            || Schema::hasColumn('marketplace_on_order_reservations', 'qty_moved')) {
            return;
        }

        Schema::table('marketplace_on_order_reservations', function (Blueprint $table) {
            $table->decimal('qty_moved', 14, 2)->default(0)->after('qty');
        });
    }

    public function down(): void
    {
        // Additive column only; never dropped automatically (it records stock taken out of quantity).
    }
};
