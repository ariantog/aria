<?php

use App\Models\Omnichannel;
use App\Models\ScheduledTask;
use App\Models\User;
use App\Services\Marketplace\OmnichannelPostShippedCronRunService;
use App\Services\PermissionGenerator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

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

it('logs tick token on sell dry-run and stores successful last run', function () {
    Log::spy();

    $exit = Artisan::call('omnichannel:post-shipped-orders', ['--dry-run' => true]);
    expect($exit)->toBe(0);

    Log::shouldHaveReceived('info')
        ->withArgs(function (string $message, array $context = []) {
            return $message === OmnichannelPostShippedCronRunService::LOG_MESSAGE
                && ($context['exit'] ?? null) === 'success'
                && ($context['dry_run'] ?? null) === true;
        })
        ->once();

    $last = Cache::get(OmnichannelPostShippedCronRunService::CACHE_KEY);
    expect($last)->toBeArray()
        ->and($last['exit'] ?? null)->toBe('success')
        ->and($last['trigger'] ?? null)->toBe('manual')
        ->and($last['path'] ?? null)->toBe('sell');
});

it('logs early failure without caching last run snapshot', function () {
    Log::spy();

    $exit = Artisan::call('omnichannel:post-shipped-orders');
    expect($exit)->toBe(1);

    Log::shouldHaveReceived('info')
        ->withArgs(function (string $message, array $context = []) {
            return $message === OmnichannelPostShippedCronRunService::LOG_MESSAGE
                && ($context['exit'] ?? null) === 'failure';
        })
        ->once();

    expect(Cache::get(OmnichannelPostShippedCronRunService::CACHE_KEY))->toBeNull();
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