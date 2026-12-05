<?php

use App\Models\ScheduledTask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('registers omnichannel enrich channel orders cron via migration on existing scheduled_tasks table', function () {
    expect(Schema::hasTable('scheduled_tasks'))->toBeTrue();

    ScheduledTask::query()->where('command', 'omnichannel:enrich-channel-orders --limit=30')->delete();

    DB::table('migrations')->where('migration', '2026_12_04_160000_register_omnichannel_enrich_channel_orders_scheduled_task')->delete();

    $this->artisan('migrate', [
        '--path' => 'database/migrations/2026_12_04_160000_register_omnichannel_enrich_channel_orders_scheduled_task.php',
    ])->assertSuccessful();

    $row = ScheduledTask::query()->where('command', 'omnichannel:enrich-channel-orders --limit=30')->first();

    expect($row)->not->toBeNull()
        ->and($row->name)->toBe('Omnichannel enrich channel orders')
        ->and($row->frequency)->toBe('everyFiveMinutes')
        ->and($row->active)->toBeTrue();
});

it('bumps omnichannel enrich cron limit from 30 to 60 on existing scheduled_tasks row', function () {
    ScheduledTask::query()->whereIn('command', [
        'omnichannel:enrich-channel-orders --limit=30',
        'omnichannel:enrich-channel-orders --limit=60',
    ])->delete();

    ScheduledTask::query()->create([
        'name' => 'Omnichannel enrich channel orders',
        'command' => 'omnichannel:enrich-channel-orders --limit=30',
        'frequency' => 'everyFiveMinutes',
        'active' => true,
        'description' => 'legacy',
    ]);

    DB::table('migrations')->where('migration', '2026_12_05_120000_bump_omnichannel_enrich_channel_orders_cron_limit')->delete();

    $this->artisan('migrate', [
        '--path' => 'database/migrations/2026_12_05_120000_bump_omnichannel_enrich_channel_orders_cron_limit.php',
    ])->assertSuccessful();

    expect(ScheduledTask::query()->where('command', 'omnichannel:enrich-channel-orders --limit=30')->exists())->toBeFalse();

    $row = ScheduledTask::query()->where('command', 'omnichannel:enrich-channel-orders --limit=60')->first();

    expect($row)->not->toBeNull()
        ->and($row->frequency)->toBe('everyFiveMinutes')
        ->and($row->active)->toBeTrue()
        ->and($row->description)->toContain('--limit=60');
});