<?php

namespace Tests\Feature\Services\Accounting;

use App\Models\AccountingPeriodClose;
use App\Models\AdminUser;
use App\Models\BudgetEnvelope;
use App\Models\CashAccount;
use App\Models\Order;
use App\Models\PaymentSettlement;
use App\Models\PlatformSettings;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierTransfer;
use App\Models\Voucher;
use App\Services\Accounting\BudgetEnvelopeService;
use App\Services\Accounting\CashPositionService;
use App\Services\Accounting\ClosedMonthCheck;
use App\Services\Accounting\EnvelopePostingType;
use App\Services\Accounting\ExpenseCategory;
use App\Services\Accounting\FundType;
use App\Services\Accounting\MonthCloseService;
use App\Services\Accounting\MonthlyAccountingSummaryService;
use App\Services\Accounting\PaidFrom;
use App\Services\Accounting\SupplierLedgerEntryType;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Order\DeliveryStatus;
use App\Services\Voucher\VoucherService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\Concerns\ProvesBankStatements;
use Tests\TestCase;

/**
 * ADR-083 2026-10-10 addendum, decisions 9–14 — the month close.
 */
class MonthCloseServiceTest extends TestCase
{
    use ProvesBankStatements;
    use RefreshDatabase;

    private AdminUser $admin;

    private BudgetEnvelope $capital;

