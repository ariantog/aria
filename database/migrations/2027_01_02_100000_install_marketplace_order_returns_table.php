<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per return the marketplace opened on an order (TikTok Shop / Tokopedia webhook type 12).
 *
 * TikTok keeps a returned order at COMPLETED and reports the return as an object of its own, so the order
 * row cannot carry it. Webhook events are pruned after 90 days; this table keeps the return until staff
 * verify the parcel on the Returns page.
 *
 * New table only, no existing data is changed.
 */
return new class extends Migration
{
    private const TABLE = 'marketplace_order_returns';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->string('channel', 16);
            $table->string('order_ref', 64);
            $table->string('return_ref', 64);
            $table->string('return_type', 40)->nullable();
            $table->string('return_status', 64)->nullable();
            $table->string('return_role', 32)->nullable();
            $table->dateTime('marketplace_updated_at')->nullable();
            $table->timestamps();

            $table->unique(['channel', 'return_ref'], 'mkt_ord_ret_ref_uq');
            $table->index(['channel', 'order_ref'], 'mkt_ord_ret_order_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            Schema::dropIfExists(self::TABLE);
        }
    }
};
