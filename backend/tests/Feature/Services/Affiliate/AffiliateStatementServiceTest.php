<?php

namespace Tests\Feature\Services\Affiliate;

use App\Models\Affiliate;
use App\Models\Order;
use App\Models\Withdrawal;
use App\Services\Affiliate\AffiliateStatementService;
use App\Services\Affiliate\AffiliateWithdrawalService;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Order\DeliveryStatus;
use App\Services\Withdrawal\WithdrawalStatus;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * ADR-152: the monthly commission statement. November 2026 MYT runs from
 * 2026-10-31 16:00 to 2026-11-30 16:00 UTC; "now" is 2026-12-01 10:00 MYT.
 */
class AffiliateStatementServiceTest extends TestCase
{
    use RefreshDatabase;

    private Affiliate $affiliate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->affiliate = $this->makeAffiliate('Pajo Store');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function svc(): AffiliateStatementService
    {
        return app(AffiliateStatementService::class);
    }

    private function makeAffiliate(string $name, bool $owned = false): Affiliate
    {
        return Affiliate::query()->forceCreate([
            'business_name' => $name, 'markup_pct' => 6, 'max_markup_pct' => 25, 'status' => 'active', 'is_owned' => $owned,
            'bank_name' => 'MAYBANK', 'bank_account_no' => '1641-2345-6789', 'bank_account_holder' => 'Pajo Enterprise',
        ]);
    }

    /** An order delivered at $utc, credited through the real seam. */
    private function deliver(Affiliate $a, string $utc, float $markup, int $finalAmount, int $commission, array $extra = []): Order
    {
        Carbon::setTestNow($utc);
        $order = Order::factory()->create($extra + [
            'affiliate_id' => $a->id, 'affiliate_markup_pct' => $markup, 'final_amount' => $finalAmount,
            'affiliate_profit' => $commission, 'platform_profit' => 100, 'cost_price' => 777_777, 'standard_selling_price' => 888_888,
            'delivery_status' => DeliveryStatus::Delivered, 'recognised_at' => null,
            'customer_name' => 'Ali Bin Abu', 'customer_email' => 'ali@example.com', 'customer_phone' => '0123456789',
        ]);
        app(LedgerService::class)->creditOrderProfit($order);

        return $order;
    }

    private function at(string $utc, callable $write): void
    {
        Carbon::setTestNow($utc);
        app(LedgerService::class)->openAccount(LedgerOwnerType::Affiliate, $this->affiliate->id);
        $write(app(LedgerService::class));
    }

    /** The full November: opening, two rates, a partial delivery, a fee, a payout, a correction, a last-second order, and December's ticket. */
    private function november(): array
    {
        $a = $this->affiliate;
        $this->deliver($a, '2026-10-20 02:00:00', 6, 9_000, 500);
        $o1 = $this->deliver($a, '2026-11-03 02:00:00', 5, 10_000, 400);
        $this->deliver($a, '2026-11-10 02:00:00', 6, 20_000, 900, ['delivery_status' => DeliveryStatus::PartiallyDelivered]);
        $this->at('2026-11-15 02:00:00', fn (LedgerService $l) => $l->debit(LedgerOwnerType::Affiliate, $a->id, 300, 'affiliate_tier_fee', 'affiliate_subscription', 1));
        $paid = Withdrawal::query()->forceCreate(['owner_type' => 'affiliate', 'owner_id' => $a->id, 'payout_period' => '2026-11', 'amount' => 500, 'status' => WithdrawalStatus::Approved, 'bank_name' => 'MAYBANK', 'bank_account_no' => '1641-2345-6789', 'bank_account_holder' => 'Pajo Enterprise']);
        $this->at('2026-11-20 02:00:00', fn (LedgerService $l) => $l->withdraw(LedgerOwnerType::Affiliate, $a->id, 500, 'withdrawal', $paid->id));
        $this->at('2026-11-25 02:00:00', fn (LedgerService $l) => $l->credit(LedgerOwnerType::Affiliate, $a->id, -50, 'order_profit', 'order', $o1->id, reason: 'Wrong markup'));
        $this->deliver($a, '2026-11-30 15:59:59', 6, 5_000, 200); // 23:59:59 MYT
        // Another affiliate's November must never leak in.
        $this->deliver($this->makeAffiliate('Other Store'), '2026-11-12 02:00:00', 6, 99_000, 9_999);

        Carbon::setTestNow('2026-11-30 16:10:00'); // the payout run, 00:10 MYT on the 1st
        $ticket = app(AffiliateWithdrawalService::class)->openMonthly($a);
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00', 'Asia/Kuala_Lumpur'));

        return [$paid, $ticket];
    }

