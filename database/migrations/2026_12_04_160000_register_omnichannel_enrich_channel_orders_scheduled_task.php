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
            ['command' => 'omnichannel:enrich-channel-orders --limit=30'],
            [
                'name' => 'Omnichannel enrich channel orders',
                'frequency' => 'everyFiveMinutes',
                'active' => true,
                'description' => 'Loads Shopee/TikTok order detail for incomplete marketplace_channel_orders (same APIs as shadow refresh and Ambil data). Bounded batch; no sole-shop warehouse fallback.',
            ]
        );
    }

    public function down(): void
    {
        if (! Schema::hasTable('scheduled_tasks')) {
            return;
        }

        ScheduledTask::query()->where('command', 'omnichannel:enrich-channel-orders --limit=30')->delete();
    }
};