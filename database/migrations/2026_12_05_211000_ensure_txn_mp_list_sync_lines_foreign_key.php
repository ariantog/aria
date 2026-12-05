<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Production repair: install migration may have created runs before FK errno 1059 on lines.
 */
return new class extends Migration
{
    private const LINES_TABLE = 'transaction_marketplace_listing_sync_run_lines';

    private const RUNS_TABLE = 'transaction_marketplace_listing_sync_runs';

    private const SHORT_FK = 'txn_mp_list_sync_lines_run_fk';

    private const LONG_FK = 'transaction_marketplace_listing_sync_run_lines_sync_run_id_foreign';

    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'mysql') {
            return;
        }

        if (! Schema::hasTable(self::RUNS_TABLE) || ! Schema::hasTable(self::LINES_TABLE)) {
            $this->createLinesTableIfRunsExistButLinesMissing();

            return;
        }

        if (! Schema::hasColumn(self::LINES_TABLE, 'sync_run_id')) {
            return;
        }

        $this->dropForeignKeyIfExists(self::LONG_FK);

        if ($this->foreignKeyExists(self::SHORT_FK)) {
            return;
        }

        Schema::table(self::LINES_TABLE, function (Blueprint $table) {
            $table->foreign('sync_run_id', self::SHORT_FK)
                ->references('id')
                ->on(self::RUNS_TABLE)
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        // Forward-only — FK name fix for production.
    }

    private function createLinesTableIfRunsExistButLinesMissing(): void
    {
        if (! Schema::hasTable(self::RUNS_TABLE) || Schema::hasTable(self::LINES_TABLE)) {
            return;
        }

        Schema::create(self::LINES_TABLE, function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sync_run_id');
            $table->unsignedInteger('item_id');
            $table->string('item_code', 64)->default('');
            $table->string('channel', 16)->default('');
            $table->string('outcome', 32);
            $table->text('detail')->nullable();
            $table->unsignedBigInteger('listing_push_id')->nullable();
            $table->timestamps();

            $table->index(['sync_run_id', 'outcome'], 'txn_mp_list_sync_ln_run_idx');
            $table->index(['item_id', 'channel'], 'txn_mp_list_sync_ln_item_idx');

            $table->foreign('sync_run_id', self::SHORT_FK)
                ->references('id')
                ->on(self::RUNS_TABLE)
                ->cascadeOnDelete();
        });
    }

    private function foreignKeyExists(string $constraint): bool
    {
        return DB::selectOne(
            'SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = ?',
            [self::LINES_TABLE, $constraint, 'FOREIGN KEY'],
        ) !== null;
    }

    private function dropForeignKeyIfExists(string $constraint): void
    {
        if (! $this->foreignKeyExists($constraint)) {
            return;
        }

        DB::statement('ALTER TABLE `'.self::LINES_TABLE.'` DROP FOREIGN KEY `'.$constraint.'`');
    }
};