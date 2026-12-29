<?php

namespace App\Services\Accounting;

use App\Jobs\RunAccountingTaskJob;
use App\Models\AccountingPeriodClose;
use App\Models\AccountingTask;
use App\Models\CampaignMonthStatement;
use App\Models\Order;
use App\Services\Campaign\CampaignStatementPdf;
use App\Services\Report\ReportService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * ADR-083 2026-12-29 addendum, decision 15: accounting work that would pass
 * the web's time limit, done by the queue. It only moves the work: every
 * figure, check and lock is the same code the request runs. A small month
 * never comes here (`config/accounting.php`).
 *
 * pending → running → ready | failed. Each step is one conditional UPDATE, so
 * a task given up on can't finish later: a close writes "ready" in its own
 * transaction, and rolls back when that step is refused.
 */
final class AccountingTaskService
{
    /** Not started by then: the worker is down. A close must not run hours after it was asked for. */
    private const START_WITHIN_MINUTES = 15;

    /** The lane kills a job at 300 s; `redis-long` hands it out again at 330 s. */
    private const FINISH_WITHIN_SECONDS = 360;

    private const FILE_HOURS = 24;

    private const RECORD_DAYS = 30;

    public function __construct(
        private readonly MonthCloseService $closes,
        private readonly AccountingOverviewService $overview,
        private readonly TransactionRegisterService $register,
        private readonly ReportService $reports,
    ) {}

    /** Whether a month's figures are too much work for a web request. Every paid order counts, whatever the month: the readers pass over them all. */
    public static function longHistory(): bool
    {
        return Order::query()->paidAndReal()->offset((int) config('accounting.request_limits.orders'))->value('id') !== null;
    }

    /**
     * Queues the work. The same work already waiting is shared, not repeated;
     * a second close of a month is refused while one is under way.
     *
     * @param  array<string, mixed>  $params
     */
    public function request(string $kind, array $params, ?int $adminUserId): AccountingTask
    {
        $key = $kind === AccountingTask::CLOSE
            ? sprintf('close:%04d-%02d', $params['year'], $params['month'])
            : $kind.':'.sha1((string) json_encode($params));

        for ($try = 0; $try < 3; $try++) {
            $existing = $this->active($key);
            if ($existing !== null && $kind === AccountingTask::CLOSE && ($existing->params != $params || $existing->requested_by !== $adminUserId)) {
                throw ValidationException::withMessages(['period' => ['This month is already being closed. Wait for it to finish.']]);
            }
            if ($existing !== null) {
                return $existing;
            }

            try {
                $task = AccountingTask::query()->create(['kind' => $kind, 'active_key' => $key, 'params' => $params, 'status' => AccountingTask::PENDING, 'requested_by' => $adminUserId]);
            } catch (UniqueConstraintViolationException) {
                continue; // Another request made it in between.
            }

            try {
                RunAccountingTaskJob::dispatch($task->id);
            } catch (Throwable $e) {
                $this->fail($task->id, [AccountingTask::PENDING], 'The background queue did not answer, so nothing was started. Try again in a minute.');
                throw $e;
            }

            return $task->refresh();
        }

        throw new RuntimeException("Accounting task {$key} could not be queued.");
    }

    /**
     * The Overview for a reader that can't wait (the agents' tool): figures
     * from the last few minutes, or null once they have been asked for.
     *
     * @return ?array<string, mixed>
     */
    public function recentOverview(int $year, int $month): ?array
    {
        $ready = AccountingTask::query()->where('kind', AccountingTask::OVERVIEW)->where('status', AccountingTask::READY)
            ->where('started_at', '>=', now()->subMinutes(self::START_WITHIN_MINUTES))
            ->where('params->year', $year)->where('params->month', $month)->latest('id')->first();
        if ($ready !== null) {
            return $ready->result;
        }
        $running = AccountingTask::query()->where('kind', AccountingTask::OVERVIEW)->where('status', AccountingTask::RUNNING)
            ->where('started_at', '>=', now()->subSeconds(self::FINISH_WITHIN_SECONDS))
            ->where('params->year', $year)->where('params->month', $month)->exists();
        if (! $running) {
            $this->request(AccountingTask::OVERVIEW, ['year' => $year, 'month' => $month], null);
        }

        return null;
    }

