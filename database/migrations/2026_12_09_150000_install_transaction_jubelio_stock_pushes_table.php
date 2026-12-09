<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('transaction_jubelio_stock_pushes')) {
            return;
        }

        Schema::create('transaction_jubelio_stock_pushes', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('transaction_id');
            $table->unsignedTinyInteger('side');
            $table->unsignedInteger('warehouse_id');
            $table->string('order_ref', 128)->default('');
            $table->string('outcome', 32);
            $table->text('error_message')->nullable();
            $table->unsignedInteger('jubelio_reference_id')->nullable();
            $table->unsignedInteger('pushed_by')->nullable();
            $table->timestamp('pushed_at')->nullable();
            $table->timestamps();

            $table->index(['transaction_id', 'side'], 'txn_jub_push_txn_side_idx');
            $table->index(['order_ref'], 'txn_jub_push_ordref_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('transaction_jubelio_stock_pushes')) {
            Schema::dropIfExists('transaction_jubelio_stock_pushes');
        }
    }
};