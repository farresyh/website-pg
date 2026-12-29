<?php

namespace Tests\Concerns;

use App\Models\AccountingEvidence;
use App\Models\CashAccount;
use App\Services\Accounting\AccountingEvidenceService;
use App\Services\Accounting\EvidenceSubject;

/** For tests about something else: every active cash account has its statement for the month, so the close asks for none (ADR-083 2026-12-29 addendum, decision 8). */
trait ProvesBankStatements
{
    private function proveBankStatements(int $year, int $month): void
    {
        foreach (CashAccount::query()->where('is_active', true)->pluck('id') as $id) {
            AccountingEvidence::query()->firstOrCreate(
                ['subject_type' => EvidenceSubject::BankStatement, 'subject_id' => AccountingEvidenceService::bankStatementId($id, $year, $month)],
                ['note' => 'Statement checked for this test.'],
            );
        }
    }
}