    public function test_the_statement_tallies_and_matches_the_payout_ticket(): void
    {
        [$paid, $ticket] = $this->november();

        $s = $this->svc()->figures($this->affiliate, '2026-11');

        $this->assertSame('CS-'.str_pad((string) $this->affiliate->id, 4, '0', STR_PAD_LEFT).'-202611', $s['number']);
        $this->assertSame(500, $s['opening_sen']);
        $this->assertSame(1_150, $s['closing_sen']);
        $this->assertSame($ticket->amount, $s['closing_sen']);
        $this->assertSame([
            ['rate' => '5.00', 'orders' => 1, 'order_amount_sen' => 10_000, 'commission_sen' => 400],
            ['rate' => '6.00', 'orders' => 2, 'order_amount_sen' => 25_000, 'commission_sen' => 1_100],
        ], $s['by_rate']);
        $this->assertSame(1_500, $s['commission_sen']);
        $this->assertSame([-300], array_column($s['tier_fees'], 'amount_sen'));
        $this->assertSame([['ticket' => $paid->id, 'amount_sen' => -500]], array_map(fn ($p) => ['ticket' => $p['ticket'], 'amount_sen' => $p['amount_sen']], $s['payouts']));
        $this->assertSame([['reason' => 'Wrong markup', 'amount_sen' => -50]], array_map(fn ($p) => ['reason' => $p['reason'], 'amount_sen' => $p['amount_sen']], $s['adjustments']));
        $this->assertSame(['kind' => 'ticket', 'ticket' => $ticket->id, 'amount_sen' => 1_150, 'remaining_sen' => 0], $s['note']);
        $this->assertSame(['name' => 'MAYBANK', 'account' => '••••6789', 'holder' => 'Pajo Enterprise'], $s['bank']);
    }

    public function test_the_bank_line_is_the_ticket_snapshot_not_the_current_details(): void
    {
        $this->november();
        $this->affiliate->forceFill(['bank_name' => 'CIMB', 'bank_account_no' => '9999'])->save();

        $this->assertSame('MAYBANK', $this->svc()->figures($this->affiliate->fresh(), '2026-11')['bank']['name']);
    }

    public function test_a_month_below_the_minimum_carries_forward_with_no_bank_line(): void
    {
        $this->deliver($this->affiliate, '2026-11-03 02:00:00', 6, 5_000, 300);
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00', 'Asia/Kuala_Lumpur'));

        $s = $this->svc()->figures($this->affiliate, '2026-11');

        $this->assertSame(['kind' => 'below_min', 'minimum_sen' => AffiliateWithdrawalService::MIN_PAYOUT_SEN], $s['note']);
        $this->assertNull($s['bank']);
    }

    public function test_months_lists_ended_months_with_activity_newest_first(): void
    {
        $this->november();
        $this->deliver($this->affiliate, '2026-12-01 01:00:00', 6, 5_000, 300); // the open month
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00', 'Asia/Kuala_Lumpur'));

        $this->assertSame(['2026-11', '2026-10'], $this->svc()->months($this->affiliate));
    }

    public function test_the_open_month_and_owned_brands_have_no_statement(): void
    {
        $owned = $this->makeAffiliate('PekanGame', owned: true);
        $this->deliver($owned, '2026-11-03 02:00:00', 0, 5_000, 0);
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00', 'Asia/Kuala_Lumpur'));

        $this->assertSame([], $this->svc()->months($owned));
        $this->expectException(ModelNotFoundException::class);
        $this->svc()->figures($owned, '2026-11');
    }

    public function test_the_open_month_is_refused(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00', 'Asia/Kuala_Lumpur'));

        $this->expectException(ModelNotFoundException::class);
        $this->svc()->figures($this->affiliate, '2026-12');
    }

    public function test_the_csv_lists_each_commission_line_with_masked_contacts_and_no_platform_figures(): void
    {
        $this->november();
        Order::query()->where('affiliate_id', $this->affiliate->id)->where('final_amount', 5_000)->update(['customer_name' => '=HYPERLINK("x")']);

        $csv = $this->svc()->csv($this->affiliate, '2026-11');

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertSame(5, substr_count($csv, "\n")); // header, three orders, the correction
        $this->assertStringContainsString('Ali Bin Abu', $csv);
        $this->assertStringContainsString('a••••@example.com', $csv);
        $this->assertStringContainsString('01•-•••-•789', $csv);
        $this->assertStringContainsString('Partially delivered', $csv);
        $this->assertStringContainsString('Wrong markup', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        foreach (['ali@example.com', '0123456789', '7777.77', '8888.88', '99.99', 'Other Store'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $csv);
        }
    }

    public function test_the_pdf_shows_the_account_and_never_platform_figures(): void
    {
        $this->november();

        $html = $this->svc()->html($this->affiliate, '2026-11');

        foreach (['Commission Statement', 'November 2026', 'Pajo Store', 'MAYBANK', '••••6789', 'Opening balance', 'Closing balance', '11.50'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        foreach (['1641-2345-6789', '7,777.77', '8,888.88', 'invoice'] as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase($forbidden, $html);
        }
        $this->assertStringStartsWith('%PDF', $this->svc()->pdf($this->affiliate, '2026-11')['bytes']);
    }
}
