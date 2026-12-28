<?php

namespace Tests\Feature\Services\Accounting;

use App\Models\AccountingPeriodClose;
use App\Models\BudgetEnvelope;
use App\Models\PlatformSettings;
use App\Services\Accounting\AccountantStatements;
use App\Services\Accounting\AccountingOverviewService;
use App\Services\Accounting\CloseJournal;
use App\Services\Accounting\EnvelopePostingType;
use App\Services\Accounting\ExpenseCategory;
use App\Services\Accounting\MonthCloseService;
use App\Services\Accounting\MonthlyAccountingSummaryService as Summary;
use App\Services\Voucher\VoucherCosts;
use App\Services\Voucher\VoucherService;
use Database\Seeders\FinancialScenario\FinancialScenario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * ADR-083 2026-12-29 addendum, decision 4: one list says what a month earned
 * after everything it spent, and the page, the journal and the accountant's
 * profit before tax all come to it.
 */
class NetProfitTest extends TestCase
{
    use RefreshDatabase;

    private FinancialScenario $s;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.accounting_disk'));
        Storage::fake(config('filesystems.wallet_receipts_disk'));
        $this->s = FinancialScenario::boot('2026-09-01 09:00');
        PlatformSettings::current()->update(['marketing_voucher_envelope_id' => BudgetEnvelope::query()->value('id')]);
        $this->s->at('2026-09-01 09:10')->fundCompany(2_000_000);
        $this->s->at('2026-09-01 09:20')->supplierTransfer($this->s->apiSupplier, 300_000);
    }

    /** Every line the journal posts to the profit and loss moves the net profit by the same amount, and nothing else does. */
    public function test_the_journal_and_the_net_profit_read_the_same_lines_with_the_same_signs(): void
    {
        $terms = Summary::PROFIT_TERMS + Summary::AFTER_PROFIT_TERMS;
        $this->assertCount(count(Summary::PROFIT_TERMS) + count(Summary::AFTER_PROFIT_TERMS), $terms, 'A line is a term once.');

        $journal = array_filter(array_map(fn (array $postings) => -array_sum(array_column($postings, 1)), CloseJournal::PROFIT_LINE_ACCOUNTS));
        // By category in the journal, one line in the summary.
        $journal['envelope_manual_expenses_sen'] = -1;

        ksort($terms);
        ksort($journal);
        $this->assertSame($terms, $journal);
    }

    public function test_a_marketing_voucher_lowers_the_net_profit_as_it_lowers_the_accountants(): void
    {
        $this->s->at('2026-09-22 09:00')->postEnvelope(EnvelopePostingType::Expense, 3_000, category: ExpenseCategory::Software);
        $this->s->at('2026-09-23 10:00');
        $this->voucher(4_300, '2026-10-10');

        $this->s->at('2026-10-05 10:00');
        $september = $this->assertNetIsTheAccountants(9);
        $this->assertSame(-7_300 + $september->operating_profit_sen, Summary::netProfit($september->profit_lines));
        $this->assertSame(Summary::netProfit($september->profit_lines), app(AccountingOverviewService::class)->forMonth(2026, 9)['net_sen']);

        // Its unspent balance comes back in October, and lifts October, not September.
        $this->s->at('2026-10-20 10:00');
        app(VoucherCosts::class)->sweepExpired();
        $this->s->at('2026-11-05 10:00');
        $october = $this->assertNetIsTheAccountants(10);
        $this->assertSame(4_300 + $october->operating_profit_sen, Summary::netProfit($october->profit_lines));
    }

    /** The close itself refuses a journal whose profit is not the page's. */
    public function test_a_close_whose_journal_profit_differs_from_its_lines_is_refused(): void
    {
        $this->s->at('2026-10-05 10:00');
        $close = $this->s->closeMonth(2026, 9);
        // A line the envelopes never spent: what a new cost mapped on one side only would look like.
        $close->profit_lines = [...$close->profit_lines, 'envelope_manual_expenses_sen' => 500];

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('RM5.00');
        app(CloseJournal::class)->freeze($close);
    }

    private function voucher(int $sen, string $expiresOn): void
    {
        app(VoucherService::class)->issue('a@example.test', $sen, 'Giveaway', $expiresOn, $this->s->admin->id, null, $this->primaryAffiliate()->id);
    }

    private function assertNetIsTheAccountants(int $month): AccountingPeriodClose
    {
        $net = app(MonthCloseService::class)->preview(2026, $month)['net_sen'];
        $close = $this->s->closeMonth(2026, $month)->fresh();
        $gapMoved = collect($close->journal)->where('account', 'reconciliation_difference')->sum(fn (array $r) => $r['credit_sen'] - $r['debit_sen']);
        $this->assertSame($net, app(AccountantStatements::class)->for($close)['profit_and_loss']['profit_before_tax']['month'] - $gapMoved);

        return $close;
    }
}
