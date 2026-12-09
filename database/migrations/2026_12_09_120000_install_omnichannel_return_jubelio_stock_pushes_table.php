<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('omnichannel_return_jubelio_stock_pushes')) {
            return;
        }

        Schema::create('omnichannel_return_jubelio_stock_pushes', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('marketplace_channel_order_id');
            $table->unsignedInteger('return_transaction_id');
            $table->string('order_ref', 128)->default('');
            $table->string('outcome', 32);
            $table->text('error_message')->nullable();
            $table->unsignedInteger('jubelio_reference_id')->nullable();
            $table->unsignedInteger('pushed_by')->nullable();
            $table->timestamp('pushed_at')->nullable();
            $table->timestamps();

            $table->index(
                ['marketplace_channel_order_id', 'return_transaction_id'],
                'omn_ret_jub_push_ord_txn_idx',
            );
            $table->index(['order_ref'], 'omn_ret_jub_push_ordref_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('omnichannel_return_jubelio_stock_pushes')) {
            Schema::dropIfExists('omnichannel_return_jubelio_stock_pushes');
        }
    }
};