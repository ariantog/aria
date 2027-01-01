<?php

use App\Console\Commands\DispatchScheduledTasks;
use App\Models\ScheduledTask;
use App\Support\ProcessFileLock;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

/*
 * The scheduler's mutex for the dispatcher expires after 2 minutes, so a long pass gets a second
 * dispatcher beside it. A second handle on a task's lock file stands in for that other dispatcher:
 * flock treats two handles in one process like two processes.
 */

beforeEach(function () {
    $GLOBALS['overlapTestRuns'] = [];

    Artisan::command('overlap-test:first', function () {
        $GLOBALS['overlapTestRuns'][] = 'first';
    });

    Artisan::command('overlap-test:second', function () {
        $GLOBALS['overlapTestRuns'][] = 'second';
    });

    Artisan::command('overlap-test:fails', function () {
        $GLOBALS['overlapTestRuns'][] = 'fails';

        throw new RuntimeException('boom');
    });
});

function overlapTestTask(string $command, string $frequency = 'everyFiveMinutes'): ScheduledTask
{
    return ScheduledTask::create([
        'name' => $command,
        'command' => $command,
        'frequency' => $frequency,
        'active' => true,
        'description' => 'test',
    ]);
}

it('leaves a task alone while another dispatcher is still inside it, and runs the others', function () {
    Log::spy();

    $first = overlapTestTask('overlap-test:first');
    $second = overlapTestTask('overlap-test:second');

    $otherDispatcher = ProcessFileLock::acquire('scheduled-task-'.$first->id);
    expect($otherDispatcher->held())->toBeTrue();

    $this->artisan('app:dispatch-scheduled-tasks')->assertSuccessful();

    expect($GLOBALS['overlapTestRuns'])->toBe(['second'])
        ->and($first->fresh()->last_run_at)->toBeNull()
        ->and($second->fresh()->last_run_at)->not->toBeNull();

    Log::shouldHaveReceived('info')
        ->withArgs(fn (string $message, array $context = []) => $message === 'Scheduled task skipped: still running from another dispatcher pass'
            && ($context['command'] ?? null) === 'overlap-test:first')
        ->once();

    // The other dispatcher is done: the next pass runs the task.
    $otherDispatcher->release();
    $GLOBALS['overlapTestRuns'] = [];
    $second->update(['last_run_at' => now()]);

    $this->artisan('app:dispatch-scheduled-tasks')->assertSuccessful();

    expect($GLOBALS['overlapTestRuns'])->toBe(['first'])
        ->and($first->fresh()->last_run_at)->not->toBeNull();
});

it('does not run a task again that another dispatcher finished during this pass', function () {
    overlapTestTask('overlap-test:first');
    $second = overlapTestTask('overlap-test:second');

    // While this pass is busy with the first task, another dispatcher runs and finishes the second.
    Artisan::command('overlap-test:first', function () use ($second) {
        $GLOBALS['overlapTestRuns'][] = 'first';
        ScheduledTask::query()->whereKey($second->id)->update(['last_run_at' => now()]);
    });

    $this->artisan('app:dispatch-scheduled-tasks')->assertSuccessful();

    expect($GLOBALS['overlapTestRuns'])->toBe(['first']);
});

it('does not run a task that was switched off after the pass started', function () {
    overlapTestTask('overlap-test:first');
    $second = overlapTestTask('overlap-test:second');

    Artisan::command('overlap-test:first', function () use ($second) {
        $GLOBALS['overlapTestRuns'][] = 'first';
        ScheduledTask::query()->whereKey($second->id)->update(['active' => false]);
    });

    $this->artisan('app:dispatch-scheduled-tasks')->assertSuccessful();

    expect($GLOBALS['overlapTestRuns'])->toBe(['first'])
        ->and($second->fresh()->last_run_at)->toBeNull();
});

it('starts a task again when its lock has been held for over an hour', function () {
    Log::spy();

    $first = overlapTestTask('overlap-test:first');

    $hung = ProcessFileLock::acquire('scheduled-task-'.$first->id);
    touch(ProcessFileLock::pathFor('scheduled-task-'.$first->id), time() - DispatchScheduledTasks::STUCK_AFTER_SECONDS - 60);

    $this->artisan('app:dispatch-scheduled-tasks')->assertSuccessful();

    expect($GLOBALS['overlapTestRuns'])->toBe(['first'])
        ->and($first->fresh()->last_run_at)->not->toBeNull();

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message) => $message === 'Scheduled task looks stuck in another process; starting it again')
        ->once();

    $hung->release();
});

it('frees the lock after a task fails', function () {
    $task = overlapTestTask('overlap-test:fails');

    $this->artisan('app:dispatch-scheduled-tasks')->assertSuccessful();

    expect($GLOBALS['overlapTestRuns'])->toBe(['fails'])
        ->and($task->fresh()->last_run_at)->toBeNull();

    $lock = ProcessFileLock::acquire('scheduled-task-'.$task->id);
    expect($lock->held())->toBeTrue();
    $lock->release();

    // Not recorded as run, so the next pass tries again.
    $this->artisan('app:dispatch-scheduled-tasks')->assertSuccessful();

    expect($GLOBALS['overlapTestRuns'])->toBe(['fails', 'fails']);
});

it('runs tasks as before when lock files cannot be used', function () {
    $file = tempnam(sys_get_temp_dir(), 'aria-not-a-folder');
    ProcessFileLock::useDirectory($file.DIRECTORY_SEPARATOR.'locks');

    $first = overlapTestTask('overlap-test:first');

    $this->artisan('app:dispatch-scheduled-tasks')->assertSuccessful();

    expect($GLOBALS['overlapTestRuns'])->toBe(['first'])
        ->and($first->fresh()->last_run_at)->not->toBeNull();

    @unlink($file);
});
