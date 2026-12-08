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

        ScheduledTask::query()->updateOrCreate(
            ['command' => 'omnichannel:refresh-dashboard-snapshots'],
            [
                'name' => 'Omnichannel refresh orders dashboard snapshots',
                'frequency' => 'everyFiveMinutes',
                'active' => true,
                'description' => 'Recomputes omnichannel_orders_dashboard_snapshots ops-bucket stat cards (default landing + 7-day Semua window, per channel). HTTP serves last snapshot (up to ~5 min stale) without synchronous COUNT scans.',
            ]
        );
    }

    public function down(): void
    {
        if (! Schema::hasTable('scheduled_tasks')) {
            return;
        }

        ScheduledTask::query()->where('command', 'omnichannel:refresh-dashboard-snapshots')->delete();
    }
};