    /** The close under way for a month, if any. */
    public function closeUnderWay(int $year, int $month): ?AccountingTask
    {
        return $this->active(sprintf('close:%04d-%02d', $year, $month));
    }

    /** As it stands now: a task nobody works on any more is failed first, never left "running". */
    public function current(AccountingTask $task): AccountingTask
    {
        if ($task->status === AccountingTask::PENDING && $task->created_at->lt(now()->subMinutes(self::START_WITHIN_MINUTES))) {
            $this->fail($task->id, [AccountingTask::PENDING], 'The background worker did not start this within '.self::START_WITHIN_MINUTES.' minutes, so it was dropped. Nothing was saved. Try again.');
        } elseif ($task->status === AccountingTask::RUNNING && $task->started_at->lt(now()->subSeconds(self::FINISH_WITHIN_SECONDS))) {
            $this->stopped($task->id);
        }

        return $task->refresh();
    }

    /**
     * The month as the Monthly Summary shows it, in the request or in the background.
     *
     * @return array<string, mixed>
     */
    public function preview(int $year, int $month): array
    {
        $last = AccountingTask::query()->where('kind', AccountingTask::CLOSE)->where('params->year', $year)->where('params->month', $month)->latest('id')->first();

        return [
            ...$preview = $this->closes->preview($year, $month),
            // A close that failed after its page was left still says why.
            'last_close_error' => $preview['close'] === null && $last?->status === AccountingTask::FAILED ? $last->error : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $params  a validated CloseAccountingMonthRequest
     * @param  ?callable(AccountingPeriodClose): void  $before  runs inside the close's transaction, last
     */
    public function close(array $params, int $adminUserId, ?callable $before = null): AccountingPeriodClose
    {
        $close = $this->closes->close((int) $params['year'], (int) $params['month'], $params['lines'], $params['cash_balances'], $params['gap_note'] ?? null, $adminUserId, $params['figures_key'], $before);

        Log::info('Accounting month closed', [
            'close_id' => $close->id,
            'period_month' => $close->period_month->toDateString(),
            'allocated_sen' => $close->allocated_sen,
            'gap_sen' => $close->gap_sen,
            'admin_user_id' => $adminUserId,
        ]);

        return $close;
    }

    /** The queue's entry point. */
    public function run(int $taskId): void
    {
        $task = AccountingTask::query()->find($taskId);
        if ($task === null || $this->current($task)->status !== AccountingTask::PENDING) {
            return;
        }
        $path = in_array($task->kind, [AccountingTask::EXPORT, AccountingTask::STATEMENT], true) ? sprintf('accounting/tasks/%d-%s', $task->id, Str::random(40)) : null;
        $started = AccountingTask::query()->whereKey($taskId)->where('status', AccountingTask::PENDING)->update([
            'status' => AccountingTask::RUNNING,
            'started_at' => now(),
            // Known before the file exists, so pruning finds it whatever happens next.
            'path' => $path,
            // Figures are read from here on: a page opened after a change must not be given these.
            ...in_array($task->kind, [AccountingTask::PREVIEW, AccountingTask::OVERVIEW], true) ? ['active_key' => null] : [],
        ]);
        if ($started !== 1) {
            return;
        }

        $p = $task->params;
        try {
            match ($task->kind) {
                AccountingTask::PREVIEW => $this->finish($taskId, ['result' => $this->preview($p['year'], $p['month'])]),
                AccountingTask::OVERVIEW => $this->finish($taskId, ['result' => $this->overview->forMonth($p['year'], $p['month'])]),
                AccountingTask::CLOSE => $this->close($p, (int) $task->requested_by, fn (AccountingPeriodClose $close) => $this->finish($taskId, ['result' => ['close' => ['id' => $close->id]]])),
                AccountingTask::EXPORT => $this->finish($taskId, $this->export($path, $p)),
                AccountingTask::STATEMENT => $this->finish($taskId, $this->statement($path, $p)),
                default => throw new LogicException("Unknown accounting task {$task->kind}."),
            };
        } catch (ValidationException $e) {
            $this->fail($taskId, [AccountingTask::RUNNING], implode(' ', array_merge(...array_values($e->errors()))));
        } catch (Throwable $e) {
            report($e);
            $this->fail($taskId, [AccountingTask::RUNNING], 'Something went wrong on the server and nothing was saved. The error was logged; try again.');
        }
    }

    /** The worker died, or ran out of the lane's time: then trying again would only end the same way. */
    public function stopped(int $taskId, bool $outOfTime = false): void
    {
        $this->fail($taskId, [AccountingTask::PENDING, AccountingTask::RUNNING], $outOfTime
            ? 'This took longer than the server allows, and nothing was saved. For an export, choose a shorter range; for anything else, tell the developer.'
            : 'The server stopped before this finished. Nothing was saved. Try again.');
    }

    /** Files go after a day; records after a month (kept that long for a close). */
    public function prune(): int
    {
        AccountingTask::query()->whereIn('status', [AccountingTask::PENDING, AccountingTask::RUNNING])->where('created_at', '<', now()->subHour())
            ->get()->each(fn (AccountingTask $t) => $this->current($t));

        $gone = 0;
        AccountingTask::query()->whereIn('status', [AccountingTask::READY, AccountingTask::FAILED])
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('kind', '!=', AccountingTask::CLOSE)->where('created_at', '<', now()->subHours(self::FILE_HOURS)))
                ->orWhere('created_at', '<', now()->subDays(self::RECORD_DAYS)))
            ->select(['id', 'path'])->eachById(function (AccountingTask $task) use (&$gone) {
                $this->deleteFile($task->path);
                $task->delete();
                $gone++;
            });

        return $gone;
    }

