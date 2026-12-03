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
            ['command' => 'shopee:flexi-post-escrow-sells'],
            [
                'name' => 'Shopee FLEXI post escrow sells',
                'frequency' => 'hourly',
                'active' => false,
                'description' => 'Batch scan marketplace_channel_orders for FLEXI shops at COMPLETED and post staging SELL when escrow settled. Requires SHOPEE_FLEXI_AUTO_POST_ESCROW_SELL=true; command no-ops when false.',
            ]
        );
    }

    public function down(): void
    {
        if (! Schema::hasTable('scheduled_tasks')) {
            return;
        }

        ScheduledTask::query()->where('command', 'shopee:flexi-post-escrow-sells')->delete();
    }
};