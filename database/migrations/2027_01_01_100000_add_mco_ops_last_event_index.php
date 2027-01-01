<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Index for the orders page: counts one tab (Siap Proses, Request Batal) and reads its newest rows without
 * going through the rest of the table. The older mco_ops_bucket_code_idx starts with the channel, so it does
 * not help when all channels are shown.
 *
 * Index only, no data is changed.
 */
return new class extends Migration
{
    private const TABLE = 'marketplace_channel_orders';

    private const INDEX = 'mco_ops_last_ev_idx';

    private const COLUMNS = ['ops_bucket_code', 'last_event_at'];

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)
            || ! Schema::hasColumns(self::TABLE, self::COLUMNS)
            || Schema::hasIndex(self::TABLE, self::INDEX)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->index(self::COLUMNS, self::INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasIndex(self::TABLE, self::INDEX)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
        });
    }
};
