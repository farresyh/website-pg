<?php

namespace Tests\Feature\Services\Accounting;

use App\Models\AdminUser;
use App\Models\GatewayPayout;
use App\Models\Order;
use App\Models\PaymentSettlement;
use App\Models\SettledTransaction;
use App\Services\Accounting\AccountingOverviewService;
use App\Services\Accounting\MonthlyAccountingSummaryService;
use App\Services\Accounting\SettlementReconciliationService;
use App\Services\Accounting\TransactionRegisterService;
use App\Services\Payment\Chip\ChipGateway;
use App\Services\Payment\HitPay\HitPayGateway;
use App\Services\Report\ReportBridges;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * ADR-083 2026-12-29 addendum, decisions 9 to 11: the pages keep working as
 * the records grow, list every row once, and only read.
 */
class AccountingScaleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-05 10:00:00');
        config(['services.hitpay.api_key' => 'test-key']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function settlement(string $from, string $to, string $gateway = ChipGateway::KEY): PaymentSettlement
    {
        return PaymentSettlement::query()->create([
            'gateway' => $gateway, 'date_from' => $from, 'date_to' => $to, 'status' => 'matched', 'original_filename' => 'f.xlsx',
            'matched_gross_sen' => 0, 'matched_fee_sen' => 0, 'matched_net_sen' => 0, 'file_gross_sen' => 0, 'file_fee_sen' => 0, 'file_net_sen' => 0,
        ]);
    }

    private function settled(int $n, string $day, PaymentSettlement $settlement, string $gateway = ChipGateway::KEY): void
    {
        SettledTransaction::query()->create([
            'gateway' => $gateway, 'transaction_id' => "{$gateway}-t{$n}", 'payment_ref' => "ref-{$n}", 'amount_sen' => 1_000, 'fee_sen' => 100, 'net_amount_sen' => 900,
            'charge_currency' => 'MYR', 'charge_amount_minor' => 1_000, 'settled_on' => $day, 'acquirer' => 'FPX', 'payment_settlement_id' => $settlement->id,
        ]);
    }

    private function paidOrder(?string $ref, string $paidAt = '2026-10-10 04:00:00'): Order
    {
        return Order::factory()->delivered()->create(['payment_gateway' => ChipGateway::KEY, 'payment_ref' => $ref, 'paid_at' => $paidAt, 'final_amount' => 1_000]);
    }

    /** @return int the most bindings one query used */
    private function mostBindings(callable $run): int
    {
        $most = 0;
        DB::listen(function ($q) use (&$most) {
            $most = max($most, count($q->bindings));
        });
        $run();

        return $most;
    }

    /** MySQL takes 65,535 values in one query. A list of every settled payment grows by one per payment, for ever. */
    public function test_finding_unsettled_payments_never_lists_the_settled_ones(): void
    {
        $settlement = $this->settlement('2026-10-01', '2026-11-04');
        foreach (range(1, 60) as $n) {
            $this->settled($n, '2026-10-12', $settlement);
        }
        $this->paidOrder('ref-1');
        $open = $this->paidOrder('ref-new');
        $this->paidOrder(null);
        // The same reference at another gateway, and one settled only in November, are not October settlements.
        $other = $this->paidOrder('ref-other');
        SettledTransaction::query()->whereKey(SettledTransaction::query()->where('payment_ref', 'ref-60')->value('id'))->update(['payment_ref' => 'ref-other', 'gateway' => HitPayGateway::KEY]);
        $late = $this->paidOrder('ref-59');
        SettledTransaction::query()->where('payment_ref', 'ref-59')->update(['settled_on' => '2026-11-01']);

        $found = [];
        $most = $this->mostBindings(function () use (&$found) {
            [, $end] = MonthlyAccountingSummaryService::monthBounds(2026, 10);
            $found = app(SettlementReconciliationService::class)->paidButNotSettledBefore($end, ChipGateway::KEY)->all();
        });

        $this->assertEqualsCanonicalizing([$open->order_number, $other->order_number, $late->order_number], array_column($found, 'reference'));
        $this->assertLessThan(20, $most);
    }

    public function test_a_month_of_orders_is_costed_in_bounded_queries(): void
    {
        foreach (range(1, 40) as $n) {
            $this->paidOrder("ref-{$n}");
        }
        [$from, $to] = array_map(fn ($at) => $at->toImmutable(), MonthlyAccountingSummaryService::monthBounds(2026, 10));

        $this->assertLessThan(30, $this->mostBindings(fn () => app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 10)), 'the Monthly Summary');
        $this->assertLessThan(30, $this->mostBindings(fn () => app(TransactionRegisterService::class)->rows($from, $to)->all()), 'the Register');
        $this->assertLessThan(30, $this->mostBindings(fn () => app(ReportBridges::class)->accountingBridge($from, $to)), "the Reports' bridge");
    }

    /** A settlement is never left half matched, so what waits is a payout nobody recorded. */
    public function test_the_overview_counts_payouts_not_recorded_yet(): void
    {
        $payout = fn (string $id, ?int $settlementId) => GatewayPayout::query()->create([
            'gateway' => HitPayGateway::KEY, 'external_id' => $id, 'amount_sen' => 500, 'currency' => 'MYR', 'status' => 'paid',
            'gateway_created_at' => '2026-11-01 00:00:00', 'arrival_date' => '2026-11-02', 'payment_settlement_id' => $settlementId,
        ]);
        $payout('p-1', null);
        $payout('p-2', null);
        $payout('p-3', $this->settlement('2026-11-01', '2026-11-01', HitPayGateway::KEY)->id);

        $rows = app(AccountingOverviewService::class)->forMonth(2026, 11)['settlements'];
        $this->assertSame([1, 2], [$rows[HitPayGateway::KEY]['matched'], $rows[HitPayGateway::KEY]['unrecorded_payouts']]);
    }

    /** Rows of the same day had no order of their own, so a page could repeat one and skip another. */
    public function test_settlement_lists_page_every_row_once(): void
    {
        Sanctum::actingAs(AdminUser::factory()->superAdmin()->create());
        $settlements = array_map(fn () => $this->settlement('2026-10-01', '2026-10-31'), range(1, 6));
        foreach (range(1, 6) as $n) {
            $this->settled($n, '2026-10-12', $settlements[0]);
        }
        $newestFirst = fn (array $ids) => array_reverse($ids);

        foreach (['/api/accounting/settlements?', '/api/accounting/settlements/transactions?'] as $url) {
            $ids = array_merge(...array_map(fn (int $page) => array_column($this->getJson("{$url}per_page=2&page={$page}")->assertOk()->json('data'), 'id'), [1, 2, 3]));
            $this->assertSame($newestFirst(range(min($ids), min($ids) + 5)), $ids);
        }
        $ids = array_merge(...array_map(fn (int $page) => array_column($this->getJson("/api/accounting/settlements/{$settlements[0]->id}?per_page=2&page={$page}")->assertOk()->json('transactions.data'), 'id'), [1, 2, 3]));
        $this->assertSame($newestFirst(range(min($ids), min($ids) + 5)), $ids);
    }
}
