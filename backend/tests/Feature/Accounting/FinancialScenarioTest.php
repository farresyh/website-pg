<?php

namespace Tests\Feature\Accounting;

use App\Models\AccountingPeriodClose;
use App\Models\AdminUser;
use App\Models\Affiliate;
use App\Models\AffiliateUser;
use App\Models\BudgetEnvelopePosting;
use App\Models\LedgerEntry;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\PlatformSettings;
use App\Models\ResellerRebateLadder;
use App\Models\ResellerWalletTierChange;
use App\Models\SettledTransaction;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierTransfer;
use App\Models\Voucher;
use App\Models\Withdrawal;
use App\Services\Accounting\AccountantStatements;
use App\Services\Accounting\BudgetEnvelopeService;
use App\Services\Accounting\CashPositionService;
use App\Services\Accounting\ChartOfAccounts;
use App\Services\Accounting\CloseJournal;
use App\Services\Accounting\EnvelopePostingType;
use App\Services\Accounting\ExpenseCategory;
use App\Services\Accounting\FundType;
use App\Services\Accounting\GatewayPayoutSyncService;
use App\Services\Accounting\MonthCloseService;
use App\Services\Accounting\MonthlyAccountingSummaryService;
use App\Services\Accounting\PaidFrom;
use App\Services\Accounting\RecognisedRevenue;
use App\Services\Accounting\SupplierFundingService;
use App\Services\Accounting\TransactionRegisterService;
use App\Services\Affiliate\AffiliateEarningsService;
use App\Services\Auth\AccountOwnerType;
use App\Services\Campaign\CampaignFeeSchedule;
use App\Services\CustomerAnalytics\CustomerAnalyticsService;
use App\Services\CustomerAnalytics\CustomerFilters;
use App\Services\Dashboard\DashboardService;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Order\DeliveryStatus;
use App\Services\Pricing\PricingBasis;
use App\Services\Rebate\RebateClaimService;
use App\Services\Rebate\RebateMonthService;
use App\Services\Report\ReportBreakdowns;
use App\Services\Report\ReportBridges;
use App\Services\Report\ReportScope;
use App\Services\Report\ReportService;
use App\Services\Reseller\ResellerWalletService;
use App\Services\Withdrawal\WithdrawalPayoutService;
use App\Services\Withdrawal\WithdrawalStatus;
use Carbon\CarbonImmutable;
use Database\Seeders\FinancialScenario\FinancialScenario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * ADR-127 decision 13: cross-page invariants, proven on data the real
 * system produced (FinancialScenario). Each later ADR-127 PR adds the
 * invariant it makes true.
 */
class FinancialScenarioTest extends TestCase
{
    use RefreshDatabase;

    private FinancialScenario $scenario;

    private Order $crossMonth;

    private AccountingPeriodClose $septemberClose;

    /** @var array<string, Order> */
    private array $joki = [];

    /** @var list<Supplier> */
    private array $penjoki;

    private Order $memberOrder;

    private Order $resent;

    /** @var list<Order> */
    private array $idrOrders = [];

    private Withdrawal $withdrawal;

