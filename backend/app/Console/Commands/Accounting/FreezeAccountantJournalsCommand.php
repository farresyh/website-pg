<?php

namespace App\Console\Commands\Accounting;

use App\Models\AccountingPeriodClose;
use App\Services\Accounting\AccountingPeriod;
use App\Services\Accounting\ChartOfAccounts;
use App\Services\Accounting\CloseJournal;
use App\Services\Accounting\MonthlyAccountingSummaryService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-083 2026-12-29 second addendum, decision 5: the months closed before the
 * accountant's journal existed (September to November 2026) build it again on
 * every read. This stores it, so later code or data can't change it.
 *
 * Without --write it only reads. With it, every month is stored or none is. A
 * month that has a journal is never touched, so a second run writes nothing.
 * Run by hand, on the founder's approval of the dry run.
 */
#[Signature('app:freeze-accountant-journals {--write : Store the journals; without it nothing is written}')]
#[Description("Freeze the accountant's journal of every closed month that has none.")]
class FreezeAccountantJournalsCommand extends Command
{
    public function handle(CloseJournal $journals): int
    {
        try {
            $rows = $this->option('write')
                ? DB::transaction(function () use ($journals) {
                    AccountingPeriod::lockForClose();

                    return $this->missing()->map(function (AccountingPeriodClose $close) use ($journals) {
                        $journals->freeze($close);

                        return self::row($close, $close->journal);
                    });
                })
                : $this->missing()->map(fn (AccountingPeriodClose $close) => self::row($close, $journals->checked($close)));
        } catch (ValidationException $e) {
            $this->error('Nothing was written. '.collect($e->errors())->flatten()->implode(' '));

            return self::FAILURE;
        }

        if ($rows->isEmpty()) {
            $this->info('Every closed month already has its journal. Nothing was written.');

            return self::SUCCESS;
        }
        $this->table(['Month', 'Lines', 'Debit', 'Credit', 'Profit in the journal', 'Profit in the Summary', 'To suspense', 'Fingerprint'], $rows->all());
        $this->info($this->option('write')
            ? $rows->count().' journal(s) stored.'
            : 'Dry run: nothing was written. Run again with --write to store these '.$rows->count().' journal(s).');

        return self::SUCCESS;
    }

    /** @return Collection<int, AccountingPeriodClose> in month order, since each journal stands on the ones before it */
    private function missing(): Collection
    {
        return AccountingPeriodClose::query()->active()->whereNull('journal')->orderBy('period_month')->get();
    }

    /**
     * @param  list<array{account: string, debit_sen: int, credit_sen: int}>  $lines
     * @return list<string|int>
     */
    private static function row(AccountingPeriodClose $close, array $lines): array
    {
        $credit = fn (callable $keep) => array_sum(array_map(fn (array $l) => $keep($l['account']) ? $l['credit_sen'] - $l['debit_sen'] : 0, $lines));

        return [
            $close->period_month->format('F Y'),
            count($lines),
            self::rm(array_sum(array_column($lines, 'debit_sen'))),
            self::rm(array_sum(array_column($lines, 'credit_sen'))),
            self::rm($credit(fn (string $account) => ! ChartOfAccounts::isBalanceSheet($account))),
            self::rm(MonthlyAccountingSummaryService::netProfit($close->profit_lines)),
            self::rm($credit(fn (string $account) => $account === ChartOfAccounts::SUSPENSE)),
            // The same in the dry run and the write when nothing moved in between.
            substr(sha1((string) json_encode($lines)), 0, 10),
        ];
    }

    private static function rm(int $sen): string
    {
        return number_format($sen / 100, 2);
    }
}
