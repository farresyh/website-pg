<?php

namespace App\Services\Accounting;

use App\Models\AccountingPeriodClose;
use App\Models\CashAccount;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * ADR-083 2026-12-29 second addendum, decisions 2 and 3: a cash account's
 * balance at a month end is entered with its bank statement's four figures,
 * and the bank's own arithmetic checks what was typed.
 *
 * The figures are kept beside the balance in a close's `cash_balances`; a
 * close made before them has the balance alone, which is all any reader of
 * the books uses.
 */
final class StatementFigures
{
    public function __construct(private readonly AccountingEvidenceService $evidence) {}

    /**
     * The active cash accounts as the close page asks for them: what each held
     * at the last close, and whether this month's statement file is attached.
     *
     * @return list<array{id: int, name: string, last_balance_sen: ?int, statement_id: int, has_statement_file: bool}>
     */
    public function asked(int $year, int $month): array
    {
        $accounts = CashAccount::query()->where('is_active', true)->orderBy('id')->get();
        $last = $this->lastBalances($year, $month);
        $withFile = $this->evidence->accountsWithStatementFile($accounts->modelKeys(), $year, $month);

        return $accounts->map(fn (CashAccount $a) => [
            'id' => $a->id,
            'name' => $a->name,
            'last_balance_sen' => $last[$a->id] ?? null,
            'statement_id' => AccountingEvidenceService::bankStatementId($a->id, $year, $month),
            'has_statement_file' => in_array($a->id, $withFile, true),
        ])->values()->all();
    }

    /**
     * What the close keeps, or a refusal that names the account and the figures.
     *
     * @param  list<array{cash_account_id: int, opening_sen?: int, in_sen?: int, out_sen?: int, balance_sen: int}>  $input
     * @return list<array{cash_account_id: int, name: string, opening_sen: int, in_sen: int, out_sen: int, balance_sen: int}>
     */
    public function check(array $input, int $year, int $month): array
    {
        $given = collect($input)->keyBy(fn (array $b) => (int) $b['cash_account_id']);
        $accounts = CashAccount::query()->where('is_active', true)->orderBy('id')->get();
        if ($given->count() !== count($input) || $given->keys()->sort()->values()->all() !== $accounts->pluck('id')->sort()->values()->all()) {
            $this->reject('Enter the statement figures for every active cash account.');
        }

        $last = $this->lastBalances($year, $month);
        $withFile = $this->evidence->accountsWithStatementFile($accounts->modelKeys(), $year, $month, fresh: true);

        return $accounts->map(function (CashAccount $a) use ($given, $last, $withFile) {
            $typed = $given[$a->id];
            // A close queued by a page from before these figures existed.
            if (! isset($typed['opening_sen'], $typed['in_sen'], $typed['out_sen'], $typed['balance_sen'])) {
                $this->reject("{$a->name}: reload the page and enter the statement's four figures.");
            }
            [$opening, $in, $out, $closing] = array_map('intval', [$typed['opening_sen'], $typed['in_sen'], $typed['out_sen'], $typed['balance_sen']]);

            if (isset($last[$a->id]) && $opening !== $last[$a->id]) {
                $this->reject(sprintf('%s: the statement opens at RM%s, but the last close ended at RM%s. If the statement is right, the last month was closed on a wrong balance: reopen it and correct that first.', $a->name, self::rm($opening), self::rm($last[$a->id])));
            }
            if ($opening + $in - $out !== $closing) {
                $this->reject(sprintf('%s: RM%s opening + RM%s in − RM%s out is RM%s, not the RM%s closing balance typed. Check the four figures against the statement.', $a->name, self::rm($opening), self::rm($in), self::rm($out), self::rm($opening + $in - $out), self::rm($closing)));
            }
            if ([$opening, $in, $out, $closing] !== [0, 0, 0, 0] && ! in_array($a->id, $withFile, true)) {
                $this->reject("{$a->name}: attach the statement file. A written reason is enough only for an account with no money and no movement.");
            }

            return ['cash_account_id' => $a->id, 'name' => $a->name, 'opening_sen' => $opening, 'in_sen' => $in, 'out_sen' => $out, 'balance_sen' => $closing];
        })->values()->all();
    }

    /** @return array<int, int> cash account id => its balance at the last close before this month */
    private function lastBalances(int $year, int $month): array
    {
        $last = AccountingPeriodClose::query()->active()
            ->where('period_month', '<', Carbon::create($year, $month, 1)->toDateString())
            ->orderByDesc('period_month')->first(['id', 'cash_balances']);

        return collect($last->cash_balances ?? [])->mapWithKeys(fn (array $b) => [(int) $b['cash_account_id'] => (int) $b['balance_sen']])->all();
    }

    private static function rm(int $sen): string
    {
        return number_format($sen / 100, 2);
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['cash_balances' => [$message]]);
    }
}
