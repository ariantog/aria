<?php

use App\Models\Omnichannel;
use App\Models\ScheduledTask;
use App\Models\User;
use App\Services\Marketplace\OmnichannelPostShippedCronRunService;
use App\Services\PermissionGenerator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    Cache::forget(OmnichannelPostShippedCronRunService::CACHE_KEY);

    config([
        'marketplace.post_sell.enabled' => false,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.batch_size' => 5,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
    ]);
});

function omnichannelPostSellTestLogChannel(): array
{
    $path = storage_path('logs/pest-omnichannel-post-sell.log');
    if (is_file($path)) {
        @unlink($path);
    }

    config(['logging.channels.'.OmnichannelPostShippedCronRunService::LOG_CHANNEL => [
        'driver' => 'single',
        'path' => $path,
        'level' => 'info',
        'replace_placeholders' => true,
    ]]);
    app('log')->forgetChannel(OmnichannelPostShippedCronRunService::LOG_CHANNEL);

    return [
        'path' => $path,
        'cleanup' => static function () use ($path): void {
            if (is_file($path)) {
                @unlink($path);
            }
        },
    ];
}

it('logs tick token on sell dry-run and stores successful last run', function () {
    ['path' => $logPath, 'cleanup' => $cleanup] = omnichannelPostSellTestLogChannel();

    try {
        $exit = Artisan::call('omnichannel:post-shipped-orders', ['--dry-run' => true]);
        expect($exit)->toBe(0);

        expect(is_file($logPath))->toBeTrue();
        $logBody = (string) file_get_contents($logPath);
        expect($logBody)->toContain(OmnichannelPostShippedCronRunService::LOG_MESSAGE)
            ->and($logBody)->toContain('"exit":"success"')
            ->and($logBody)->toContain('"dry_run":true');

        $last = Cache::get(OmnichannelPostShippedCronRunService::CACHE_KEY);
        expect($last)->toBeArray()
            ->and($last['exit'] ?? null)->toBe('success')
            ->and($last['trigger'] ?? null)->toBe('manual')
            ->and($last['path'] ?? null)->toBe('sell');
    } finally {
        $cleanup();
    }
});

it('logs early failure without caching last run snapshot', function () {
    ['path' => $logPath, 'cleanup' => $cleanup] = omnichannelPostSellTestLogChannel();

    try {
        $exit = Artisan::call('omnichannel:post-shipped-orders');
        expect($exit)->toBe(1);

        expect(is_file($logPath))->toBeTrue();
        expect((string) file_get_contents($logPath))
            ->toContain(OmnichannelPostShippedCronRunService::LOG_MESSAGE)
            ->toContain('"exit":"failure"');

        expect(Cache::get(OmnichannelPostShippedCronRunService::CACHE_KEY))->toBeNull();
    } finally {
        $cleanup();
    }
});

it('marks trigger scheduled when dispatch env flag is set', function () {
    $service = app(OmnichannelPostShippedCronRunService::class);
    $_ENV[OmnichannelPostShippedCronRunService::SCHEDULED_DISPATCH_ENV] = '1';
    putenv(OmnichannelPostShippedCronRunService::SCHEDULED_DISPATCH_ENV.'=1');

    try {
        expect($service->detectTrigger(app(\App\Console\Commands\OmnichannelPostShippedOrdersCommand::class)))
            ->toBe('scheduled');
    } finally {
        unset($_ENV[OmnichannelPostShippedCronRunService::SCHEDULED_DISPATCH_ENV]);
        putenv(OmnichannelPostShippedCronRunService::SCHEDULED_DISPATCH_ENV);
    }
});

it('shows post shipped cron card on fulfillment settings tab', function () {
    ScheduledTask::query()->updateOrCreate(
        ['command' => OmnichannelPostShippedCronRunService::SCHEDULED_COMMAND],
        [
            'name' => 'Omnichannel post shipped marketplace sells',
            'frequency' => 'everyFiveMinutes',
            'active' => false,
            'description' => 'test',
        ],
    );

    Cache::put(OmnichannelPostShippedCronRunService::CACHE_KEY, [
        'run_at' => now()->toIso8601String(),
        'run_at_wib' => now()->timezone('Asia/Jakarta')->format('Y-m-d H:i:s T'),
        'trigger' => 'manual',
        'path' => 'sell',
        'mode' => 'cron',
        'reconciled' => 0,
        'stats' => ['processed' => 2, 'posted' => 0, 'skipped' => 2, 'errors' => []],
        'exit' => 'success',
    ], now()->addDay());

    $user = User::factory()->create();
    $user->givePermissionTo(Omnichannel::getPermissions()['settings']);

    $this->actingAs($user)
        ->get(route('omnichannel.settings.index', ['tab' => 'fulfillment']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-post-shipped-cron-last-run"', false)
        ->assertSee('Last native post cron run', false)
        ->assertSee('omnichannel-post-sell', false)
        ->assertDontSee('storage/logs/laravel.log', false)
        ->assertSee('processed', false);
});

it('warns when scheduled task is inactive in health snapshot', function () {
    ScheduledTask::query()->updateOrCreate(
        ['command' => OmnichannelPostShippedCronRunService::SCHEDULED_COMMAND],
        [
            'name' => 'Omnichannel post shipped marketplace sells',
            'frequency' => 'everyFiveMinutes',
            'active' => false,
            'description' => 'test',
        ],
    );

    $health = app(OmnichannelPostShippedCronRunService::class)->healthSnapshot();

    expect($health['task_inactive'])->toBeTrue()
        ->and($health['warnings'])->not->toBeEmpty();
});