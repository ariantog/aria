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

        // firstOrCreate: never overwrite an operator's active / frequency choice on re-run.
        ScheduledTask::query()->firstOrCreate(
            ['command' => 'omnichannel:retry-listing-pushes'],
            [
                'name' => 'Omnichannel retry failed listing pushes',
                'frequency' => 'everyFiveMinutes',
                'active' => true,
                'description' => 'Retries failed on_order cross-channel listing pushes with Aria\'s current sellable qty (max 3 per shop listing in 24h). Does nothing while the on-order cross-channel listing sync switch is off.',
            ]
        );
    }

    public function down(): void
    {
        // Additive only — leave the scheduled task row in place.
    }
};
