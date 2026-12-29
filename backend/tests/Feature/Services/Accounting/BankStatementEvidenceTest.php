<?php

namespace Tests\Feature\Services\Accounting;

use App\Models\AccountingPeriodClose;
use App\Models\AdminUser;
use App\Models\CashAccount;
use App\Services\Accounting\AccountingEvidenceService;
use App\Services\Accounting\EvidenceSubject;
use App\Services\Accounting\MonthCloseService;
use App\Services\Accounting\StatementFigures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ProvesBankStatements;
use Tests\TestCase;

/**
 * ADR-083 2026-12-29 addendum, decision 8: the bank balance typed at a close
 * stands on a statement, or on a written reason, for each cash account.
 */
class BankStatementEvidenceTest extends TestCase
{
    use ProvesBankStatements;
    use RefreshDatabase;

    private AdminUser $admin;

    private int $maybank;

    private int $rhb;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.accounting_disk'));
        Carbon::setTestNow('2026-10-05 10:00:00');
        $this->admin = AdminUser::factory()->superAdmin()->create();
        CashAccount::query()->update(['is_active' => false]);
        $this->maybank = CashAccount::query()->create(['name' => 'Maybank', 'is_active' => true])->id;
        $this->rhb = CashAccount::query()->create(['name' => 'RHB', 'is_active' => true])->id;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return list<string> */
    private function missing(int $month = 9): array
    {
        return array_column(array_filter(app(AccountingEvidenceService::class)->gapsFor(2026, $month), fn (array $g) => $g['subject_type'] === 'bank_statement'), 'description');
    }

    private function id(int $account, int $month = 9): int
    {
        return AccountingEvidenceService::bankStatementId($account, 2026, $month);
    }

    private function close(array $balances): AccountingPeriodClose
    {
        return app(MonthCloseService::class)->close(2026, 9, [], array_map(fn (int $id, int $sen) => $this->statement($id, $sen), array_keys($balances), $balances), 'test note', $this->admin->id);
    }

