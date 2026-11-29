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
            ['command' => 'app:tiktok-shop-auto-link-items'],
            [
                'name' => 'TikTok Shop Auto Link Items',
                'frequency' => 'hourly',
                'active' => true,
                'description' => 'Searches TikTok Partner product API for unlinked SKUs (exact seller_sku). Up to 50 SKUs per run, ~200 API calls/hour cap; stock required in TikTok-mapped warehouses.',
            ]
        );
    }

    public function down(): void
    {
        if (! Schema::hasTable('scheduled_tasks')) {
            return;
        }

        ScheduledTask::query()->where('command', 'app:tiktok-shop-auto-link-items')->delete();
    }
};