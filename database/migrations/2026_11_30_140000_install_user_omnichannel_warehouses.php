<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        (require __DIR__.'/2026_11_30_140000_add_omnichannel_warehouse_scope_to_users.php')->up();
    }

    public function down(): void
    {
        (require __DIR__.'/2026_11_30_140000_add_omnichannel_warehouse_scope_to_users.php')->down();
    }
};