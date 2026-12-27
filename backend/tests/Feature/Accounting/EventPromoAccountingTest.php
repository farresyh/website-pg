<?php

namespace Tests\Feature\Accounting;

use App\Models\AccountingPeriodClose;
use App\Services\Accounting\AccountantStatements;
use App\Services\Accounting\MonthlyAccountingSummaryService;
use App\Services\Affiliate\AffiliateFunds;
use App\Services\Affiliate\AffiliateStatementService;
use App\Services\Campaign\EventPromoService;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Report\ReportBridges;
use App\Services\Voucher\VoucherService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\FinancialScenario\FinancialScenario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * ADR-158's accounting proof, kept: promos an affiliate pays for, through the
 * real checkout, delivery, settlement and month close. One leaves it a
 * profit, one costs it money, one order fails and is refunded, one is paid in
 * September and delivered in October. And vouchers it pays for: one spent in
 * part, one that ends with the month's last second.
 */
class EventPromoAccountingTest extends TestCase
{
    use RefreshDatabase;

    private FinancialScenario $s;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function promo(string $code, int $percent): void
    {
        app(EventPromoService::class)->create($this->s->affiliate, [
            'name' => $code, 'code' => $code, 'discount_percent' => $percent, 'budget_sen' => 2_000,
            'starts_at' => now()->subMinute()->toIso8601String(), 'ends_at' => now()->addDays(80)->toIso8601String(), 'agreement_note' => 'Scenario',
        ]);
    }

    public function test_an_affiliates_promos_leave_every_book_balanced_and_our_profit_untouched(): void
    {
        Storage::fake(config('filesystems.accounting_disk'));
        Storage::fake(config('filesystems.wallet_receipts_disk'));
        $this->s = $s = FinancialScenario::boot('2026-09-01 09:00');
        [, $mid] = $s->packages;
        $s->at('2026-09-01 09:10')->fundCompany(2_000_000);
        $s->at('2026-09-01 09:20')->supplierTransfer($s->apiSupplier, 300_000);

        $plain = [];
        for ($i = 0; $i < 60; $i++) {
            $plain[] = $s->at('2026-09-02 10:00')->pay($s->storefrontOrder($mid, onAffiliateBrand: true));
        }
        $s->at('2026-09-03 10:00');
        $this->promo('GOOD5', 5);
        $this->promo('BIG40', 40);

        $good = $s->pay($s->storefrontOrder($mid, onAffiliateBrand: true, promoCode: 'GOOD5'));
        $loss = $s->pay($s->storefrontOrder($mid, onAffiliateBrand: true, promoCode: 'BIG40'));
        $s->supplierAdapter->failNext();
        $failed = $s->at('2026-09-04 10:00')->pay($s->storefrontOrder($mid, onAffiliateBrand: true, promoCode: 'GOOD5'));
        $s->at('2026-09-05 10:00')->compensate($failed);
        $s->supplierAdapter->pendingNext();
        $crossMonth = $s->at('2026-09-30 23:50')->pay($s->storefrontOrder($mid, onAffiliateBrand: true, promoCode: 'BIG40'));
        $s->at('2026-10-01 00:10')->supplierDelivers($crossMonth);

        // Our share of each order is the one without a promo; the affiliate's carries the discount.
        foreach ([$good, $loss, $crossMonth] as $order) {
            $order->refresh();
            $this->assertGreaterThan(0, $order->promo_discount_sen);
            $this->assertSame($plain[0]->platform_profit, $order->platform_profit);
            $this->assertSame($plain[0]->affiliate_profit - $order->promo_discount_sen, $order->affiliate_profit);
        }
        $this->assertGreaterThan(0, $good->affiliate_profit);
        $this->assertLessThan(0, $loss->affiliate_profit);

        foreach (['2026-09-08', '2026-09-15', '2026-09-22', '2026-10-06'] as $day) {
            $s->at("{$day} 12:00")->settleChip();
        }
        $september = $s->at('2026-10-10 10:00')->closeMonth(2026, 9);
        $s->at('2026-10-20 12:00')->settleChip();
        $october = $s->at('2026-11-05 10:00')->closeMonth(2026, 10);

        $this->assertBooksBalance($september, '2026-09', -($good->promo_discount_sen + $loss->promo_discount_sen));
        $this->assertBooksBalance($october, '2026-10', -$crossMonth->promo_discount_sen);
        $this->assertSame($good->promo_discount_sen + $loss->promo_discount_sen, $september->profit_lines['promo_discounts_sen']);

        // Both promos still run: what is left of each budget is still held.
        $taken = $good->promo_discount_sen + $loss->promo_discount_sen + $crossMonth->promo_discount_sen;
        $this->assertSame(4_000 - $taken, app(AffiliateFunds::class)->heldSen($s->affiliate->id));
    }

