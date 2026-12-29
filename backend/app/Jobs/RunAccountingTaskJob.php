<?php

namespace App\Jobs;

use App\Services\Accounting\AccountingTaskService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\TimeoutExceededException;
use Throwable;

/**
 * ADR-083 2026-12-29 addendum, decision 15: one accounting task on the
 * long-timeout `backups` lane, like the month-end pack. Tried once: a person
 * asks again, the queue never closes a month a second time by itself.
 */
final class RunAccountingTaskJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;

    public $failOnTimeout = true;

    public function __construct(public readonly int $taskId)
    {
        $this->onQueue('backups');
    }

    public function handle(AccountingTaskService $tasks): void
    {
        $tasks->run($this->taskId);
    }

    /** Timed out, or handed out again after its worker died. */
    public function failed(?Throwable $e): void
    {
        app(AccountingTaskService::class)->stopped($this->taskId, $e instanceof TimeoutExceededException);
    }
}
