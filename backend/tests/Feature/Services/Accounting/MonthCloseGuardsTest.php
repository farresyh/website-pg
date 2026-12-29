<?php

namespace Tests\Feature\Services\Accounting;

use App\Models\AccountingPeriodClose;
use App\Models\BudgetEnvelope;
use App\Models\CashAccount;
use App\Models\PaymentSettlement;
use App\Services\Accounting\AccountantStatements;
use App\Services\Accounting\MonthCloseService;
use App\Services\Accounting\MonthlyAccountingSummaryService;
use App\Services\Accounting\SettlementCoverage;
use App\Services\Payment\Chip\ChipGateway;
use Database\Seeders\FinancialScenario\FinancialScenario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\ProvesBankStatements;
use Tests\TestCase;

/**
 * ADR-083 2026-12-29 addendum, decisions 1 and 2: a month doesn't close on
 * settlement files that miss days its payments may have been paid out on, and
 * a new difference can't hide behind an old one.
 */
class MonthCloseGuardsTest extends TestCase
{
    use ProvesBankStatements;
    use RefreshDatabase;

    private FinancialScenario $s;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.accounting_disk'));
        Storage::fake(config('filesystems.wallet_receipts_disk'));
        $this->s = FinancialScenario::boot('2026-09-01 09:00');
        $this->s->at('2026-09-01 09:10')->fundCompany(2_000_000);
        $this->s->at('2026-09-01 09:20')->supplierTransfer($this->s->apiSupplier, 300_000);
    }

    private function payOn(string $at): void
    {
        $this->s->at($at)->pay($this->s->storefrontOrder($this->s->packages[0]));
    }

    /** A settlement file recorded now, covering these days, with none of our payments in it. */
    private function file(string $from, string $to): void
    {
        PaymentSettlement::query()->create([
            'gateway' => ChipGateway::KEY, 'date_from' => $from, 'date_to' => $to, 'status' => 'matched', 'original_filename' => 'chip.xlsx',
            'matched_gross_sen' => 0, 'matched_fee_sen' => 0, 'matched_net_sen' => 0, 'file_gross_sen' => 0, 'file_fee_sen' => 0, 'file_net_sen' => 0,
        ]);
    }

    private function coverage(int $month = 9): array
    {
        return app(SettlementCoverage::class)->missingAt(2026, $month);
    }

    /** Closes with bank balances that leave exactly `$gapSen`. */
    private function close(int $month, int $gapSen, ?string $note, int $year = 2026): AccountingPeriodClose
    {
        $closes = app(MonthCloseService::class);
        $p = $closes->preview($year, $month);
        $bank = CashAccount::query()->firstOrCreate(['name' => 'Scenario Bank'], ['is_active' => true]);
        $this->proveBankStatements($year, $month);
        $balance = array_sum($p['position']['claims']) - array_sum($p['position']['assets']) + $gapSen;

        return $closes->close($year, $month,
            $p['allocate_sen'] === 0 ? [] : [['budget_envelope_id' => BudgetEnvelope::query()->where('is_active', true)->value('id'), 'amount_sen' => $p['allocate_sen']]],
            CashAccount::query()->where('is_active', true)->get()->map(fn (CashAccount $a) => ['cash_account_id' => $a->id, 'balance_sen' => $a->id === $bank->id ? $balance : 0])->all(),
            $note, $this->s->admin->id);
    }

    public function test_a_missing_settlement_file_blocks_the_close_and_names_the_days(): void
    {
        $this->payOn('2026-09-10 10:00');
        $this->s->at('2026-09-12 12:00')->settleChip();
        $this->payOn('2026-09-20 10:00');
        $this->s->at('2026-10-05 10:00');

        $missing = $this->coverage();
        $this->assertCount(1, $missing);
        $this->assertSame(['chip', '2026-09-20', '2026-09-30', 1], [$missing[0]['gateway'], $missing[0]['from'], $missing[0]['to'], $missing[0]['payments']]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('20 Sep 2026');
        $this->close(9, 1_490, 'The money is in the bank but its file is not uploaded.');
    }

    public function test_money_really_in_transit_closes_once_the_files_pass_the_month_end(): void
    {
        $this->payOn('2026-09-10 10:00');
        $this->payOn('2026-09-30 22:00');
        $this->s->at('2026-10-01 12:00')->settleChip();
        $this->s->at('2026-10-05 10:00');

        $this->assertSame([], $this->coverage());
        // Both were settled on 1 October, so both are September's money in transit, and none of it is profit.
        $close = $this->close(9, 0, null);
        $this->assertGreaterThan(0, $close->equation['assets']['chip_unsettled_net_sen']);
        $this->assertSame(0, $close->gap_sen);
    }

    public function test_days_without_payments_need_no_file(): void
    {
        $this->payOn('2026-09-10 10:00');
        $this->s->at('2026-09-12 12:00')->settleChip();
        $this->s->at('2026-10-05 10:00');

        $this->assertSame([], $this->coverage());
    }

    public function test_a_file_taken_before_the_day_ended_does_not_cover_that_day(): void
    {
        $this->payOn('2026-09-29 10:00');
        $this->s->at('2026-09-30 12:00');
        $this->file('2026-09-28', '2026-09-30');
        $this->assertSame(['2026-09-30', '2026-09-30'], [$this->coverage()[0]['from'], $this->coverage()[0]['to']]);

        $this->s->at('2026-10-01 00:30');
        $this->file('2026-09-30', '2026-09-30');
        $this->assertSame([], $this->coverage());
    }

    public function test_a_hole_between_two_files_is_a_missing_file(): void
    {
        $this->payOn('2026-09-10 10:00');
        $this->s->at('2026-10-05 10:00');
        foreach ([['2026-09-01', '2026-09-14'], ['2026-09-17', '2026-10-04']] as [$from, $to]) {
            $this->file($from, $to);
        }

        $this->assertSame(['2026-09-15', '2026-09-16'], [$this->coverage()[0]['from'], $this->coverage()[0]['to']]);
    }

    public function test_a_payment_stuck_since_a_closed_month_needs_only_this_months_files(): void
    {
        $this->payOn('2026-09-10 10:00');
        $this->s->at('2026-11-05 10:00');
        $this->file('2026-10-01', '2026-11-01');

        $this->assertSame([], $this->coverage(10));
    }

    public function test_a_payment_the_files_cover_but_never_pay_out_is_a_warning(): void
    {
        $this->payOn('2026-09-10 10:00');
        $this->s->at('2026-10-05 10:00');
        $this->file('2026-09-01', '2026-10-04');
        $this->proveBankStatements(2026, 9);

        $preview = app(MonthCloseService::class)->preview(2026, 9);
        $this->assertStringContainsString('1 CHIP payment', implode(' ', $preview['warnings']));
        $this->assertNull($preview['blocked_reason']);
    }

    public function test_an_old_gap_carried_forward_still_needs_its_note_and_moves_no_profit(): void
    {
        $this->s->at('2026-10-05 10:00');
        $this->close(9, -1_094, 'Two payouts from before the books began.');
        $this->s->at('2026-11-05 10:00');

        $this->assertSame(-1_094, app(MonthCloseService::class)->preview(2026, 10)['previous_gap_sen']);
        $close = $this->close(10, -1_094, 'Carried from September, nothing new.');
        $this->assertSame(0, $this->reconciliationDifference($close));
    }

    public function test_a_new_difference_that_cancels_an_old_gap_is_not_hidden(): void
    {
        $this->s->at('2026-10-05 10:00');
        $this->close(9, -1_094, 'Two payouts from before the books began.');
        $this->s->at('2026-11-05 10:00');

        try {
            $this->close(10, 0, null);
            $this->fail('A RM10.94 change was posted with no note.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('RM10.94', $e->errors()['gap_note'][0]);
        }

        $close = $this->close(10, 0, 'The founder returned the RM10.94 on 5 October.');
        $this->assertSame(1_094, $this->reconciliationDifference($close));
    }

    /**
     * ADR-083 2026-12-29 second addendum, decision 1: over six months of a gap
     * that moves, is mistyped and clears, the accountant's profit is the
     * Summary's, and the balance sheet carries the whole gap.
     */
    public function test_a_difference_waits_in_suspense_and_never_touches_the_profit(): void
    {
        $this->payOn('2026-09-10 10:00');
        $this->s->at('2026-09-12 12:00')->settleChip();
        foreach ([[2026, 9, -1_094], [2026, 10, -1_095], [2026, 11, -1_094], [2026, 12, 0], [2027, 1, 100_000], [2027, 2, 0]] as [$year, $month, $gap]) {
            $this->s->at(Carbon::create($year, $month, 1)->addMonthNoOverflow()->addDays(4)->toDateString().' 10:00');
            $close = $this->close($month, $gap, 'Known cause.', $year)->fresh();
            $statements = app(AccountantStatements::class)->for($close);

            $label = "{$year}-{$month}";
            $this->assertSame(MonthlyAccountingSummaryService::netProfit($close->profit_lines), $statements['profit_and_loss']['profit_before_tax']['month'], $label);
            $suspense = collect($statements['trial_balance'])->firstWhere('code', '2990');
            $this->assertSame($gap, ($suspense['credit_sen'] ?? 0) - ($suspense['debit_sen'] ?? 0), $label);
            $this->assertSame(0, $statements['balance_sheet']['check']['now'], $label);
        }
    }

    /** What the close posted to suspense, credit positive. */
    private function reconciliationDifference(AccountingPeriodClose $close): int
    {
        $this->assertNotEmpty(app(AccountantStatements::class)->for($close));

        return collect($close->fresh()->journal)->where('account', 'reconciliation_difference')->sum(fn (array $r) => $r['credit_sen'] - $r['debit_sen']);
    }
}