    private BudgetEnvelope $marketing;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.accounting_disk'));
        $this->proveBankStatements(2026, 9);
        $this->proveBankStatements(2026, 10);
        Carbon::setTestNow('2026-11-05 10:00:00');
        $this->admin = AdminUser::factory()->create();
        $this->capital = BudgetEnvelope::query()->firstOrCreate(['name' => 'Capital Rolling']);
        $this->marketing = BudgetEnvelope::query()->firstOrCreate(['name' => 'Marketing']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function closes(): MonthCloseService
    {
        return app(MonthCloseService::class);
    }

    private function cash(int $sen): array
    {
        return [$this->statement(CashAccount::query()->value('id'), $sen)];
    }

    private function deliveredOrder(int $selling, string $paidAt, array $attributes = []): Order
    {
        return Order::factory()->delivered()->create([
            'selling_price' => $selling, 'cost_price' => 0, 'transaction_fee' => 0, 'final_amount' => $selling,
            'paid_at' => $paidAt, 'delivered_at' => $paidAt, ...$attributes,
        ]);
    }

    private function close(int $year, int $month, int $allocateToCapital, int $cash = 0, ?string $note = 'test'): AccountingPeriodClose
    {
        $lines = $allocateToCapital === 0 ? [] : [['budget_envelope_id' => $this->capital->id, 'amount_sen' => $allocateToCapital]];

        return $this->closes()->close($year, $month, $lines, $this->cash($cash), $note, $this->admin->id);
    }

    private function assertRejected(string $key, callable $action): void
    {
        try {
            $action();
            $this->fail("Expected a validation error on {$key}.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());
        }
    }

    /**
     * Decision 13's identity on a whole month that touches every module:
     * director loan, supplier top-up, a delivered order drawn from the
     * supplier, an order still in flight, a failed order compensated with a
     * voucher, admin-issued voucher, an envelope expense, CHIP not yet settled. Assets
     * and claims must meet exactly, and the envelope check must agree.
     */
    public function test_cash_equation_balances_to_zero_across_every_module(): void
    {
        // Every money record carries its proof, or the close is refused (ADR-083 2026-11-25 addendum).
        $receipt = fn () => UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf');
        $envelopes = new BudgetEnvelopeService;
        $envelopes->post(EnvelopePostingType::Funding, [['budget_envelope_id' => $this->capital->id, 'amount_sen' => 100000]], '2026-09-15', 'loan', $this->admin->id, counterparty: PaidFrom::directors()[0], fundType: FundType::Loan, receipt: $receipt());

        $supplier = Supplier::query()->create(['name' => 'Digiflazz', 'slug' => 'digiflazz', 'api_config' => [], 'currency' => 'IDR']);
        $transfer = SupplierTransfer::query()->create([
            'transferred_on' => '2026-09-16', 'supplier_id' => $supplier->id, 'source_channel' => 'wise',
            'amount_myr_sent' => 50000, 'fee_myr' => 0, 'currency' => 'IDR', 'amount_foreign_received' => '50000.0000',
            'receipt_path' => $receipt()->store('accounting/supplier-transfers/2026/09', config('filesystems.accounting_disk')),
        ]);
        $supplierEntry = fn (string $type, string $amount, string $refType, int $refId, string $at) => SupplierLedgerEntry::query()->forceCreate([
            'supplier_id' => $supplier->id, 'type' => $type, 'amount' => $amount, 'currency' => 'IDR',
            'reference_type' => $refType, 'reference_id' => $refId, 'created_at' => $at,
        ]);
        $supplierEntry(SupplierLedgerEntryType::Topup->value, '50000', 'supplier_transfer', $transfer->id, '2026-09-16 02:00:00');

        $chip = fn (array $attrs) => ['payment_gateway' => 'chip', 'payment_ref' => 'chip-'.uniqid(), 'transaction_fee' => 100, 'final_amount' => $attrs['selling_price'] + 100, ...$attrs];

        $delivered = Order::factory()->delivered()->create($chip(['selling_price' => 10000, 'cost_price' => 9000, 'supplier_id' => $supplier->id, 'paid_at' => '2026-09-20 02:00:00', 'delivered_at' => '2026-09-20 02:00:00']));
        $supplierEntry(SupplierLedgerEntryType::OrderDrawdown->value, '-9000', 'order', $delivered->id, '2026-09-20 02:00:00');

        Order::factory()->create($chip(['selling_price' => 2000, 'cost_price' => 1800, 'paid_at' => '2026-09-25 02:00:00', 'delivery_status' => DeliveryStatus::Pending]));

        $failed = Order::factory()->create($chip(['selling_price' => 3000, 'cost_price' => 2700, 'paid_at' => '2026-09-26 02:00:00', 'delivery_status' => DeliveryStatus::Failed]));
        $voucher = fn (array $attrs) => tap(Voucher::query()->create([
            'affiliate_id' => $failed->affiliate_id, 'code' => 'V'.uniqid(), 'customer_email' => 'a@example.com', 'status' => 'active', 'reason' => 'x', ...$attrs,
        ]))->forceFill(['created_at' => '2026-09-26 03:00:00'])->save();
        $voucher(['order_id' => $failed->id, 'amount' => 3000, 'remaining' => 3000]);
        // ADR-153: an admin-issued voucher is charged to the Marketing envelope when issued, not to operating profit.
        PlatformSettings::current()->update(['marketing_voucher_envelope_id' => $this->marketing->id]);
        $this->travelTo('2026-09-26 03:00:00');
        app(VoucherService::class)->issue('a@example.com', 200, 'x', null, $this->admin->id, null, $failed->affiliate_id);
        $this->travelTo('2026-11-05 10:00:00');

        $envelopes->post(EnvelopePostingType::Expense, [['budget_envelope_id' => $this->marketing->id, 'amount_sen' => -500]], '2026-09-28', 'ads', $this->admin->id, expenseCategory: ExpenseCategory::Advertising, receipt: $receipt());

        // CHIP's files run past the month's end, so the three unsettled payments are in transit, not missing a file.
        PaymentSettlement::query()->create([
            'gateway' => 'chip', 'date_from' => '2026-09-20', 'date_to' => '2026-10-02', 'status' => 'matched', 'original_filename' => 'chip.xlsx',
            'matched_gross_sen' => 0, 'matched_fee_sen' => 0, 'matched_net_sen' => 0, 'file_gross_sen' => 0, 'file_fee_sen' => 0, 'file_net_sen' => 0,
        ]);

        $preview = $this->closes()->preview(2026, 9);
        // 10000 revenue − 9000 cost (the drawdown at the blended RM0.01 rate); the voucher is on its envelope.
        $this->assertSame(1000, $preview['operating_profit_sen']);
        $this->assertSame(1000, $preview['allocate_sen']);

        // Cash: 100000 loan in − 50000 to the supplier − 500 expense.
        $close = $this->close(2026, 9, 1000, cash: 49500, note: null);

        $equation = $close->equation;
        $this->assertSame(41000, $equation['assets']['supplier_prepaid_sen']); // 41,000 units left × RM0.01
        $this->assertSame(10100 + 2100 + 3100 - 3 * 100, $equation['assets']['chip_unsettled_net_sen']);
        // The same total as when the voucher lowered operating profit: only the envelope bearing it moved.
        $this->assertSame(100000 - 500 - 200 + 1000, $equation['claims']['envelopes_sen']);
        $this->assertSame(2000, $equation['claims']['orders_undelivered_sen']);
        $this->assertSame(3000 + 200, $equation['claims']['vouchers_outstanding_sen']);
        $this->assertSame(0, $close->gap_sen);
        $this->assertSame($equation['claims']['envelopes_sen'], $equation['envelope_identity_sen']);

        // ADR-083 2026-11-25 addendum, decision 3: the rows behind every figure are frozen with it and add up to it.
        $lines = $close->position_lines;
        foreach (['assets', 'claims'] as $side) {
            foreach ($equation[$side] as $key => $total) {
                $this->assertSame($total, array_sum(array_column($lines[$key] ?? [], 'amount_sen')), "{$key} rows must add up to its figure");
            }
        }
        $this->assertSame(['Digiflazz'], array_column($lines['supplier_prepaid_sen'], 'label'));
        $this->assertCount(3, $lines['chip_unsettled_net_sen']);
        $this->assertSame([2000], array_column($lines['orders_undelivered_sen'], 'amount_sen'));
        $this->assertEqualsCanonicalizing([3000, 200], array_column($lines['vouchers_outstanding_sen'], 'amount_sen'));
        $this->assertEqualsCanonicalizing([100000 + 1000, -500 - 200], array_column($lines['envelopes_sen'], 'amount_sen')); // Capital Rolling, Marketing
    }

    public function test_close_allocates_exactly_the_operating_profit_dated_on_the_last_day(): void
    {
        $this->deliveredOrder(1500, '2026-09-10 02:00:00');

        $this->assertRejected('lines', fn () => $this->close(2026, 9, 1400));

        $close = $this->closes()->close(2026, 9, [
            ['budget_envelope_id' => $this->capital->id, 'amount_sen' => 1000],
            ['budget_envelope_id' => $this->marketing->id, 'amount_sen' => 500],
        ], $this->cash(0), 'gap explained', $this->admin->id);

        $posting = $close->posting;
        $this->assertSame(EnvelopePostingType::ProfitAllocation, $posting->type);
        $this->assertSame('2026-09-30', $posting->transaction_date->toDateString());
        $this->assertSame(1500, $close->allocated_sen);
        $this->assertSame(1000, $this->capital->balanceSen());
        $this->assertSame(500, $this->marketing->balanceSen());
    }

    /** Decision 10: a loss month allocates negatively. */
    public function test_a_loss_month_allocates_negatively(): void
    {
        // Sold for RM10, cost RM17 (ADR-153: an admin voucher no longer makes a loss here; its envelope bears it).
        $this->deliveredOrder(1000, '2026-09-10 02:00:00', ['cost_price' => 1700]);

        $close = $this->close(2026, 9, -700);

        $this->assertSame(-700, $close->allocated_sen);
        $this->assertSame(-700, $this->capital->balanceSen());
    }

    public function test_a_zero_month_closes_without_a_posting(): void
    {
        $close = $this->close(2026, 9, 0);

        $this->assertNull($close->budget_envelope_posting_id);
    }

    public function test_months_close_in_order_once_ended_in_kuala_lumpur_and_only_once(): void
    {
        $this->assertRejected('period', fn () => $this->close(2026, 8, 0)); // before the first period
        $this->assertRejected('period', fn () => $this->close(2026, 10, 0)); // September not closed yet

        Carbon::setTestNow('2026-09-30 15:59:59'); // 30 Sep 23:59:59 KL
        $this->assertRejected('period', fn () => $this->close(2026, 9, 0));

        Carbon::setTestNow('2026-09-30 16:00:00'); // 1 Oct 00:00 KL
        $this->close(2026, 9, 0);
        $this->assertRejected('period', fn () => $this->close(2026, 9, 0));
    }

    /** Decision 12: a closed month is never rewritten; its drift is carried into the next close. */
    /**
     * ADR-083 2026-11-25 (Monthly Summary speed) addendum, decision 3: the
     * preview reads each earlier close's stored live figure; the nightly
     * check refreshes it and alerts on movement; close() always recomputes.
     */
    public function test_drift_in_a_closed_month_is_carried_into_the_next_close(): void
    {
        $alerter = Mockery::spy(BackupFailureAlerter::class);
        $this->app->instance(BackupFailureAlerter::class, $alerter);

        $this->deliveredOrder(1000, '2026-09-10 02:00:00');
        $this->close(2026, 9, 1000);

        // A late correction lands in September after its close.
        $this->deliveredOrder(300, '2026-09-29 02:00:00');
        $this->deliveredOrder(2000, '2026-10-10 02:00:00');

        // Until the nightly check, the preview reads September's figure as stored at its close...
        $preview = $this->closes()->preview(2026, 10);
        $this->assertSame(2000, $preview['operating_profit_sen']);
        $this->assertSame(0, $preview['prior_adjustment_sen']);
        $this->assertSame('2026-11-05T10:00:00+00:00', $preview['prior_checked_at']);
        // ...but the close recomputes, so it can't allocate a stale figure.
        $this->assertRejected('lines', fn () => $this->close(2026, 10, 2000));

        app(ClosedMonthCheck::class)->run();
        $alerter->shouldHaveReceived('alert')->once()->withArgs(fn (string $context, string $message, string $area) => str_contains($message, 'September 2026') && str_contains($message, 'RM3.00') && $area === 'Accounting');
        $this->assertSame(300, $this->closes()->preview(2026, 10)['prior_adjustment_sen']);
        $this->assertSame(300, $this->closes()->preview(2026, 9)['close']['drift_sen']);

        // A second check with nothing new moved stays quiet.
        app(ClosedMonthCheck::class)->run();
        $alerter->shouldHaveReceived('alert')->once();

        $october = $this->close(2026, 10, 2300);
        $this->assertSame(2000, $october->operating_profit_sen);
        $this->assertSame(300, $october->prior_adjustment_sen);
        $this->assertSame(1000, AccountingPeriodClose::query()->whereDate('period_month', '2026-09-01')->value('allocated_sen'));

        // Already carried: the next close owes nothing more for September.
        $this->assertSame(0, $this->closes()->preview(2026, 11)['prior_adjustment_sen']);
    }

    /** Decision 2 of the 2026-11-25 Monthly Summary speed addendum: the page's journal lines come with the close preview. */
    public function test_the_preview_carries_the_months_journal_lines(): void
    {
        $this->deliveredOrder(1000, '2026-10-10 02:00:00');

        $this->assertSame(app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 10), $this->closes()->preview(2026, 10)['lines']);
    }

    /** A close written before the stored figure existed is computed live until the first check. */
    public function test_a_close_never_checked_is_read_live(): void
    {
        $this->deliveredOrder(1000, '2026-09-10 02:00:00');
        $this->close(2026, 9, 1000);
        AccountingPeriodClose::query()->update(['live_operating_profit_sen' => null, 'live_checked_at' => null]);
        $this->deliveredOrder(300, '2026-09-29 02:00:00');

        $preview = $this->closes()->preview(2026, 10);
        $this->assertSame(300, $preview['prior_adjustment_sen']);
        $this->assertNull($preview['prior_checked_at']);
    }

    public function test_only_the_latest_close_reopens_and_it_voids_the_allocation(): void
    {
        $this->deliveredOrder(1000, '2026-09-10 02:00:00');
        $september = $this->close(2026, 9, 1000);
        $october = $this->close(2026, 10, 0);

        $this->assertRejected('close', fn () => $this->closes()->reopen($september, 'wrong', $this->admin->id));
        $this->assertRejected('posting', fn () => (new BudgetEnvelopeService)->void($september->posting, 'direct', $this->admin->id));

        $this->closes()->reopen($october, 'redo', $this->admin->id);
        $this->closes()->reopen($september, 'redo', $this->admin->id);

        $this->assertSame(0, $this->capital->balanceSen());
        $this->assertNotNull($september->fresh()->voided_at);
        $this->assertNull($this->closes()->preview(2026, 9)['blocked_reason']);

        $again = $this->close(2026, 9, 1000);
        $this->assertSame(0, $again->prior_adjustment_sen);
        $this->assertSame(1000, $this->capital->balanceSen());
    }

    public function test_a_gap_above_rm1_needs_a_note_but_never_blocks(): void
    {
        $this->assertRejected('gap_note', fn () => $this->close(2026, 9, 0, cash: 101, note: null));
        $this->assertRejected('gap_note', fn () => $this->close(2026, 9, 0, cash: 101, note: '   '));

        $this->assertSame(101, $this->close(2026, 9, 0, cash: 101, note: 'transfer in transit')->gap_sen);
    }

    public function test_a_gap_of_at_most_rm1_needs_no_note(): void
    {
        $this->assertSame(100, $this->close(2026, 9, 0, cash: 100, note: null)->gap_sen);
    }

    public function test_every_active_cash_account_needs_a_balance_and_is_snapshotted_by_name(): void
    {
        $bank = CashAccount::query()->create(['name' => 'LWF Maybank']);
        CashAccount::query()->create(['name' => 'Old', 'is_active' => false]);
        $this->proveBankStatements(2026, 9);

        $this->assertRejected('cash_balances', fn () => $this->close(2026, 9, 0));

        $close = $this->closes()->close(2026, 9, [], [...$this->cash(40), $this->statement($bank->id, 60)], null, $this->admin->id);

        $this->assertSame(['Held by Farres (mixed)', 'LWF Maybank'], array_column($close->cash_balances, 'name'));
        $this->assertSame(100, CashPositionService::gapSen($close->equation, 100));
    }
}
