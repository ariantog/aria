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

        ScheduledTask::query()
            ->where('command', 'omnichannel:post-shipped-orders --returns')
            ->update([
                'active' => false,
                'name' => 'Omnichannel post marketplace returns (disabled)',
                'description' => 'Deprecated — do not enable. RETURN stock posts only via Omnichannel → Returns → Verify. CLI: omnichannel:post-shipped-orders --returns --dry-run for shadow harness.',
            ]);
    }

    public function down(): void
    {
        // Intentionally no-op: do not re-enable batch RETURN cron.
    }
};