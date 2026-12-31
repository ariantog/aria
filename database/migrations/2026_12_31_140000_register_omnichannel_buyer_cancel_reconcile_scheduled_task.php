<?php

use App\Models\ScheduledTask;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('scheduled_tasks')) {
            return;
        }

        // Until now only in ScheduledTaskSeeder; production gets cron tasks through migrations.
        // firstOrCreate: never overwrite an operator's active / frequency choice on re-run.
        ScheduledTask::query()->firstOrCreate(
            ['command' => 'app:reconcile-omnichannel-buyer-cancel --limit=40'],
            [
                'name' => 'Omnichannel reconcile buyer cancel vs marketplace',
                'frequency' => 'everyThirtyMinutes',
                'active' => true,
                'description' => 'Polls Shopee/TikTok get_order_detail for Request Batal rows (IN_CANCEL / request_cancel workflow) and aligns Aria to Dibatalkan + releases on_order when marketplace is already terminal cancelled — no Terima pembatalan click required.',
            ]
        );
    }

    public function down(): void
    {
        // Additive only — leave the scheduled task row in place.
    }
};
