<?php

namespace App\Services\Accounting;

use App\Models\AccountingPeriodClose;
use App\Support\MalaysiaTime;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * ADR-127 decision 4: a closed month cannot change. Months close in
 * order (`MonthCloseService` refuses a gap), so a date is in a closed
 * month when its Kuala Lumpur month is at or before the latest active
 * close. Every writer that takes an accounting date from a person calls
 * `assertOpen()`; to change a closed month, reopen it first.
 *
 * ADR-083 2026-12-29 addendum, decision 3: the check and the write are one
 * step. `assertOpen()` holds the period lock until its transaction ends, and a
 * close takes that lock alone, so nothing lands in a month while it is being
 * closed. Lock order: the period, then the envelopes. A close takes both and
 * locks none of the records a write holds, so the two never deadlock.
 */
final class AccountingPeriod
{
    /** For reading only: it takes no lock, so a write must use `assertOpen()` or `closedDays()`. */
    public static function isClosed(CarbonInterface|string $date): bool
    {
        return self::isBefore($date, AccountingPeriodClose::query()->active()->max('period_month'));
    }

    /**
     * The days that fall in a closed month, with the period held as `assertOpen()` holds it.
     *
     * @param  iterable<string>  $days
     * @return list<string>
     */
    public static function closedDays(iterable $days): array
    {
        $latest = self::holdLatestClose();

        return collect($days)->unique()->filter(fn (string $day) => self::isBefore($day, $latest))->sort()->values()->all();
    }

    /** The month close and reopen only: waits for every write that called assertOpen(), and makes later ones wait. First lock of its transaction. */
    public static function lockForClose(): void
    {
        DB::table('accounting_period_locks')->where('id', 1)->lockForUpdate()->first()
            ?? throw new LogicException('The accounting period lock row is missing.');
    }

    /**
     * Call it inside the transaction that writes.
     *
     * @param  string  $field  the request field the date came from, for the validation error
     */
    public static function assertOpen(CarbonInterface|string $date, string $field): void
    {
        if (self::isBefore($date, self::holdLatestClose())) {
            throw ValidationException::withMessages([
                $field => [Carbon::parse(self::monthStart($date))->format('F Y').' is closed. Reopen it in Accounting › Month close to change it.'],
            ]);
        }
    }

    /**
     * A bank transfer recorded after it was sent (ADR-131 closure, ADR-004
     * 2026-11-12 cash refund): a Kuala Lumpur day of this month, not in the
     * future, in a month that is still open. The record is dated now, so the
     * transfer must sit in the same month as the record.
     */
    public static function assertTransferDate(string $transferredOn, string $field, string $message): void
    {
        $today = now(MalaysiaTime::TIMEZONE);
        $day = Carbon::parse($transferredOn, MalaysiaTime::TIMEZONE);

        if ($day->toDateString() > $today->toDateString() || $day->format('Y-m') !== $today->format('Y-m')) {
            throw ValidationException::withMessages([$field => [$message]]);
        }

        self::assertOpen($transferredOn, $field);
        self::assertOpen($today, $field);
    }

    /** Holds the period open for this transaction, and returns the latest closed month. */
    private static function holdLatestClose(): ?string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Check the accounting period inside the transaction that writes, or a close can slip in between.');
        }
        try {
            $lock = DB::table('accounting_period_locks')->where('id', 1)->sharedLock()->first();
        } catch (QueryException $e) {
            // MySQL 1205: waited 50 s for a close with a long history (decision 15). Nothing was written.
            throw ($e->errorInfo[1] ?? null) === 1205
                ? ValidationException::withMessages(['period' => ['A month is being closed right now, so nothing was saved. Try again in a few minutes.']])
                : $e;
        }
        $lock ?? throw new LogicException('The accounting period lock row is missing.');

        // A locking read: under REPEATABLE READ a plain one can still show the months as they were before the wait.
        return AccountingPeriodClose::query()->active()->orderByDesc('period_month')->sharedLock()->first(['id', 'period_month'])?->period_month->toDateString();
    }

    private static function isBefore(CarbonInterface|string $date, ?string $latestClosed): bool
    {
        return $latestClosed !== null && self::monthStart($date) <= Carbon::parse($latestClosed)->toDateString();
    }

    /** A plain date (`Y-m-d`) is already a Kuala Lumpur day; an instant is converted. */
    private static function monthStart(CarbonInterface|string $date): string
    {
        $day = is_string($date) && strlen($date) === 10
            ? Carbon::parse($date)
            : Carbon::parse($date)->setTimezone(MalaysiaTime::TIMEZONE);

        return $day->startOfMonth()->toDateString();
    }
}