    /** @var list<array<string, mixed>> */
    private array $septemberRegisterAtClose;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.accounting_disk'));
        Storage::fake(config('filesystems.wallet_receipts_disk'));
        $this->scenario = FinancialScenario::boot('2026-09-01 09:00');
        $this->buildMonth();
    }

    private function buildMonth(): void
    {
        $s = $this->scenario;
        [$small, $mid, $large] = $s->packages;
        [$ffSmall, $ffMid] = $s->idrPackages;

        // The money around the orders: capital in, both suppliers funded
        // (the IDR one at a deposit rate better than the market's),
        // membership on, and CHIP paying out every week.
        $s->at('2026-09-01 09:10')->fundCompany(2_000_000);
        $s->at('2026-09-01 09:20')->supplierTransfer($s->apiSupplier, 300_000);
        $s->at('2026-09-01 09:30')->fundIdrSupplier(100_000, 3_750.0);
        $s->at('2026-09-01 09:40')->enableMembership();

        $s->at('2026-09-02 12:00')->subscribeMember(7001);
        $this->memberOrder = $s->at('2026-09-09 19:00')->pay($s->storefrontOrder($mid, customer: 7001, asMember: true));

        $this->idrOrders[] = $s->at('2026-09-04 15:00')->pay($s->storefrontOrder($ffSmall));
        $s->at('2026-09-15 08:00')->setIdrRate(0.000275);
        $this->idrOrders[] = $s->at('2026-09-18 16:00')->pay($s->storefrontOrder($ffMid));
        $s->at('2026-09-20 09:00')->fundIdrSupplier(50_000, 3_650.0);
        $s->at('2026-09-11 11:00')->walletTopupViaChip(50_000);

        // Failed, then resent on the same package: delivered, never compensated.
        $s->supplierAdapter->failNext();
        $this->resent = $s->at('2026-09-25 13:00')->pay($s->storefrontOrder($small));
        $s->at('2026-09-26 10:00')->resend($this->resent);

        $s->at('2026-09-03 10:00')->pay($s->storefrontOrder($small));
        $s->at('2026-09-05 21:30')->pay($s->storefrontOrder($mid, onAffiliateBrand: true));
        $s->at('2026-09-10 12:00')->resellerApiOrder($large);

        $s->supplierAdapter->costNext(900);
        $s->at('2026-09-12 09:00')->pay($s->storefrontOrder($mid));

        // The supplier's answer is unknown; the admin confirms it on the dashboard, charged RM1 over catalog.
        $s->supplierAdapter->ambiguousNext();
        $ambiguous = $s->at('2026-09-14 13:00')->pay($s->storefrontOrder($mid));
        $s->at('2026-09-15 09:30')->adminConfirmsDelivered($ambiguous, $mid->cost_price + 100);

        $s->supplierAdapter->failNext();
        $failed = $s->at('2026-09-20 15:00')->pay($s->storefrontOrder($small));
        $s->at('2026-09-21 10:00')->compensate($failed);

        // Paid at 23:50 on the last day of September, delivered ten minutes into October.
        $s->supplierAdapter->pendingNext();
        $this->crossMonth = $s->at('2026-09-30 23:50')->pay($s->storefrontOrder($large, onAffiliateBrand: true));
        $s->at('2026-10-01 00:10')->supplierDelivers($this->crossMonth);

        $s->at('2026-10-02 11:00')->pay($s->storefrontOrder($small));

        // Joki (ADR-126) at an 80% payout share: delivered, failed (the
        // penjoki gets nothing), reassigned (only the second is paid), and
        // one paid in September and finished in October.
        $this->penjoki = $s->at('2026-09-01 10:00')->enableJoki(80.0);
        [$amir, $budi] = $this->penjoki;
        $this->joki['delivered'] = $s->at('2026-09-06 20:00')->pay($s->jokiOrder(['Epic', 5, 0], ['Epic', 3, 0]));
        $s->at('2026-09-06 20:30')->assignJoki($this->joki['delivered'], $amir);
        $s->at('2026-09-08 22:00')->penjokiDelivers($this->joki['delivered']);

        $this->joki['failed'] = $s->at('2026-09-16 19:00')->pay($s->jokiOrder(['Epic', 5, 0], ['Epic', 4, 0]));
        $s->at('2026-09-16 19:10')->assignJoki($this->joki['failed'], $amir);
        $s->at('2026-09-17 23:00')->penjokiFails($this->joki['failed']);
        $s->at('2026-09-18 10:00')->compensate($this->joki['failed']);

        $this->joki['reassigned'] = $s->at('2026-09-22 18:00')->pay($s->jokiOrder(['Epic', 4, 0], ['Epic', 2, 0], express: true));
        $s->at('2026-09-22 18:05')->assignJoki($this->joki['reassigned'], $amir);
        $s->at('2026-09-23 09:00')->assignJoki($this->joki['reassigned'], $budi);
        $s->at('2026-09-24 21:00')->penjokiDelivers($this->joki['reassigned']);

        $this->joki['cross_month'] = $s->at('2026-09-29 21:00')->pay($s->jokiOrder(['Epic', 5, 0], ['Epic', 4, 0]));
        $s->at('2026-09-29 21:05')->assignJoki($this->joki['cross_month'], $budi);
        $s->at('2026-10-03 22:00')->penjokiDelivers($this->joki['cross_month']);

        // Paid in September, still with the supplier when September is closed.
        $s->supplierAdapter->pendingNext();
        $lateSeptember = $s->at('2026-09-29 20:00')->pay($s->storefrontOrder($mid));

        foreach (['2026-09-08', '2026-09-15', '2026-09-22', '2026-09-29', '2026-10-06'] as $day) {
            $s->at("{$day} 12:00")->settleChip();
        }
        $this->septemberClose = $s->at('2026-10-10 10:00')->closeMonth(2026, 9);
        $this->septemberRegisterAtClose = app(TransactionRegisterService::class)->rows(...MonthlyAccountingSummaryService::monthBounds(2026, 9));

        // After the close: the September order is delivered, the wallet moves, a failure is compensated.
        $s->at('2026-10-12 09:00')->supplierDelivers($lateSeptember);
        $s->at('2026-10-15 14:00')->resellerApiOrder($mid);
        $s->supplierAdapter->failNext();
        $octoberFailed = $s->at('2026-10-16 16:00')->pay($s->storefrontOrder($small));
        $s->at('2026-10-17 10:00')->compensate($octoberFailed);
        $this->idrOrders[] = $s->at('2026-10-18 20:00')->pay($s->storefrontOrder($ffSmall));
        $this->withdrawal = $s->at('2026-10-20 10:00')->affiliateWithdraws(100);
        $s->at('2026-10-20 12:00')->settleChip();
    }

    public function test_the_scenario_produces_every_outcome_it_scripts(): void
    {
        $this->assertSame(17, Order::query()->where('delivery_status', DeliveryStatus::Delivered->value)->count());
        $this->assertSame(3, Order::query()->where('delivery_status', DeliveryStatus::Failed->value)->count());
        $this->assertSame(1, Order::query()->whereNotNull('real_cost_price_sen')->whereJsonContains('supplier_response->manually_confirmed', true)->count());
        $this->assertSame(2, Order::query()->where('affiliate_profit', '>', 0)->count());
        $this->assertSame(2, Order::query()->whereNotNull('wallet_reseller_id')->count());
    }

    /** Invariant 6: selling = cost + platform profit + affiliate profit, with real cost after delivery. */
    public function test_every_delivered_order_conserves_its_selling_price(): void
    {
        Order::query()->where('delivery_status', DeliveryStatus::Delivered->value)->each(function (Order $o) {
            $cost = $o->real_cost_price_sen ?? $o->cost_price;
            $this->assertSame($o->selling_price, $cost + $o->platform_profit + $o->affiliate_profit, "order {$o->reference_number}");
        });
    }

    /**
     * ADR-126/127 2026-10-24 addenda: the agreed payout is the whole joki
     * cost. A penjoki is owed only for what they delivered; a failed or
     * moved-away order owes them nothing, and nothing goes through the
     * Budget Envelope.
     */
    public function test_a_penjoki_is_owed_only_the_payout_of_what_they_delivered(): void
    {
        [$amir, $budi] = $this->penjoki;
        $delivered = $this->joki['delivered']->fresh();
        $reassigned = $this->joki['reassigned']->fresh();
        $crossMonth = $this->joki['cross_month']->fresh();

        foreach ([$delivered, $reassigned, $crossMonth] as $o) {
            $this->assertSame(DeliveryStatus::Delivered, $o->delivery_status);
            $this->assertSame($o->cost_price, $o->real_cost_price_sen, "order {$o->reference_number}");
            $this->assertSame(intdiv($o->selling_price * 80, 100), $o->cost_price, "order {$o->reference_number}");
        }

        $this->assertEqualsWithDelta(-$delivered->cost_price / 100, (float) $amir->fresh()->supplierLedgerBalance(), 0.001);
        $this->assertEqualsWithDelta(-($reassigned->cost_price + $crossMonth->cost_price) / 100, (float) $budi->fresh()->supplierLedgerBalance(), 0.001);

        $failed = $this->joki['failed']->fresh();
        $this->assertSame(0, SupplierLedgerEntry::query()->where('reference_type', 'order')->where('reference_id', $failed->id)->count());
        $this->assertSame($failed->selling_price, Voucher::query()->where('order_id', $failed->id)->sole()->amount);

        $this->assertSame(0, BudgetEnvelopePosting::query()->whereIn('type', [EnvelopePostingType::Expense->value, EnvelopePostingType::DirectorPaidExpense->value])->count());
    }

    /** ADR-127 decision 6: a joki paid in September and finished in October is October revenue. */
    public function test_a_joki_finished_next_month_is_that_months_revenue(): void
    {
        $order = $this->joki['cross_month']->fresh();
        $this->assertSame('2026-10', $order->recognised_at->setTimezone('Asia/Kuala_Lumpur')->format('Y-m'));
    }

    /**
     * The cash equation closes to the sen. With the bank modelled, the
     * September close has no gap: every ringgit in the bank, at a supplier
     * or still with CHIP is owed to someone or allocated to an envelope.
     * CHIP's RM1-a-payment estimate on what is unsettled at month end
     * offsets the channel fee charged to the customer, whose difference
     * from CHIP's real fee is recognised when the payment settles.
     */
    public function test_the_cash_equation_closes_with_no_gap(): void
    {
        $this->assertGreaterThan(0, $this->septemberClose->equation['chip_unsettled_count']);
        $this->assertSame(0, $this->septemberClose->gap_sen, json_encode($this->septemberClose->equation));
    }

    /**
     * ADR-083 2026-10-25 addendum (§16 item 132): from October an IDR
     * supplier is costed at a moving weighted average, so deposits at
     * different rates in different months, and a balance correction, still
     * leave every close with no gap: each ringgit sent is a cost in some
     * month or still in the prepaid balance.
     */
    public function test_idr_deposits_at_changing_rates_leave_no_gap_at_any_close(): void
    {
        $s = $this->scenario;
        [$ffSmall, $ffMid] = $s->idrPackages;

        $s->at('2026-10-21 09:00')->fundIdrSupplier(80_000, 3_500.0);
        $s->at('2026-10-22 15:00')->pay($s->storefrontOrder($ffMid));
        $s->at('2026-10-27 12:00')->settleChip();
        $october = $s->at('2026-11-05 10:00')->closeMonth(2026, 10);

        $s->at('2026-11-06 09:00')->fundIdrSupplier(60_000, 3_900.0);
        $s->at('2026-11-10 15:00')->pay($s->storefrontOrder($ffSmall));
        $s->at('2026-11-12 15:00')->pay($s->storefrontOrder($ffMid));
        app(SupplierFundingService::class)->recordManualAdjustment(
            SupplierTransfer::query()->latest('id')->firstOrFail(), '-12345.0000', 'Scenario: supplier balance short', $s->admin->id,
        );
        $s->at('2026-11-24 12:00')->settleChip();
        $november = $s->at('2026-12-03 10:00')->closeMonth(2026, 11);

        $this->assertSame(0, $october->gap_sen, json_encode($october->equation));
        $this->assertSame(0, $november->gap_sen, json_encode($november->equation));
        $this->assertLessThan(0, $november->profit_lines['supplier_manual_adjustments_sen']);
    }

    /**
     * ADR-022 2026-12-10 addendum, decisions 2–4 and 27: Touch 'n Go paid
     * through HitPay, one payout booked on its arrival date and one on the
     * bank's date a day early, before HitPay calls it paid (as payout 3 was
     * on 2026-12-09). October cannot close until the founder records that
     * one; then it closes with no gap, and November's statement never
     * counts it twice.
     */
    public function test_hitpay_payouts_including_one_on_the_statement_a_day_early_leave_no_gap(): void
    {
        $s = $this->scenario;
        [$small, $mid] = $s->packages;

        $s->at('2026-10-20 10:00')->pay($s->storefrontOrder($small, channel: 'TNG_SCN'));
        $s->at('2026-10-22 09:30')->hitPayPaysOut('2026-10-23', '2026-10-23');
        $s->at('2026-10-23 18:00')->syncHitPay();
        $s->at('2026-10-27 12:00')->settleChip();
        $s->at('2026-10-29 10:00')->pay($s->storefrontOrder($mid, channel: 'TNG_SCN'));
        $early = $s->at('2026-10-31 09:30')->hitPayPaysOut('2026-11-01', '2026-10-31', paid: false);
        $s->at('2026-10-31 11:00')->pay($s->storefrontOrder($small, channel: 'TNG_SCN'));

        try {
            $s->at('2026-11-05 10:00')->closeMonth(2026, 10);
            $this->fail('October closed with a payout on its statement still unrecorded.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('not recorded yet', collect($e->errors())->flatten()->first());
        }

        $s->at('2026-11-05 10:05')->confirmHitPayBankDate($early, '2026-10-31');
        $october = $s->at('2026-11-05 10:10')->closeMonth(2026, 10);

        $this->assertSame(2, $s->hitPaySettledCount());
        $this->assertSame(0, $october->gap_sen, json_encode($october->equation));

        // HitPay turns it paid a day later; the sync leaves the recorded payout alone.
        $s->hitPayMarksPaid($early);
        $s->at('2026-11-06 18:00')->syncHitPay();
        $this->assertSame(2, $s->hitPaySettledCount());
    }

    /**
     * ADR-154 decision 15: a Singapore order paid in October is held in
     * transit at its MYR book; HitPay pays it in November at its own rate.
     * Both months close with no gap and a balanced journal, and November
     * shows the conversion on its own FX line while processing keeps only
     * the fee difference.
     */
    public function test_a_foreign_order_settled_next_month_closes_both_months_with_its_conversion_on_the_fx_line(): void
    {
        $s = $this->scenario;
        [$small] = $s->packages;

        $s->at('2026-10-27 12:00')->settleChip();
        $order = $s->at('2026-10-30 10:00')->pay($s->storefrontOrder($small, channel: 'TNG_SCN'));
        // Checkout abroad opens in PR 7; the order is made foreign once paid, keeping its MYR book.
        $order->forceFill(['region' => 'SG', 'currency' => 'SGD', 'charge_amount_minor' => 336])->save();
        $october = $s->at('2026-11-05 10:00')->closeMonth(2026, 10);
        $this->assertSame(0, $october->gap_sen, json_encode($october->equation));

        $paidMyr = $order->final_amount - 23;
        $s->at('2026-11-02 09:30')->hitPayPaysOut('2026-11-03', '2026-11-03', myrPaid: [$order->order_number => $paidMyr]);
        $s->at('2026-11-03 18:00')->syncHitPay();
        $s->at('2026-11-24 12:00')->settleChip();
        $november = $s->at('2026-12-03 10:00')->closeMonth(2026, 11);

        $this->assertSame(0, $november->gap_sen, json_encode($november->equation));
        $this->assertSame(-23, $november->profit_lines['foreign_exchange_gain_loss_sen']);
        $row = SettledTransaction::query()->where('gateway', 'hitpay')->sole();
        $this->assertSame([$paidMyr, 'SGD', 336], [$row->amount_sen, $row->charge_currency, $row->charge_amount_minor]);
        $this->assertFalse($row->hasGrossMismatch());
        $this->assertSame($order->transaction_fee - $order->gateway_fee_sen, $november->profit_lines['payment_processing_gain_loss_hitpay_sen']);

        $journal = $november->fresh()->journal;
        $this->assertSame(array_sum(array_column($journal, 'debit_sen')), array_sum(array_column($journal, 'credit_sen')));
        $this->assertSame(23, collect($journal)->where('account', 'foreign_exchange')->sum(fn (array $r) => $r['debit_sen'] - $r['credit_sen']));
        app(AccountantStatements::class)->for($november);
    }

    /**
     * ADR-022 2026-12-11 Curlec addendum, decision 19: a gateway that took a
     * payment in the month but whose settlements nothing can read (no payout
     * source, as Curlec before its sync) blocks the close, instead of leaving
     * money in transit that the bank already has.
     */
    public function test_a_gateway_whose_settlements_cannot_be_read_blocks_the_close(): void
    {
        $s = $this->scenario;
        [$small] = $s->packages;

        $s->at('2026-10-20 10:00')->pay($s->storefrontOrder($small, channel: 'TNG_SCN'));
        app()->offsetUnset('payout-source.hitpay');

        try {
            $s->at('2026-11-05 10:00')->closeMonth(2026, 10);
            $this->fail('October closed while HitPay settlements could not be read.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('HitPay settlements cannot be read yet (1 paid payment by the end of October 2026)', collect($e->errors())->flatten()->first());
        }

        $this->assertStringContainsString('HitPay: 1 paid payment(s) whose settlements cannot be read yet', implode("\n", app(GatewayPayoutSyncService::class)->attentionLines()));
    }

    /**
     * ADR-083 2026-12-09 addendum, decisions 4–7, 18, 24, 28: each close
     * freezes a balanced journal; its profit and loss is the month's net
     * result; summed from September, every balance-sheet account equals the
     * balance it stands for; a close made before the journal is built on
     * read to the same lines.
     */
    public function test_the_close_journal_balances_and_carries_every_balance(): void
    {
        $s = $this->scenario;
        $fees = app(CampaignFeeSchedule::class);
        $prepaid = $fees->createCampaign('KOL Prepaid', 20_000, '2026-10', null, $s->admin->id);
        $accrued = $fees->createCampaign('KOL Accrued', 15_000, '2026-10', null, $s->admin->id);
        $s->at('2026-10-21 09:00')->postEnvelope(EnvelopePostingType::Funding, 50_000, PaidFrom::Lokman, FundType::Loan);
        $s->at('2026-10-22 09:00')->postEnvelope(EnvelopePostingType::Expense, 3_000, category: ExpenseCategory::Software);
        $s->at('2026-10-23 09:00')->postEnvelope(EnvelopePostingType::DirectorPaidExpense, 1_200, PaidFrom::Wheng, category: ExpenseCategory::ProfessionalFees);
        $s->at('2026-10-24 09:00')->postEnvelope(EnvelopePostingType::Expense, 30_000, category: ExpenseCategory::Advertising, campaignId: $prepaid->id);
        $s->at('2026-10-27 12:00')->settleChip();
        $october = $s->at('2026-11-05 10:00')->closeMonth(2026, 10);
        $s->at('2026-11-06 09:00')->postEnvelope(EnvelopePostingType::Repayment, 10_000, PaidFrom::Lokman);
        $s->at('2026-11-07 09:00')->postEnvelope(EnvelopePostingType::Distribution, 5_000, PaidFrom::Farres);
        $s->at('2026-11-24 12:00')->settleChip();
        $november = $s->at('2026-12-03 10:00')->closeMonth(2026, 11);

        $previousGap = 0;
        $balances = [];
        foreach ([$this->septemberClose, $october, $november] as $close) {
            $journal = $close->fresh()->journal;
            $this->assertNotNull($journal);
            $this->assertSame(array_sum(array_column($journal, 'debit_sen')), array_sum(array_column($journal, 'credit_sen')));
            $net = fn (callable $keep) => array_sum(array_map(fn (array $r) => $keep($r['account']) ? $r['credit_sen'] - $r['debit_sen'] : 0, $journal));
            $this->assertSame($close->gap_sen - $previousGap, $net(fn (string $a) => $a === 'reconciliation_difference'));

            $p = $close->profit_lines;
            $netResult = $p['operating_profit_sen'] - $p['envelope_manual_expenses_sen'] - $p['kol_fees_accrued_sen'] - $p['clip_fees_accrued_sen'] - $p['marketing_vouchers_envelope_sen'];
            $this->assertSame($netResult, $net(fn (string $a) => ! ChartOfAccounts::isBalanceSheet($a) && $a !== 'reconciliation_difference'));

            foreach ($journal as $r) {
                $key = $r['account'].($r['ref'] === null ? '' : "|{$r['ref']}");
                $balances[$key] = ($balances[$key] ?? 0) + $r['debit_sen'] - $r['credit_sen'];
            }
            $previousGap = $close->gap_sen;
        }

        $bank = collect($november->cash_balances)->firstWhere('name', 'Scenario Bank');
        $this->assertSame($bank['balance_sen'], $balances["bank.{$bank['cash_account_id']}"]);
        $envelopes = app(BudgetEnvelopeService::class);
        $this->assertSame(-$envelopes->loanBalanceSen(PaidFrom::Lokman), $balances['director_loan.lokman']);
        $this->assertSame(-40_000, $balances['director_loan.lokman']);
        $this->assertSame(-1_200, $balances['director_loan.wheng']);
        $this->assertSame(-2_000_000, $balances['share_capital']);
        $this->assertSame(5_000, $balances['distributions']);
        // Decision 18: October's RM100 prepaid became RM100 owed, per campaign, never netted with the other KOL.
        $this->assertSame(0, $balances["prepaid_kol_fees|campaign:{$prepaid->id}"]);
        $this->assertSame(-10_000, $balances["kol_fees_payable|campaign:{$prepaid->id}"]);
        $this->assertSame(-30_000, $balances["kol_fees_payable|campaign:{$accrued->id}"]);
        $sumOf = fn (string $account) => array_sum(array_filter($balances, fn (string $k) => str_starts_with($k, $account), ARRAY_FILTER_USE_KEY));
        $this->assertSame($november->equation['assets']['supplier_prepaid_sen'], $sumOf('supplier_prepaid'));
        $this->assertSame(-$november->equation['claims']['vouchers_outstanding_sen'], $sumOf('customer_vouchers'));

        // Decision 17: the cash flow adds up to the change in the bank, in every column; the director-paid
        // expense moved no cash, so it is a non-cash item and not in the director loans.
        foreach ([$october, $november] as $close) {
            $cf = app(AccountantStatements::class)->for($close)['cash_flow'];
            foreach (['month', 'previous', 'ytd'] as $col) {
                $this->assertSame($cf['cash_end'][$col] - $cf['cash_start'][$col], $cf['change'][$col], "{$close->period_month->format('Y-m')} {$col}");
            }
        }
        $cf = app(AccountantStatements::class)->for($october)['cash_flow'];
        $this->assertSame(50_000, collect($cf['lines'])->firstWhere('label', AccountantStatements::CASH_FLOW_LINES['director_loans'][1])['month']);
        $this->assertSame([['label' => 'Expenses paid personally by directors, added to their loans', 'month' => 1_200]], $cf['non_cash']);
        $this->assertSame(-10_000, collect(app(AccountantStatements::class)->for($november)['cash_flow']['lines'])->firstWhere('label', AccountantStatements::CASH_FLOW_LINES['director_loans'][1])['month']);

        // The bank reconciliation: expected cash + the gap is the bank, and the reconciliation account mirrors the gap.
        $rec = app(AccountantStatements::class)->for($november)['bank_reconciliation'];
        $this->assertSame($rec['cash'], $rec['expected'] + $rec['gap']);
        $this->assertSame(-$november->gap_sen, $rec['reconciliation_balance']);
        $this->assertSame(collect($october->cash_balances)->sum('balance_sen'), array_sum(array_column($rec['accounts'], 'start')));

        // Decision 7: a close made before the journal existed is built on read, to the same lines.
        AccountingPeriodClose::query()->whereKey([$this->septemberClose->id, $october->id])->update(['journal' => null]);
        $retro = app(CloseJournal::class)->for($october->fresh());
        $this->assertTrue($retro['retro']);
        $this->assertNull($retro['warning']);
        $this->assertSame($october->journal, $retro['lines']);
    }

    /**
     * ADR-083 2026-12-09 addendum, decisions 4, 25, 27: the trial balance,
     * profit and loss and balance sheet come from the journals and agree:
     * the trial balance balances, the balance sheet balances at both dates,
     * the profit is the month's net result, and a year end folds the earlier
     * year's profit into retained earnings.
     */
    public function test_the_accountant_statements_agree_with_the_journals_and_each_other(): void
    {
        $s = $this->scenario;
        $s->at('2026-10-22 09:00')->postEnvelope(EnvelopePostingType::Expense, 3_000, category: ExpenseCategory::Software);
        $s->at('2026-10-27 12:00')->settleChip();
        $october = $s->at('2026-11-05 10:00')->closeMonth(2026, 10);
        $netResult = fn (AccountingPeriodClose $c) => $c->profit_lines['operating_profit_sen'] - $c->profit_lines['envelope_manual_expenses_sen'] - $c->profit_lines['kol_fees_accrued_sen'] - $c->profit_lines['clip_fees_accrued_sen'] - $c->profit_lines['marketing_vouchers_envelope_sen'];
        $september = $this->septemberClose;

        $books = app(AccountantStatements::class)->for($october);
        $this->assertSame(array_sum(array_column($books['trial_balance'], 'debit_sen')), array_sum(array_column($books['trial_balance'], 'credit_sen')));
        $this->assertSame(['now' => 0, 'previous' => 0], $books['balance_sheet']['check']);
        $pbt = $books['profit_and_loss']['profit_before_tax'];
        // Gaps are 0 in the scenario, so the reconciliation difference adds nothing.
        $this->assertSame([$netResult($october), $netResult($september), $netResult($september) + $netResult($october)], [$pbt['month'], $pbt['previous'], $pbt['ytd']]);
        $this->assertSame('1 September 2026', $books['year_start']);
        $this->assertNotSame([], $books['profit_and_loss']['sections'][0]['rows']);
        $bank = collect($books['balance_sheet']['sections'][0]['rows'])->firstWhere('account', 'Bank – Scenario Bank');
        $this->assertSame(collect($october->cash_balances)->firstWhere('name', 'Scenario Bank')['balance_sen'], $bank['now']);

        // Decision 25: with a first year ending 30 September 2026, October starts a new year.
        PlatformSettings::current()->update(['first_financial_year_end' => '2026-09-30']);
        $books = app(AccountantStatements::class)->for($october);
        $this->assertSame('1 October 2026', $books['year_start']);
        $this->assertSame($netResult($october), $books['profit_and_loss']['profit_before_tax']['ytd']);
        $this->assertSame(['now' => 0, 'previous' => 0], $books['balance_sheet']['check']);
        $equity = collect($books['balance_sheet']['sections'][2]['rows'])->keyBy('account');
        $this->assertSame($netResult($september), $equity['Retained earnings']['now']);
        $this->assertSame($netResult($october), $equity['Profit for the year to date']['now']);
        $this->assertSame(array_sum(array_column($books['trial_balance'], 'debit_sen')), array_sum(array_column($books['trial_balance'], 'credit_sen')));
    }

    /** Decision 28: a figure the journal misses moves its residual and not the gap, and the close is refused. */
    public function test_a_close_whose_journal_misses_a_figure_is_refused(): void
    {
        $s = $this->scenario;
        $s->at('2026-10-22 09:00')->postEnvelope(EnvelopePostingType::Expense, 3_000, category: ExpenseCategory::Software);
        // Dated into closed September behind the guard's back, so no month's profit and loss carries it.
        BudgetEnvelopePosting::query()->latest('id')->firstOrFail()->forceFill(['transaction_date' => '2026-09-15'])->saveQuietly();

        try {
            $s->at('2026-11-05 10:00')->closeMonth(2026, 10);
            $this->fail('The close should be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('out by RM30.00', $e->errors()['journal'][0]);
        }
        $this->assertSame(1, AccountingPeriodClose::query()->active()->count());
    }

    /**
     * ADR-134 decisions 3, 6, 9–11: a pooled deposit's transfer fee is unit
     * cost, never also a bank-fee expense, and every order's landed cost is
     * exactly what COGS charges it, so the per-order and funded figures are
     * one number and each close still leaves no gap.
     */
    public function test_pooled_transfer_fees_are_stock_cost_and_orders_cost_what_cogs_says(): void
    {
        $s = $this->scenario;
        [$ffSmall, $ffMid] = $s->idrPackages;
        $before = app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 10);

        $s->at('2026-10-21 09:00')->fundIdrSupplier(80_000, 3_500.0, 1_466);
        $s->at('2026-10-22 15:00')->pay($s->storefrontOrder($ffMid));
        $s->at('2026-10-27 12:00')->settleChip();
        $october = $s->at('2026-11-05 10:00')->closeMonth(2026, 10);

        $s->at('2026-11-06 09:00')->fundIdrSupplier(60_000, 3_900.0, 1_200);
        $s->at('2026-11-10 15:00')->pay($s->storefrontOrder($ffSmall));
        $s->at('2026-11-12 15:00')->pay($s->storefrontOrder($ffMid));
        $s->at('2026-11-24 12:00')->settleChip();
        $november = $s->at('2026-12-03 10:00')->closeMonth(2026, 11);

        $this->assertSame(0, $october->gap_sen, json_encode($october->equation));
        $this->assertSame(0, $november->gap_sen, json_encode($november->equation));
        $this->assertSame($before['bank_transfer_fees_sen'], $october->profit_lines['bank_transfer_fees_sen']);
        $this->assertSame($before['supplier_prepaid_topup_sen'] + 80_000 + 1_466, $october->profit_lines['supplier_prepaid_topup_sen']);
        $this->assertSame(0, $november->profit_lines['cogs_funding_difference_sen']);
        $this->assertSame(0, Order::query()->where('paid_at', '>=', '2026-10-01')->where('cost_rate', Order::COST_RATE_MARKET)->count());
    }

    /**
     * ADR-086 2026-10-25 addendum: one order, one place. A reseller-wallet
     * order carries the primary brand's affiliate_id but counts toward its
     * Reseller only, on every view that splits by Affiliate: Reports'
     * breakdown and filter, Customer Analytics' filter, the Affiliates
     * list and the Report Assistant's view. So the brands plus the
     * resellers add up to the whole, never more.
     */
    public function test_a_wallet_order_counts_toward_its_reseller_only(): void
    {
        $s = $this->scenario;
        $reports = app(ReportService::class);
        [$from, $to] = self::month(2026, 9);
        $wallet = Order::query()->whereNotNull('wallet_reseller_id')->where('payment_status', 'paid')->where('is_test', false);
        $this->assertGreaterThan(0, (clone $wallet)->count());
        $this->assertSame(0, (clone $wallet)->where('affiliate_id', '!=', $s->platform->id)->count(), 'the premise: a wallet order carries the primary brand');

        $total = $reports->summary($from, $to, ReportScope::all())['total_sales'];
        $brands = array_sum(array_column(app(ReportBreakdowns::class)->affiliateBreakdown($from, $to, ReportScope::all()), 'sales'));
        $resellers = array_sum(array_column(array_filter(app(ReportBreakdowns::class)->resellerBreakdown($from, $to, ReportScope::all()), fn ($r) => $r['reseller_id'] !== null), 'sales'));
        $this->assertGreaterThan(0, $resellers);
        $this->assertSame($total, $brands + $resellers);

        $byFilter = $reports->summary($from, $to, new ReportScope(affiliateId: $s->platform->id))['total_sales'] + $reports->summary($from, $to, new ReportScope(affiliateId: $s->affiliate->id))['total_sales'];
        $this->assertSame($total, $byFilter + $resellers);
        $this->assertSame([], array_filter(app(ReportBreakdowns::class)->resellerBreakdown($from, $to, new ReportScope(affiliateId: $s->platform->id)), fn ($r) => $r['reseller_id'] !== null));

        $storefront = Order::query()->where('affiliate_id', $s->platform->id)->whereNull('wallet_reseller_id')->where('payment_status', 'paid')->where('is_test', false);
        $analytics = app(CustomerAnalyticsService::class)->stats(new CustomerFilters(affiliateId: $s->platform->id));
        $this->assertSame((clone $storefront)->distinct()->count('customer_email'), $analytics['total_customers']);

        Sanctum::actingAs($s->admin);
        $row = collect($this->getJson('/api/affiliates')->assertOk()->json('affiliates'))->firstWhere('id', $s->platform->id);
        $this->assertSame(Order::query()->where('affiliate_id', $s->platform->id)->whereNull('wallet_reseller_id')->count(), $row['orders_count']);

        $this->assertSame(0, DB::table('llm_report_orders')->whereNotNull('affiliate_id')->whereNotNull('wallet_reseller_id')->count());
        $this->assertSame(
            (int) DB::table('llm_report_orders')->sum('net_sales'),
            (int) DB::table('llm_report_orders')->whereNotNull('affiliate_id')->sum('net_sales') + (int) DB::table('llm_report_orders')->whereNotNull('wallet_reseller_id')->sum('net_sales'),
        );
    }

    /** Membership (ADR-068): the fee is revenue the month it is paid, the same figure on the Summary and on Reports; the member's order is priced as a member's. */
    public function test_membership_revenue_agrees_and_the_member_pays_member_prices(): void
    {
        $fee = MembershipPlan::query()->where('name', 'Tier 2')->value('fee_sen');
        $september = app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 9);

        $this->assertSame($fee, $september['membership_revenue_sen']);
        $this->assertSame($fee, app(ReportBreakdowns::class)->membershipBreakdown(...self::month(2026, 9), scope: ReportScope::all())['membership_fee_revenue']);
        $this->assertSame(PricingBasis::Member, $this->memberOrder->fresh()->pricing_basis);
    }

    /** An IDR supplier funded at its own deposit rates: the deposit-vs-market line is real, and COGS is per-order cost plus it. */
    public function test_an_idr_supplier_costs_at_its_funded_rate(): void
    {
        $september = app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 9);

        $this->assertNotSame(0, $september['cogs_funding_difference_sen']);
        $this->assertSame($september['cogs_sen'], $september['cogs_at_order_cost_sen'] + $september['cogs_funding_difference_sen']);
        foreach ($this->idrOrders as $o) {
            $this->assertNotNull($o->fresh()->real_cost_price_sen, "order {$o->reference_number}");
        }
    }

    /** CHIP's own fee is recorded on every CHIP payment, so the processing gain or loss is measured, not assumed. */
    public function test_chip_fees_are_recorded_and_measured(): void
    {
        $missing = Order::query()->where('payment_gateway', 'chip')->where('payment_status', 'paid')->where('final_amount', '>', 0)->whereNull('gateway_fee_sen')->get(['order_number', 'payment_gateway', 'payment_ref', 'wallet_reseller_id', 'final_amount'])->toArray();
        $this->assertSame([], $missing, json_encode($missing));
        $this->assertNotSame(0, app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 9)['payment_processing_gain_loss_sen']);
    }

    /** A resend delivers the failed order instead of compensating it; an affiliate withdrawal is paid and leaves no claim. */
    public function test_a_resend_delivers_and_a_withdrawal_is_paid(): void
    {
        $resent = $this->resent->fresh();
        $this->assertSame(DeliveryStatus::Delivered, $resent->delivery_status);
        $this->assertFalse($resent->isAlreadyCompensated());

        $this->assertSame(WithdrawalStatus::Completed, $this->withdrawal->status);
        $this->assertSame(0, app(CashPositionService::class)->asOf(2026, 10)['claims']['affiliate_withdrawals_unpaid_sen']);
    }

    /**
     * ADR-148 T9, T11, S16: a PekanClip payout moves no gap. Credits are not a cash claim; an
     * approved, unpaid clipper ticket is not one either; at completion the bank and the envelope
     * both drop by the gross.
     */
    public function test_a_pekanclip_payout_moves_no_gap(): void
    {
        $s = $this->scenario;
        $gap = fn (): int => CashPositionService::gapSen(app(MonthCloseService::class)->preview(2026, 10)['position'], $s->bankAsOf('2026-10-31'));
        $gapBefore = $gap();

        $november = fn (): int => CashPositionService::gapSen(app(MonthCloseService::class)->preview(2026, 11)['position'], $s->bankAsOf('2026-11-30'));
        $clipper = $s->at('2026-10-01 01:00')->clipperEarns(8_000);
        $this->assertSame($gapBefore, $gap(), 'earned: no cash, no claim');

        $ticket = $s->at('2026-11-01 00:10')->clipperTicket($clipper);
        $novemberBefore = $november();
        $s->at('2026-11-02 10:00');
        app(WithdrawalPayoutService::class)->approve($ticket, AdminUser::factory()->superAdmin()->create());
        $this->assertSame($novemberBefore, $november(), 'approved, not paid: still no claim');

        $s->payClipper($ticket);
        $this->assertSame($novemberBefore, $november(), 'paid: the bank and the envelope drop together');
        $lines = app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 11);
        $this->assertSame([0, 8_000, 0], [$lines['clip_fees_accrued_sen'], $lines['clip_fees_paid_sen'], $lines['clip_fees_payable_sen']]);
    }

    /** Invariant 10: every Delivered order from an API supplier has exactly one drawdown. */
    public function test_every_delivered_api_order_has_exactly_one_drawdown(): void
    {
        Order::query()->where('delivery_status', DeliveryStatus::Delivered->value)->each(function (Order $o) {
            $this->assertSame(1, SupplierLedgerEntry::query()->where('reference_type', 'order')->where('reference_id', $o->id)->count(), "order {$o->reference_number}");
        });
    }

    /** Invariant 5: a wallet or earnings balance is the same number on every page that shows it. */
    public function test_wallet_and_affiliate_balances_agree_across_pages(): void
    {
        $wallet = app(ResellerWalletService::class)->balance($this->scenario->reseller);
        $position = app(CashPositionService::class)->asOf(2026, 10);

        $this->assertGreaterThan(0, $wallet);
        $this->assertSame($wallet, $this->scenario->apiBalanceSen());
        $this->assertSame($wallet, app(DashboardService::class)->health()['reseller_wallet_liability_sen']);
        $this->assertSame($wallet, app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 10)['reseller_wallet_balance_sen']);
        $this->assertSame($wallet, $position['claims']['reseller_wallets_sen']);

        $earnings = Affiliate::query()->get()->sum(fn (Affiliate $a) => app(AffiliateEarningsService::class)->balance($a));
        $this->assertGreaterThan(0, $earnings);
        $this->assertSame($earnings, $position['claims']['affiliate_earnings_sen']);
    }

    /**
     * ADR-131 decisions 12-18: the refund leaves the bank on the day the closure is recorded, so
     * the wallet claim and the cash fall together and the gap is unchanged; the Register shows the
     * cash that left; and a Failed wallet order nobody has refunded still blocks the closure.
     */
    public function test_closing_a_reseller_account_leaves_the_cash_equation_gap_unchanged(): void
    {
        $s = $this->scenario;
        $position = fn (): array => app(CashPositionService::class)->asOf(2026, 10);
        $gap = fn (): int => CashPositionService::gapSen($position(), $s->bankAsOf('2026-10-31'));

        $wallet = app(ResellerWalletService::class)->balance($s->reseller);
        $this->assertGreaterThan(0, $wallet);
        $gapBefore = $gap();

        $refunded = $s->at('2026-10-08 10:00')->closeResellerAccount();

        $this->assertSame($wallet, $refunded);
        $this->assertSame(0, app(ResellerWalletService::class)->balance($s->reseller));
        $this->assertSame(0, $position()['claims']['reseller_wallets_sen']);
        $this->assertSame($gapBefore, $gap(), 'the claim and the cash both fell by the refund');

        $closureRows = array_values(array_filter(
            app(TransactionRegisterService::class)->rows(CarbonImmutable::parse('2026-10-01', 'Asia/Kuala_Lumpur'), CarbonImmutable::parse('2026-11-01', 'Asia/Kuala_Lumpur')),
            fn (array $row) => $row['type'] === 'reseller_wallet_closure',
        ));
        $this->assertCount(1, $closureRows);
        $this->assertSame(-$refunded, $closureRows[0]['net_sen']);
        $this->assertSame(-$refunded, $s->bankAsOf('2026-10-08') - $s->bankAsOf('2026-10-07'));
    }

    /**
     * ADR-004 2026-11-12 addendum, decision 7: paying a failed order's voucher
     * out by bank transfer settles a liability. The voucher claim and the bank
     * fall together, operating profit and the closed September never move.
     */
    public function test_a_voucher_refunded_in_cash_leaves_the_gap_and_profit_unchanged(): void
    {
        Storage::fake(config('filesystems.accounting_disk'));
        $s = $this->scenario;
        $position = fn (): array => app(CashPositionService::class)->asOf(2026, 10);
        $gap = fn (): int => CashPositionService::gapSen($position(), $s->bankAsOf('2026-10-31'));
        $october = fn (): array => app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 10);
        $september = app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 9);

        $voucher = Voucher::query()->compensation()->where('status', 'active')->where('created_at', '>=', '2026-10-01')->sole();
        $this->assertTrue($voucher->isCustomerCash());
        [$gapBefore, $claimBefore, $profitBefore] = [$gap(), $position()['claims']['vouchers_outstanding_sen'], $october()['operating_profit_sen']];

        $refunded = $s->at('2026-10-25 10:00')->refundVoucherInCash($voucher);

        $this->assertSame($voucher->amount, $refunded);
        $this->assertSame($claimBefore - $refunded, $position()['claims']['vouchers_outstanding_sen']);
        $this->assertSame($gapBefore, $gap(), 'the claim and the cash both fell by the refund');
        $this->assertSame($profitBefore, $october()['operating_profit_sen']);
        $this->assertSame($refunded, $october()['failed_order_credit_refunded_sen']);
        $this->assertSame($september, app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 9));
    }

    public function test_a_failed_wallet_order_nobody_has_refunded_blocks_the_closure(): void
    {
        $s = $this->scenario;
        $s->supplierAdapter->failNext();
        $failed = $s->at('2026-10-07 09:00')->resellerApiOrder($s->packages[0]);
        $this->assertSame(DeliveryStatus::Failed, $failed->fresh()->delivery_status);
        $balance = app(ResellerWalletService::class)->balance($s->reseller);

        try {
            $s->closeResellerAccount();
            $this->fail('expected the closure to be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reseller', $e->errors());
        }

        $this->assertSame($balance, app(ResellerWalletService::class)->balance($s->reseller));

        // Once the admin refunds it to the balance, the closure goes through.
        $s->compensate($failed);
        $this->assertGreaterThan(0, $s->closeResellerAccount());
    }

    /** ADR-127 decision 1: revenue, cost and affiliate commission belong to the month the order was delivered. */
    public function test_an_order_paid_in_one_month_and_delivered_in_the_next_is_october_revenue(): void
    {
        $revenue = app(RecognisedRevenue::class);
        $september = $revenue->recognisedOrders(...MonthlyAccountingSummaryService::monthBounds(2026, 9));
        $october = $revenue->recognisedOrders(...MonthlyAccountingSummaryService::monthBounds(2026, 10));

        $this->assertNotContains($this->crossMonth->id, $september->pluck('id'));
        $this->assertContains($this->crossMonth->id, $october->pluck('id'));
        $this->assertSame((int) $october->sum('selling_price'), app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 10)['sales_revenue_sen']);
        $this->assertSame((int) $october->sum('affiliate_profit'), app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 10)['affiliate_commission_expense_sen']);
        $this->assertSame((int) $september->sum('affiliate_profit'), app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 9)['affiliate_commission_expense_sen']);
    }

    /**
     * Invariant 4, as conservation: at any month end, every paid and
     * uncompensated order is either recognised revenue or still owed to
     * the customer, never both and never neither.
     */
    public function test_paid_money_is_either_recognised_or_owed_at_every_month_end(): void
    {
        foreach ([[2026, 9], [2026, 10]] as [$year, $month]) {
            [, $toExclusive] = MonthlyAccountingSummaryService::monthBounds($year, $month);
            $paid = Order::query()
                ->where('is_test', false)
                ->where('paid_at', '<', $toExclusive)
                ->get()
                ->reject(fn (Order $o) => $o->isAlreadyCompensated())
                ->sum('selling_price');

            $recognised = app(RecognisedRevenue::class)->revenueSen(null, $toExclusive);
            $owed = app(CashPositionService::class)->asOf($year, $month)['claims']['orders_undelivered_sen'];

            $this->assertSame($paid, $recognised + $owed, "{$year}-{$month}");
        }
    }

    /** Invariant 2 (ADR-127 decision 3): what happens after a close never changes the closed month. */
    public function test_a_closed_months_figures_never_move_after_the_close(): void
    {
        $live = app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 9);
        // The close's own allocation was pending when it was taken; it is a posting now.
        $position = app(CashPositionService::class)->asOf(2026, 9);

        $this->assertSame($this->septemberClose->profit_lines, $live);
        foreach (['assets', 'claims'] as $side) {
            $this->assertSame($this->septemberClose->equation[$side], $position[$side], $side);
        }

        $this->assertSame($this->septemberRegisterAtClose, app(TransactionRegisterService::class)->rows(...MonthlyAccountingSummaryService::monthBounds(2026, 9)));
    }

    /** ADR-127 P1: an order recognised after its paid month gets its own Register row in the month it was recognised. */
    public function test_the_register_books_a_late_recognition_in_its_own_month(): void
    {
        $october = collect(app(TransactionRegisterService::class)->rows(...MonthlyAccountingSummaryService::monthBounds(2026, 10)));
        $recognised = $october->where('type', 'order_recognised')->pluck('reference');

        $this->assertContains($this->crossMonth->order_number, $recognised);
        $this->assertContains($this->joki['cross_month']->order_number, $recognised);
        $this->assertCount(3, $recognised);
    }

    /** ADR-127 P1 on Reports: profit belongs to the month its order was recognised, so a past month's Reports profit cannot move later. */
    public function test_reports_profit_is_filed_by_recognition(): void
    {
        $reports = app(ReportService::class);

        foreach ([[2026, 9], [2026, 10]] as [$year, $month]) {
            [$from, $to] = MonthlyAccountingSummaryService::monthBounds($year, $month);
            $recognised = app(RecognisedRevenue::class)->recognisedOrders($from, $to);
            $summary = $reports->summary(CarbonImmutable::instance($from), CarbonImmutable::instance($to), ReportScope::all());

            $this->assertSame((int) $recognised->sum('affiliate_profit'), $summary['affiliate_profit'], "{$year}-{$month}");
            $this->assertSame(
                (int) LedgerEntry::query()->where('type', 'order_profit')->where('owner_type', 'platform')->whereIn('reference_id', $recognised->pluck('id'))->sum('amount'),
                $summary['platform_profit'],
                "{$year}-{$month}",
            );
        }
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private static function month(int $year, int $month): array
    {
        return array_map(fn ($at) => CarbonImmutable::instance($at), MonthlyAccountingSummaryService::monthBounds($year, $month));
    }

    /** Invariant 3: the Reports Bridge walks paid sales to the Summary's revenue with nothing unexplained. */
    public function test_the_bridge_explains_every_month(): void
    {
        foreach ([[2026, 9], [2026, 10]] as [$year, $month]) {
            $bridge = app(ReportBridges::class)->accountingBridge(...self::month($year, $month));

            $this->assertSame(0, $bridge['unexplained_difference'], "{$year}-{$month}");
            $this->assertSame(app(MonthlyAccountingSummaryService::class)->forPeriod($year, $month)['sales_revenue_sen'], $bridge['recognised_revenue']);
        }
    }

    /** Invariant 7: per order, the Register's net (its order row, recognition row and corrections) is the ledger's platform profit. */
    public function test_the_register_nets_to_the_ledger_per_order(): void
    {
        $net = collect(app(TransactionRegisterService::class)->rows(null, null))
            ->whereIn('type', ['order', 'order_recognised', 'order_profit_correction'])
            ->groupBy('reference')
            ->map(fn ($rows) => (int) $rows->sum('net_sen'));

        Order::query()->where('payment_status', 'paid')->each(function (Order $o) use ($net) {
            $ledger = (int) LedgerEntry::query()->where('type', 'order_profit')->where('owner_type', 'platform')->where('reference_id', $o->id)->sum('amount');
            $this->assertSame($ledger, $net->get($o->order_number, 0), $o->order_number);
        });
    }

    /** Invariant 8: Reports and the Report Assistant's view give the same sales (by paid date) and profit (by recognition). */
    public function test_reports_and_the_report_assistant_agree(): void
    {
        foreach ([['2026-09-01', '2026-10-01', 2026, 9], ['2026-10-01', '2026-11-01', 2026, 10]] as [$from, $to, $year, $month]) {
            $summary = app(ReportService::class)->summary(...[...self::month($year, $month), ReportScope::all()]);
            $view = fn (string $column, string $date) => (int) DB::table('llm_report_orders')->where($date, '>=', $from)->where($date, '<', $to)->sum($column);

            $this->assertSame($summary['total_sales'], $view('net_sales', 'paid_at_kl'), "{$year}-{$month} sales");
            $this->assertSame($summary['platform_profit'], $view('platform_profit', 'recognised_at_kl'), "{$year}-{$month} profit");
        }
    }

    /** Invariant 9: store credit on Reports is Cash Position's claim. */
    public function test_store_credit_agrees_between_reports_and_cash_position(): void
    {
        $this->assertGreaterThan(0, app(ReportService::class)->outstandingStoreCredit(ReportScope::all()));
        $this->assertSame(
            app(CashPositionService::class)->asOf(2026, 10)['claims']['vouchers_outstanding_sen'],
            app(ReportService::class)->outstandingStoreCredit(ReportScope::all()),
        );
    }

    /** Invariant 11: a sandbox order changes no figure on any money page. */
    public function test_a_sandbox_order_changes_no_figure(): void
    {
        $figures = fn () => [
            app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 9),
            app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 10),
            app(CashPositionService::class)->asOf(2026, 10),
            app(ReportService::class)->summary(...[...self::month(2026, 10), ReportScope::all()]),
            app(ReportService::class)->outstandingStoreCredit(ReportScope::all()),
            app(TransactionRegisterService::class)->rows(null, null),
        ];
        $before = $figures();

        $delivered = Order::factory()->delivered()->create(['is_test' => true, 'paid_at' => now(), 'selling_price' => 99900, 'final_amount' => 99900]);
        app(LedgerService::class)->creditOrderProfit($delivered);
        $failed = Order::factory()->create(['is_test' => true, 'paid_at' => now(), 'delivery_status' => DeliveryStatus::Failed, 'final_amount' => 50000]);
        Voucher::query()->create(['order_id' => $failed->id, 'affiliate_id' => $failed->affiliate_id, 'code' => 'SANDBOX-1', 'customer_email' => 'x@sandbox.test', 'amount' => 50000, 'remaining' => 50000, 'status' => 'active', 'reason' => 'sandbox']);

        $this->assertEquals($before, $figures());
    }

    /** ADR-127 P1: a manual profit correction is profit of the month it was made, never of its order's month. */
    public function test_a_later_profit_correction_never_moves_a_past_months_reports_profit(): void
    {
        $reports = app(ReportService::class);
        $september = fn () => $reports->summary(...[...self::month(2026, 9), ReportScope::all()])['platform_profit'];
        $october = fn () => $reports->summary(...[...self::month(2026, 10), ReportScope::all()])['platform_profit'];
        [$septemberBefore, $octoberBefore] = [$september(), $october()];
        $septemberOrder = app(RecognisedRevenue::class)->recognisedOrders(...MonthlyAccountingSummaryService::monthBounds(2026, 9))->first();

        $this->scenario->at('2026-10-20 10:00');
        app(LedgerService::class)->credit(LedgerOwnerType::Platform, null, -50, 'order_profit', 'order', $septemberOrder->id, $this->scenario->admin->id, 'Scenario: supplier charged more');

        $this->assertSame($septemberBefore, $september());
        $this->assertSame($octoberBefore - 50, $october());
        $this->assertSame(0, app(ReportBridges::class)->profitBridge(...self::month(2026, 10))['unexplained_difference']);
    }

    /**
     * Prod order 15: the ledger was over-credited (37 sen for a 27-sen
     * order), then a reasoned −10 correction brought it back to the order's
     * own figures. The bridge used to add every reasoned correction back,
     * showing 10 sen unexplained; it now measures the ledger against the
     * orders' figures directly, so a correction that fixes the ledger walks
     * to nothing and one that the order doesn't show (above) still walks.
     */
    public function test_a_correction_that_fixes_the_ledger_leaves_nothing_unexplained(): void
    {
        $septemberOrder = app(RecognisedRevenue::class)->recognisedOrders(...MonthlyAccountingSummaryService::monthBounds(2026, 9))->first();
        // The order's own cost turns out 10 sen higher than the profit the ledger was credited with (order 15's resend formula bug).
        $costColumn = $septemberOrder->real_cost_price_sen !== null ? 'real_cost_price_sen' : 'cost_price';
        $septemberOrder->forceFill([$costColumn => $septemberOrder->{$costColumn} + 10, 'platform_profit' => $septemberOrder->platform_profit - 10])->save();
        $this->scenario->at('2026-09-28 10:00');
        app(LedgerService::class)->credit(LedgerOwnerType::Platform, null, -10, 'order_profit', 'order', $septemberOrder->id, $this->scenario->admin->id, 'Scenario: resend over-credited the ledger');

        $bridge = app(ReportBridges::class)->profitBridge(...self::month(2026, 9));

        $this->assertSame(0, $bridge['ledger_vs_order_figures']);
        $this->assertSame(0, $bridge['unexplained_difference']);
    }

    /** ADR-127 decision 9: owner profit (market rate) walks to operating profit (accounts) with nothing unexplained. */
    public function test_the_profit_bridge_explains_every_month(): void
    {
        foreach ([[2026, 9], [2026, 10]] as [$year, $month]) {
            $bridge = app(ReportBridges::class)->profitBridge(...self::month($year, $month));

            $this->assertSame(0, $bridge['unexplained_difference'], "{$year}-{$month}: ".json_encode($bridge));
            $this->assertSame(app(MonthlyAccountingSummaryService::class)->forPeriod($year, $month)['operating_profit_sen'], $bridge['operating_profit']);
        }
    }

    /**
     * ADR-139 decisions 21–23 (PR 3b-ii): the October cash equation's gap does
     * not move when a ladder starts, a step is claimed, the account closes
     * with rebate credit unspent (forfeited as breakage) or the month is
     * finalised; the Bridge explains the rebate lines; and October cannot
     * close until it is finalised.
     */
    public function test_the_rebate_moves_no_gap_and_the_bridge_explains_it(): void
    {
        $s = $this->scenario;
        $gap = fn (): int => CashPositionService::gapSen(app(MonthCloseService::class)->preview(2026, 10)['position'], $s->bankAsOf('2026-10-31'));
        $rebate = fn (): array => array_intersect_key(app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 10), array_flip(['reseller_rebates_sen', 'reseller_rebate_breakage_sen']));
        $gapBefore = $gap();

        ResellerWalletTierChange::query()->create(['reseller_id' => $s->reseller->id, 'to_tier_id' => $s->reseller->reseller_tier_id, 'effective_on' => '2026-09-01', 'applied_at' => now()]);
        ResellerRebateLadder::query()->create(['effective_from' => '2026-10-01', 'max_share_bp' => 5000, 'steps' => [
            ['threshold_sen' => 100, 'rewards' => [(string) $s->reseller->reseller_tier_id => 5]],
            ['threshold_sen' => 200, 'rewards' => [(string) $s->reseller->reseller_tier_id => 15]],
        ]]);
        $this->assertSame(['reseller_rebates_sen' => 15, 'reseller_rebate_breakage_sen' => 0], $rebate());
        $this->assertSame($gapBefore, $gap(), 'reached: the profit to allocate and the payable move together');

        $user = AffiliateUser::query()->create(['owner_type' => AccountOwnerType::Reseller->value, 'owner_id' => $s->reseller->id, 'name' => 'Scenario', 'email' => 'scenario-reseller@pekangame.test', 'password' => 'x', 'is_active' => true]);
        $s->at('2026-10-21 10:00');
        app(RebateClaimService::class)->claim($s->reseller, $user, 2026, 10, 1, acceptTerms: true);
        $this->assertSame($gapBefore, $gap(), 'claimed: the payable moved into the wallet claim');

        $s->at('2026-10-25 10:00')->closeResellerAccount();
        $this->assertSame(['reseller_rebates_sen' => 5, 'reseller_rebate_breakage_sen' => 5], $rebate());
        $this->assertSame($gapBefore, $gap(), 'closed: the forfeited credit is breakage, the rest left the bank');

        $s->at('2026-11-01 00:05');
        $this->assertStringContainsString('rebate', (string) app(MonthCloseService::class)->preview(2026, 10)['blocked_reason']);
        app(RebateMonthService::class)->finalizeDue();
        $this->assertSame(['reseller_rebates_sen' => 5, 'reseller_rebate_breakage_sen' => 5], $rebate());
        $this->assertSame($gapBefore, $gap(), 'finalised: the rows say what the live figure said');
        $this->assertNull(app(MonthCloseService::class)->preview(2026, 10)['blocked_reason']);

        $bridge = app(ReportBridges::class)->profitBridge(...self::month(2026, 10));
        $this->assertSame([-5, 5], [$bridge['reseller_rebates'], $bridge['reseller_rebate_breakage']]);
        $this->assertSame(0, $bridge['unexplained_difference'], json_encode($bridge));
    }
}