    public function test_vouchers_an_affiliate_pays_for_move_a_claim_and_neither_cash_nor_profit(): void
    {
        Storage::fake(config('filesystems.accounting_disk'));
        Storage::fake(config('filesystems.wallet_receipts_disk'));
        $this->s = $s = FinancialScenario::boot('2026-09-01 09:00');
        [, $mid] = $s->packages;
        $s->at('2026-09-01 09:10')->fundCompany(2_000_000);
        $s->at('2026-09-01 09:20')->supplierTransfer($s->apiSupplier, 300_000);

        $plain = [];
        for ($i = 0; $i < 60; $i++) {
            $plain[] = $s->at('2026-09-02 10:00')->pay($s->storefrontOrder($mid, onAffiliateBrand: true));
        }
        $affiliate = $s->affiliate->id;
        $balance = fn () => app(LedgerService::class)->balance(LedgerOwnerType::Affiliate, $affiliate);
        $earned = $balance();

        $s->at('2026-09-03 10:00');
        $issue = fn (int $customer, int $amount, string $until) => app(VoucherService::class)->issue(
            "buyer{$customer}@scenario.test", $amount, 'Scenario', $until, $s->admin->id, null, $affiliate, agreementNote: 'Scenario',
        );
        // One spent in part in October and then expired; one never used that ends with September's last second.
        $spent = $issue(901, 1_000, '2026-10-20');
        $unused = $issue(902, 700, '2026-09-30');
        $this->assertSame($earned - 1_700, $balance());

        foreach (['2026-09-08', '2026-10-06'] as $day) {
            $s->at("{$day} 12:00")->settleChip();
        }
        $order = $s->at('2026-10-02 10:00')->pay($s->storefrontOrder($mid, onAffiliateBrand: true, customer: 901, voucherCode: $spent->code))->refresh();
        $this->assertGreaterThan(0, $order->voucher_discount);
        $this->assertSame([$plain[0]->platform_profit, $plain[0]->affiliate_profit], [$order->platform_profit, $order->affiliate_profit]);

        // The unused one comes back at the close itself, dated in October: nobody ran the daily task.
        $september = $s->at('2026-10-10 10:00')->closeMonth(2026, 9);
        $this->assertSame(1_700, $september->equation['claims']['vouchers_outstanding_sen']);
        $s->at('2026-10-20 12:00')->settleChip();
        $october = $s->at('2026-11-05 10:00')->closeMonth(2026, 10);

        $this->assertBooksBalance($september, '2026-09', 0);
        $this->assertBooksBalance($october, '2026-10', 0);
        // Expired on 20 October but only the close in November returns it: still the customer's claim at the end of October.
        $this->assertSame($spent->amount - $order->voucher_discount, $october->equation['claims']['vouchers_outstanding_sen']);
        $this->assertSame([0, 0], [$september->profit_lines['voucher_breakage_sen'], $october->profit_lines['voucher_breakage_sen']]);

        // Decision 29: no payout was made, so no cash went to affiliates.
        $this->assertCashFlow($september, 1_700);
        $this->assertCashFlow($october, -700);
    }

    private function assertCashFlow(AccountingPeriodClose $close, int $vouchers): void
    {
        $flow = app(AccountantStatements::class)->for($close->fresh())['cash_flow'];
        $paid = collect($flow['lines'])->firstWhere('label', 'Paid to affiliates');
        $this->assertSame(0, $paid['month'] ?? 0);
        $this->assertSame($vouchers, collect($flow['non_cash'])->firstWhere('label', 'Vouchers affiliates paid for from their earnings, net of balances returned')['month']);
        $this->assertSame($flow['cash_end']['month'] - $flow['cash_start']['month'], $flow['change']['month']);
    }

    private function assertBooksBalance(AccountingPeriodClose $close, string $month, int $statementDiscounts): void
    {
        [$year, $number] = array_map(intval(...), explode('-', $month));
        $this->assertSame(0, $close->gap_sen, json_encode($close->equation));
        $journal = $close->fresh()->journal;
        $this->assertSame(array_sum(array_column($journal, 'debit_sen')), array_sum(array_column($journal, 'credit_sen')));

        $bounds = array_map(CarbonImmutable::instance(...), MonthlyAccountingSummaryService::monthBounds($year, $number));
        $this->assertSame(0, app(ReportBridges::class)->accountingBridge(...$bounds)['unexplained_difference']);
        $this->assertSame(0, app(ReportBridges::class)->profitBridge(...$bounds)['unexplained_difference']);

        // figures() throws when the statement does not tally with the ledger.
        $statement = app(AffiliateStatementService::class)->figures($this->s->affiliate->fresh(), $month);
        $this->assertSame($statementDiscounts, $statement['promo_discounts_sen']);
        $this->assertSame($statement['commission_sen'], array_sum(array_column($statement['by_rate'], 'commission_sen')) + $statementDiscounts);
        $this->assertSame(
            app(LedgerService::class)->balance(LedgerOwnerType::Affiliate, $this->s->affiliate->id, $bounds[1]),
            $statement['closing_sen'],
        );
    }
}
