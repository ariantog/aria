<?php

use App\Support\ProductionMysqlCompat;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! ProductionMysqlCompat::isMysql()) {
            return;
        }

        if (! Schema::hasTable('customers') || ! Schema::hasColumn('customers', 'memberId')) {
            return;
        }

        ProductionMysqlCompat::alterTable('customers', function () {
            DB::statement("ALTER TABLE `customers` MODIFY `memberId` varchar(32) NOT NULL DEFAULT ''");
        });
    }

    public function down(): void
    {
        // Irreversible — memberId is deprecated; default stays empty.
    }
};