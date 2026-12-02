<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Index-only follow-up for marketplace_channel_orders.expected_sell_invoice.
 *
 * Building the index on a large InnoDB table can take several minutes under load; run off-peak.
 * The sell-invoice-exists KPI fast-path works after backfill once the column exists; the index
 * improves filter/join performance when present.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        if (! Schema::hasColumn('marketplace_channel_orders', 'expected_sell_invoice')) {
            return;
        }

        if ($this->indexExists('mco_exp_sell_inv_idx')) {
            return;
        }

        Schema::table('marketplace_channel_orders', function (Blueprint $table) {
            $table->index('expected_sell_invoice', 'mco_exp_sell_inv_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        if (! $this->indexExists('mco_exp_sell_inv_idx')) {
            return;
        }

        Schema::table('marketplace_channel_orders', function (Blueprint $table) {
            $table->dropIndex('mco_exp_sell_inv_idx');
        });
    }

    private function indexExists(string $name): bool
    {
        foreach (Schema::getIndexes('marketplace_channel_orders') as $index) {
            if (($index['name'] ?? '') === $name) {
                return true;
            }
        }

        return false;
    }
};