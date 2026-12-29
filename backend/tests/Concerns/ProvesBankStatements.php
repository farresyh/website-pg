<?php

namespace Tests\Concerns;

use App\Models\AccountingEvidence;
use App\Models\AccountingPeriodClose;
use App\Models\CashAccount;
use App\Services\Accounting\AccountingEvidenceService;
use App\Services\Accounting\EvidenceSubject;
use Illuminate\Support\Facades\Storage;

/** For tests about something else: every active cash account has its statement for the month, and figures that agree with it (ADR-083 2026-12-29 addenda). */
trait ProvesBankStatements
{
    private function proveBankStatements(int $year, int $month): void
    {
        Storage::disk(config('filesystems.accounting_disk'))->put('statements/test.pdf', 'statement');
        foreach (CashAccount::query()->where('is_active', true)->pluck('id') as $id) {
            AccountingEvidence::query()->firstOrCreate(
                ['subject_type' => EvidenceSubject::BankStatement, 'subject_id' => AccountingEvidenceService::bankStatementId($id, $year, $month)],
                ['path' => 'statements/test.pdf', 'original_name' => 'statement.pdf'],
            );
        }
    }

    /**
     * One account's statement ending at this balance: it opens where the last close ended.
     *
     * @return array{cash_account_id: int, opening_sen: int, in_sen: int, out_sen: int, balance_sen: int}
     */
    private function statement(int $cashAccountId, int $balanceSen): array
    {
        $last = AccountingPeriodClose::query()->active()->orderByDesc('period_month')->first()->cash_balances ?? [];
        $opening = (int) (collect($last)->firstWhere('cash_account_id', $cashAccountId)['balance_sen'] ?? 0);

        return ['cash_account_id' => $cashAccountId, 'opening_sen' => $opening, 'in_sen' => max(0, $balanceSen - $opening), 'out_sen' => max(0, $opening - $balanceSen), 'balance_sen' => $balanceSen];
    }
}
