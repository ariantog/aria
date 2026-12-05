<?php

use App\Models\ScheduledTask;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const OLD_COMMAND = 'omnichannel:enrich-channel-orders --limit=30';

    private const NEW_COMMAND = 'omnichannel:enrich-channel-orders --limit=60';

    private const DESCRIPTION = 'Loads Shopee/TikTok order detail for incomplete marketplace_channel_orders (same APIs as shadow refresh and Ambil data). Serial inline API (~1–2 min/order); default --limit=60 per 5 min tick — raise only if Shopee/TikTok rate limits stay healthy; optional --dispatch to queue jobs when app:process-queue workers are active.';

    public function up(): void
    {
        if (! Schema::hasTable('scheduled_tasks')) {
            return;
        }

        if (ScheduledTask::query()->where('command', self::NEW_COMMAND)->exists()) {
            DB::table('scheduled_tasks')->where('command', self::OLD_COMMAND)->delete();
        } else {
            DB::table('scheduled_tasks')
                ->where('command', self::OLD_COMMAND)
                ->update([
                    'command' => self::NEW_COMMAND,
                    'description' => self::DESCRIPTION,
                ]);
        }

        if (! ScheduledTask::query()->where('command', self::NEW_COMMAND)->exists()) {
            ScheduledTask::query()->updateOrCreate(
                ['command' => self::NEW_COMMAND],
                [
                    'name' => 'Omnichannel enrich channel orders',
                    'frequency' => 'everyFiveMinutes',
                    'active' => true,
                    'description' => self::DESCRIPTION,
                ]
            );
        } elseif (ScheduledTask::query()->where('command', self::NEW_COMMAND)->exists()) {
            DB::table('scheduled_tasks')
                ->where('command', self::NEW_COMMAND)
                ->update(['description' => self::DESCRIPTION]);
        }
    }

    public function down(): void
    {
        // Forward-only — adjust limit in Cron Manager if needed.
    }
};