    public function test_the_close_waits_for_every_active_accounts_statement(): void
    {
        Sanctum::actingAs($this->admin);
        $this->assertSame(['Maybank, balance at the end of September 2026', 'RHB, balance at the end of September 2026'], $this->missing());

        $this->post('/api/accounting/evidence', ['subject_type' => 'bank_statement', 'subject_id' => $this->id($this->maybank), 'file' => UploadedFile::fake()->create('sep.pdf', 40, 'application/pdf')], ['Accept' => 'application/json'])->assertCreated();
        try {
            $this->close([$this->maybank => 0, $this->rhb => 0]);
            $this->fail('Closed without the RHB statement.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('RHB, balance at the end of September 2026', $e->getMessage());
            $this->assertStringNotContainsString('Maybank', $e->getMessage());
        }

        app(AccountingEvidenceService::class)->add(EvidenceSubject::BankStatement, $this->id($this->rhb), null, 'The account had no money and no movement.', $this->admin->id);
        $this->assertSame([], $this->missing());
        $this->assertSame(9, $this->close([$this->maybank => 5_000, $this->rhb => 0])->period_month->month);
    }

    /** ADR-083 2026-12-29 second addendum, decision 2: the statement's own sum catches a mistyped balance. */
    public function test_four_figures_that_do_not_add_up_are_refused_and_named(): void
    {
        $this->proveBankStatements(2026, 9);
        $typed = $this->statement($this->maybank, 5_000);

        $message = $this->refusal([[...$typed, 'balance_sen' => 105_000], $this->statement($this->rhb, 0)]);
        $this->assertStringContainsString('Maybank: RM0.00 opening + RM50.00 in − RM0.00 out is RM50.00, not the RM1,050.00 closing balance typed', $message);
        $this->assertSame(0, AccountingPeriodClose::query()->count());
    }

    public function test_an_opening_that_is_not_the_last_close_is_refused_and_both_amounts_named(): void
    {
        $this->proveBankStatements(2026, 9);
        $this->close([$this->maybank => 5_000, $this->rhb => 0]);
        Carbon::setTestNow('2026-11-05 10:00:00');
        CashAccount::query()->create(['name' => 'New account', 'is_active' => true]);
        $this->proveBankStatements(2026, 10);
        $new = CashAccount::query()->where('name', 'New account')->value('id');

        $rows = fn (int $opening) => [
            ['cash_account_id' => $this->maybank, 'opening_sen' => $opening, 'in_sen' => 0, 'out_sen' => 0, 'balance_sen' => $opening],
            $this->statement($this->rhb, 0),
            // Not in the last close, so nothing to compare its opening with.
            ['cash_account_id' => $new, 'opening_sen' => 700, 'in_sen' => 0, 'out_sen' => 0, 'balance_sen' => 700],
        ];
        $this->assertStringContainsString('Maybank: the statement opens at RM50.01, but the last close ended at RM50.00', $this->refusal($rows(5_001), 10));

        $close = app(MonthCloseService::class)->close(2026, 10, [], $rows(5_000), 'test note', $this->admin->id);
        $this->assertSame([5_000, 0, 0, 5_000], array_values(array_intersect_key($close->fresh()->cash_balances[0], ['opening_sen' => 0, 'in_sen' => 0, 'out_sen' => 0, 'balance_sen' => 0])));
        $this->assertSame([$this->maybank => 5_000, $this->rhb => 0, $new => null], array_column(app(StatementFigures::class)->asked(2026, 10), 'last_balance_sen', 'id'));
    }

    /** Decision 3: money that came in and left again needs the file as much as a balance does. */
    public function test_a_written_reason_stands_only_for_an_account_with_nothing_in_it(): void
    {
        foreach ([$this->maybank, $this->rhb] as $account) {
            app(AccountingEvidenceService::class)->add(EvidenceSubject::BankStatement, $this->id($account), null, 'The bank issued no statement.', $this->admin->id);
        }
        $rhb = $this->statement($this->rhb, 0);

        $this->assertStringContainsString('Maybank: attach the statement file', $this->refusal([[...$this->statement($this->maybank, 0), 'in_sen' => 900, 'out_sen' => 900], $rhb]));
        $this->assertSame([false, false], array_column(app(StatementFigures::class)->asked(2026, 9), 'has_statement_file'));

        // The reason stays; the file is added beside it.
        app(AccountingEvidenceService::class)->add(EvidenceSubject::BankStatement, $this->id($this->maybank), UploadedFile::fake()->create('sep.pdf', 40, 'application/pdf'), null, $this->admin->id);
        $this->assertSame([true, false], array_column(app(StatementFigures::class)->asked(2026, 9), 'has_statement_file'));
        $this->assertSame(9, $this->close([$this->maybank => 900, $this->rhb => 0])->period_month->month);
    }

    /** A close queued by a page from before the release holds a balance alone. */
    public function test_a_balance_without_its_statement_figures_is_refused(): void
    {
        $this->proveBankStatements(2026, 9);
        $this->assertStringContainsString('reload the page', $this->refusal([['cash_account_id' => $this->maybank, 'balance_sen' => 0], $this->statement($this->rhb, 0)]));
    }

    private function refusal(array $rows, int $month = 9): string
    {
        try {
            app(MonthCloseService::class)->close(2026, $month, [], $rows, 'test note', $this->admin->id);
        } catch (ValidationException $e) {
            return $e->errors()['cash_balances'][0];
        }
        $this->fail('The close was not refused.');
    }

    public function test_one_months_statement_proves_no_other_month(): void
    {
        app(AccountingEvidenceService::class)->add(EvidenceSubject::BankStatement, $this->id($this->maybank), null, 'Statement kept on paper.', $this->admin->id);
        Carbon::setTestNow('2026-11-05 10:00:00');
        $this->assertCount(1, $this->missing(9));
        $this->assertCount(2, $this->missing(10));
    }

    public function test_a_running_month_asks_for_none(): void
    {
        // 31 October, 23:59 in Kuala Lumpur, then midnight.
        Carbon::setTestNow('2026-10-31 15:59:00');
        $this->assertSame([], $this->missing(10));
        Carbon::setTestNow('2026-10-31 16:00:00');
        $this->assertCount(2, $this->missing(10));
    }

    public function test_a_closed_month_keeps_the_accounts_it_closed_with(): void
    {
        $this->proveBankStatements(2026, 9);
        $this->close([$this->maybank => 5_000, $this->rhb => 0]);
        CashAccount::query()->whereKey($this->rhb)->update(['is_active' => false]);
        CashAccount::query()->create(['name' => 'Opened later', 'is_active' => true]);

        $rows = array_values(array_filter(app(AccountingEvidenceService::class)->proofsFor(2026, 9), fn (array $p) => $p['subject_type'] === 'bank_statement'));
        $this->assertSame([[$this->id($this->maybank), 5_000, null], [$this->id($this->rhb), 0, null]], array_map(fn (array $p) => [$p['subject_id'], $p['amount_sen'], $p['problem']], $rows));
    }

    public function test_an_id_that_is_no_account_or_month_is_refused(): void
    {
        foreach ([$this->id(999_999), $this->maybank * 1_000_000 + 202613, $this->id($this->maybank, 8), $this->id($this->maybank, 10), 5] as $id) {
            try {
                app(AccountingEvidenceService::class)->add(EvidenceSubject::BankStatement, $id, null, 'Statement kept on paper.', $this->admin->id);
                $this->fail("Accepted {$id}.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('subject_id', $e->errors());
            }
        }
    }
}
