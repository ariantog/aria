<?php

use App\Services\Marketplace\OmnichannelReturnQueueStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Returns page: stores on each order which Returns tab it is in (pending_verification, verified, posted,
 * dismissed, or NULL when it is not on the page), with an index that reads one tab's newest rows and counts
 * a tab without going through the rest of the table.
 *
 * Adds one nullable column and one index, then fills the column for the orders that exist (a few seconds,
 * read-only except for this column). Safe to run again: `php artisan omnichannel:refresh-return-queue` does
 * the same fill.
 */
return new class extends Migration
{
    private const TABLE = 'marketplace_channel_orders';

    private const COLUMN = 'return_queue_status';

    private const INDEX = 'mco_return_queue_last_ev_idx';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if (! Schema::hasColumn(self::TABLE, self::COLUMN)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->string(self::COLUMN, 24)->nullable();
            });
        }

        if (Schema::hasColumn(self::TABLE, 'last_event_at') && ! Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->index([self::COLUMN, 'last_event_at'], self::INDEX);
            });
        }

        app(OmnichannelReturnQueueStatus::class)->rebuildAll();
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if (Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropIndex(self::INDEX);
            });
        }

        if (Schema::hasColumn(self::TABLE, self::COLUMN)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropColumn(self::COLUMN);
            });
        }
    }
};