    private function active(string $key): ?AccountingTask
    {
        $task = AccountingTask::query()->where('active_key', $key)->first();
        if ($task === null) {
            return null;
        }
        $task = $this->current($task);

        return in_array($task->status, [AccountingTask::PENDING, AccountingTask::RUNNING], true) ? $task : null;
    }

    /** @param  array<string, mixed>  $values */
    private function finish(int $taskId, array $values): void
    {
        DB::transaction(function () use ($taskId, $values) {
            $task = AccountingTask::query()->whereKey($taskId)->where('status', AccountingTask::RUNNING)->lockForUpdate()->first();
            if ($task === null) {
                throw new LogicException("Accounting task {$taskId} was given up on before it finished.");
            }
            $task->update([...$values, 'status' => AccountingTask::READY, 'active_key' => null, 'finished_at' => now()]);
        });
    }

    /** @param  list<string>  $from */
    private function fail(int $taskId, array $from, string $error): void
    {
        $path = AccountingTask::query()->whereKey($taskId)->value('path');
        $failed = AccountingTask::query()->whereKey($taskId)->whereIn('status', $from)
            ->update(['status' => AccountingTask::FAILED, 'active_key' => null, 'finished_at' => now(), 'error' => Str::limit($error, 2000)]);
        if ($failed === 1) {
            $this->deleteFile($path);
        }
    }

    private function deleteFile(?string $path): void
    {
        if ($path !== null) {
            rescue(fn () => Storage::disk(config('filesystems.accounting_disk'))->delete($path));
        }
    }

    /**
     * @param  array{from: ?string, to: ?string, type: ?string}  $params
     * @return array{filename: string}
     */
    private function export(string $path, array $params): array
    {
        [$from, $toExclusive] = $this->reports->dateRangeFromDates($params['from'], $params['to']);
        $file = $this->register->csvFile($from, $toExclusive, $params['type']);
        $this->store($path, $file);

        return ['filename' => 'transaction-register.csv'];
    }

    /**
     * @param  array{statement_id: int}  $params
     * @return array{filename: string}
     */
    private function statement(string $path, array $params): array
    {
        $pdf = CampaignStatementPdf::render(CampaignMonthStatement::query()->findOrFail($params['statement_id']));
        $this->store($path, $pdf['bytes']);

        return ['filename' => $pdf['filename']];
    }

    /** @param  resource|string  $contents */
    private function store(string $path, mixed $contents): void
    {
        if (! Storage::disk(config('filesystems.accounting_disk'))->put($path, $contents)) {
            throw new RuntimeException('The file could not be stored.');
        }
    }
}
