<?php

namespace Tests\Feature\Listeners;

use App\Console\TaskSchedule;
use App\Models\ScheduledTaskHeartbeat;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * ADR-122 decision 2: what counts as a heartbeat, and that recording one
 * can never break `schedule:run`.
 */
class RecordScheduledTaskHeartbeatTest extends TestCase
{
    use RefreshDatabase;

    private function task(string $name = 'payment-reconciliation'): Event
    {
        return (new Schedule)->command('app:reconcile-pending-payments')->name($name);
    }

    public function test_a_zero_exit_code_records_ok_with_runtime(): void
    {
        Carbon::setTestNow('2026-10-15 10:00:05');
        $event = $this->task();
        $event->exitCode = 0;

        event(new ScheduledTaskFinished($event, 4.2));

        $row = ScheduledTaskHeartbeat::query()->where('name', 'payment-reconciliation')->sole();
        $this->assertSame('2026-10-15 10:00:05', $row->last_ok_at->toDateTimeString());
        $this->assertSame(4.2, (float) $row->last_runtime_seconds);
    }

    public function test_a_non_zero_exit_code_is_not_ok(): void
    {
        $event = $this->task();
        $event->exitCode = 1;

        event(new ScheduledTaskFinished($event, 1.0));

        $this->assertNull(ScheduledTaskHeartbeat::query()->where('name', 'payment-reconciliation')->value('last_ok_at'));
    }

    /**
     * Laravel dispatches ScheduledTaskFinished with a null exit code when a
     * task is skipped for overlap — a stuck lock must not read as healthy.
     */
    public function test_a_task_skipped_for_overlap_is_not_ok(): void
    {
        $event = $this->task();
        $event->skippedBecauseOverlapping = true;

        event(new ScheduledTaskFinished($event, 0.0));

        $this->assertNull(ScheduledTaskHeartbeat::query()->where('name', 'payment-reconciliation')->value('last_ok_at'));
    }

    public function test_a_failure_records_time_and_error_and_keeps_the_last_ok(): void
    {
        Carbon::setTestNow('2026-10-15 10:00:00');
        $event = $this->task();
        $event->exitCode = 0;
        event(new ScheduledTaskFinished($event, 1.0));

        Carbon::setTestNow('2026-10-15 10:15:00');
        event(new ScheduledTaskFailed($event, new RuntimeException(str_repeat('x', 3000))));

        $row = ScheduledTaskHeartbeat::query()->where('name', 'payment-reconciliation')->sole();
        $this->assertSame('2026-10-15 10:00:00', $row->last_ok_at->toDateTimeString());
        $this->assertSame('2026-10-15 10:15:00', $row->last_failed_at->toDateTimeString());
        $this->assertSame(2000, mb_strlen($row->last_error));
    }

    /**
     * ScheduledTaskFailed is dispatched from inside ScheduleRunCommand's
     * catch block; a throw here would abort every other task due that minute.
     */
    public function test_a_write_failure_never_escapes_the_listener(): void
    {
        Schema::drop('scheduled_task_heartbeats');
        $event = $this->task();
        $event->exitCode = 0;

        event(new ScheduledTaskFinished($event, 1.0));
        event(new ScheduledTaskFailed($event, new RuntimeException('boom')));

        $this->addToAssertionCount(1);
    }

    /**
     * A background task's ScheduledTaskFinished fires when it is launched,
     * not when it ends. Only schedule:finish knows the outcome.
     */
    public function test_a_background_task_is_not_ok_at_launch(): void
    {
        $event = $this->task('digiflazz-seller-optimizer')->runInBackground();
        $event->exitCode = 0;

        event(new ScheduledTaskFinished($event, 0.1));

        $this->assertNull(ScheduledTaskHeartbeat::query()->where('name', 'digiflazz-seller-optimizer')->value('last_ok_at'));
    }

    public function test_a_background_task_records_its_real_outcome_when_it_ends(): void
    {
        Carbon::setTestNow('2026-11-23 11:00:40');
        $event = $this->task('digiflazz-seller-optimizer')->runInBackground();
        $event->exitCode = 0;
        event(new ScheduledBackgroundTaskFinished($event));

        $row = ScheduledTaskHeartbeat::query()->where('name', 'digiflazz-seller-optimizer')->sole();
        $this->assertSame('2026-11-23 11:00:40', $row->last_ok_at->toDateTimeString());

        Carbon::setTestNow('2026-11-23 15:00:40');
        $event->exitCode = 1;
        event(new ScheduledBackgroundTaskFinished($event));

        $row->refresh();
        $this->assertSame('2026-11-23 15:00:40', $row->last_failed_at->toDateTimeString());
        $this->assertSame('Background task exited with code 1.', $row->last_error);
        $this->assertSame('2026-11-23 11:00:40', $row->last_ok_at->toDateTimeString(), 'the last ok stays');
    }

    /** End to end: the command Laravel runs after a background task, for the real scheduled event. */
    public function test_schedule_finish_records_the_optimizer_heartbeat(): void
    {
        $schedule = new Schedule;
        TaskSchedule::define($schedule);
        $event = collect($schedule->events())->firstWhere('description', 'digiflazz-seller-optimizer-requested');
        $this->assertTrue($event->runInBackground);

        $this->artisan('schedule:finish', ['id' => $event->mutexName(), 'code' => 0])->assertSuccessful();

        $this->assertNotNull(ScheduledTaskHeartbeat::query()->where('name', 'digiflazz-seller-optimizer-requested')->value('last_ok_at'));
    }
}
