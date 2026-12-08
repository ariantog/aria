<?php

use App\Models\ScheduledTask;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('omnichannel_orders_dashboard_snapshots')) {
            Schema::drop('omnichannel_orders_dashboard_snapshots');
        }

        if (Schema::hasTable('scheduled_tasks')) {
            ScheduledTask::query()->where('command', 'omnichannel:refresh-dashboard-snapshots')->update([
                'name' => 'Omnichannel refresh ops bucket stats',
                'description' => 'Recomputes omnichannel_stats ops-bucket stat cards (default landing + 7-day Semua window, per channel). HTTP serves last stats (up to ~5 min stale) without synchronous COUNT scans.',
            ]);
        }
    }

    public function down(): void
    {
        // Snapshot table was L12-only; restore via 2026_12_08_120000 if ever needed.
    }
};