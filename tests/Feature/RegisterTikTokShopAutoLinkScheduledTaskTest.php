<?php

use App\Models\ScheduledTask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('registers tiktok auto link cron via migration on existing scheduled_tasks table', function () {
    expect(Schema::hasTable('scheduled_tasks'))->toBeTrue();

    ScheduledTask::query()->where('command', 'app:tiktok-shop-auto-link-items')->delete();

    DB::table('migrations')->where('migration', '2026_11_29_110000_register_tiktok_shop_auto_link_scheduled_task')->delete();

    $this->artisan('migrate', [
        '--path' => 'database/migrations/2026_11_29_110000_register_tiktok_shop_auto_link_scheduled_task.php',
    ])->assertSuccessful();

    $row = ScheduledTask::query()->where('command', 'app:tiktok-shop-auto-link-items')->first();

    expect($row)->not->toBeNull()
        ->and($row->name)->toBe('TikTok Shop Auto Link Items')
        ->and($row->frequency)->toBe('hourly')
        ->and($row->active)->toBeTrue();
});