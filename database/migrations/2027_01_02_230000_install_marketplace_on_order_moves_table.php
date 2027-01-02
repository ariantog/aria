<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * History of reserved units: one line each time a marketplace order takes units out of
 * warehouse_item.quantity or gives them back (written by MarketplaceOnOrderQtyMover).
 *
 * Append-only. Nothing reads this table to decide stock: quantity and on_order are written exactly as
 * before. A reservation row is deleted when its order is sold or cancelled, so the order and the stock
 * row are copied onto every line.
 *
 * - units: + taken out of quantity, − given back to quantity.
 * - quantity_before / quantity_after: warehouse_item.quantity, read under the stock row lock.
 * - held_before / held_after: units THIS order line held out of quantity (its qty_moved), read under
 *   the reservation row lock. These are not warehouse_item.on_order: that column is still recalculated
 *   from the reservations after each change and also counts units an order wants but could not take.
 *
 * New table only, no existing table or data is changed.
 */
return new class extends Migration
{
    private const TABLE = 'marketplace_on_order_moves';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('reservation_id')->nullable();
            $table->string('channel', 16)->default('');
            $table->string('order_ref', 64)->default('');
            $table->unsignedInteger('warehouse_id')->default(0);
            $table->unsignedInteger('item_id')->default(0);
            $table->decimal('units', 14, 2)->default(0);
            $table->string('reason', 32)->default('');
            $table->decimal('quantity_before', 14, 2)->nullable();
            $table->decimal('quantity_after', 14, 2)->nullable();
            $table->decimal('held_before', 14, 2)->default(0);
            $table->decimal('held_after', 14, 2)->default(0);
            // Legacy ids are INT(11); no FK (transactions is partitioned, cron users can be negative).
            $table->integer('transaction_id')->nullable();
            $table->integer('user_id')->nullable();
            $table->dateTime('created_at')->nullable();

            $table->index(['item_id', 'id'], 'mkt_ood_mov_item_idx');
            $table->index(['warehouse_id', 'item_id', 'id'], 'mkt_ood_mov_pair_idx');
            $table->index(['reservation_id', 'id'], 'mkt_ood_mov_res_idx');
            $table->index(['channel', 'order_ref'], 'mkt_ood_mov_order_idx');
            $table->index('created_at', 'mkt_ood_mov_created_idx');
        });
    }

    public function down(): void
    {
        // History is never dropped automatically.
    }
};
