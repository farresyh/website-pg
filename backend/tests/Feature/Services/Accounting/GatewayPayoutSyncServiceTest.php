<?php

namespace Tests\Feature\Services\Accounting;

use App\Models\AccountingPeriodClose;
use App\Models\AdminUser;
use App\Models\GatewayPayout;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\PaymentSettlement;
use App\Models\SettledTransaction;
use App\Services\Accounting\GatewayPayoutSyncService;
use App\Services\Accounting\MonthlyAccountingSummaryService;
use App\Services\Order\PaymentStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * ADR-022 2026-12-10 addendum: HitPay payouts reach the books once, on the
 * bank statement's date; boundary payouts wait for the founder's Confirm.
 * Payout shapes are the real ones read on production (2026-12-10).
 */
class GatewayPayoutSyncServiceTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, array<string, mixed>> payouts by id */
    private array $payouts = [];

    /** @var array<string, list<list<array<string, mixed>>>> charge pages by payout id */
    private array $charges = [];

    private bool $apiDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.accounting_disk'));
        config(['services.hitpay.api_key' => 'test-key', 'services.hitpay.api_url' => 'https://hitpay.test']);
        Carbon::setTestNow('2026-12-10 14:00:00');

        Http::fake(function (Request $request) {
            if ($this->apiDown) {
                return Http::response(['message' => 'down'], 503);
            }
            $url = parse_url($request->url());
            parse_str($url['query'] ?? '', $query);
            $cursor = $query['cursor'] ?? null;

            if ($url['path'] === '/v1/balances') {
                return Http::response([['currency' => 'myr', 'wallets' => ['available' => 0, 'pending' => 1843.64, 'reserve' => 0]]]);
            }
            // HitPay's own page sizes per list (production, 2026-12-10); anything else is a 422.
            $sizes = $url['path'] === '/v1/payouts' ? [5, 10, 20, 25, 50, 100, 1000] : [10, 15, 20, 25, 40, 50, 75, 99];
            if ($url['path'] !== '/v1/balances' && ! in_array((int) ($query['per_page'] ?? 0), $sizes, true)) {
                return Http::response(['error_code' => 'validation_error'], 422);
            }
            if ($url['path'] === '/v1/payouts') {
                // Two pages, newest first, by cursor only.
                $all = array_values($this->payouts);
                usort($all, fn ($a, $b) => strcmp($b['created_at'], $a['created_at']));
                $page = $cursor === 'p2' ? array_slice($all, 2) : array_slice($all, 0, 2);

                return Http::response(['data' => $page, 'meta' => ['next_cursor' => $cursor === null && count($all) > 2 ? 'p2' : null]]);
            }
            if (preg_match('#^/v1/payouts/([^/]+)/charges$#', $url['path'], $m)) {
                $pages = $this->charges[$m[1]] ?? [[]];
                $i = $cursor === null ? 0 : (int) $cursor;

                return Http::response(['data' => $pages[$i], 'meta' => ['next_cursor' => isset($pages[$i + 1]) ? (string) ($i + 1) : null]]);
            }

            return Http::response([], 404);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function service(): GatewayPayoutSyncService
    {
        return app(GatewayPayoutSyncService::class);
    }

    private function payout(string $id, float $amount, string $createdAt, string $arrival, string $status = 'paid', string $currency = 'myr'): void
    {
        $this->payouts[$id] = [
            'id' => $id, 'status' => $status, 'currency' => $currency, 'amount' => $amount,
            'arrival_date' => $arrival, 'created_at' => $createdAt, 'reference' => null,
        ];
    }

    private function charge(string $id, string $requestId, float $amount, float $fee, string $currency = 'myr'): array
    {
        return ['id' => $id, 'currency' => $currency, 'amount' => $amount, 'fixed_fee' => 0, 'discount_fee' => $fee, 'net_amount' => $amount - $fee,
            'payment_request_id' => $requestId, 'order_reference_number' => 'PG-'.$requestId, 'payment_method' => ['name' => 'touch_n_go', 'data' => null], 'status' => 'succeeded'];
    }

    private function order(string $requestId, int $grossSen, int $feeSen, string $paidAt = '2026-12-06 10:00:00'): Order
    {
        return Order::factory()->create([
            'order_number' => 'PG-'.$requestId,
            'payment_gateway' => 'hitpay',
            'payment_ref' => $requestId,
            'payment_status' => PaymentStatus::Paid,
            'paid_at' => $paidAt,
            'final_amount' => $grossSen,
            'transaction_fee' => $feeSen,
        ]);
    }

    public function test_a_paid_payout_is_recorded_once_on_its_arrival_date_from_every_charge_page(): void
    {
        $this->order('r1', 1000, 19);
        $this->order('r2', 2000, 38);
        $this->order('r3', 3000, 57);
        $this->payout('p2', 58.86, '2026-12-08T09:30:41+08:00', '2026-12-09');
        $this->charges['p2'] = [[$this->charge('c1', 'r1', 10.00, 0.19), $this->charge('c2', 'r2', 20.00, 0.38)], [$this->charge('c3', 'r3', 30.00, 0.57)]];

        $first = $this->service()->sync('hitpay');
        $second = $this->service()->sync('hitpay');

        $this->assertSame(1, $first['recorded']);
        $this->assertSame(0, $second['recorded']);
        $settlement = PaymentSettlement::query()->sole();
        $this->assertSame(['hitpay', 'MYR', '2026-12-09', '2026-12-09', '2026-12-09', null, 'matched', 0], [
            $settlement->gateway, $settlement->currency, $settlement->date_from->toDateString(), $settlement->date_to->toDateString(),
            $settlement->arrival_date->toDateString(), $settlement->bank_credited_on, $settlement->status, $settlement->adjustment_sen,
        ]);
        $this->assertSame([6000, 114, 5886], [$settlement->file_gross_sen, $settlement->file_fee_sen, $settlement->file_net_sen]);
        $this->assertSame(3, SettledTransaction::query()->where('settled_on', '2026-12-09')->whereNotNull('matched_id')->where('acquirer', 'touch_n_go')->count());
        $this->assertSame($settlement->id, GatewayPayout::query()->sole()->payment_settlement_id);
        $this->assertNotNull(PaymentGateway::query()->where('gateway_key', 'hitpay')->value('last_synced_at'));
        Storage::disk(config('filesystems.accounting_disk'))->assertExists($settlement->file_path);
    }

    public function test_a_waived_fee_is_variance_with_its_adjustment_in_payment_processing(): void
    {
        $this->order('r1', 1000, 19);
        // Payout 1 on production: RM0.85 above its charges' gross less fee (the first five fees waived).
        $this->payout('p1', 10.66, '2026-12-07T09:30:48+08:00', '2026-12-08');
        $this->charges['p1'] = [[$this->charge('c1', 'r1', 10.00, 0.19)]];

        $this->service()->sync('hitpay');

        $settlement = PaymentSettlement::query()->sole();
        $this->assertSame(['variance', 85], [$settlement->status, $settlement->adjustment_sen]);
        // Customer paid RM0.19, HitPay took RM0.19, then gave RM0.85 back.
        $this->assertSame(85, app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 12)['payment_processing_gain_loss_sen']);
    }

    public function test_an_unmatched_charges_net_is_a_gain_not_a_gap(): void
    {
        $this->payout('p1', 0.98, '2026-12-07T09:30:48+08:00', '2026-12-08');
        $this->charges['p1'] = [[$this->charge('probe', 'nobody', 1.00, 0.02)]];

        $this->service()->sync('hitpay');

        $this->assertSame('variance', PaymentSettlement::query()->sole()->status);
        $this->assertSame(98, app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 12)['payment_processing_gain_loss_sen']);
    }

    public function test_a_charge_without_a_request_id_matches_by_our_reference(): void
    {
        $order = $this->order('r1', 1000, 19);
        $this->payout('p1', 9.81, '2026-12-07T09:30:48+08:00', '2026-12-08');
        $charge = $this->charge('c1', '', 10.00, 0.19);
        $charge['order_reference_number'] = $order->order_number;
        $this->charges['p1'] = [[$charge]];

        $this->service()->sync('hitpay');

        $row = SettledTransaction::query()->sole();
        $this->assertSame(['r1', $order->id], [$row->payment_ref, $row->matched_id]);
    }

    public function test_a_boundary_payout_waits_for_the_founders_bank_date_even_before_it_is_paid(): void
    {
        $this->order('r1', 1000, 19, '2026-11-28 10:00:00');
        // Created 30 Nov, arriving 1 Dec: it may be on November's statement.
        $this->payout('p9', 9.81, '2026-11-30T09:30:00+08:00', '2026-12-01', 'request_pending');
        $this->charges['p9'] = [[$this->charge('c1', 'r1', 10.00, 0.19)]];

        $this->service()->sync('hitpay');
        $this->assertSame(0, PaymentSettlement::query()->count());
        $payout = GatewayPayout::query()->sole();
        $this->assertTrue(GatewayPayoutSyncService::needsBankDate($payout));

        $admin = AdminUser::factory()->create();
        $this->service()->confirmBankDate($payout, Carbon::parse('2026-11-30'), $admin->id);

        $settlement = PaymentSettlement::query()->sole();
        $this->assertSame(['2026-11-30', '2026-11-30', '2026-12-01'], [$settlement->date_to->toDateString(), $settlement->bank_credited_on->toDateString(), $settlement->arrival_date->toDateString()]);
        $this->assertSame('2026-11-30', SettledTransaction::query()->sole()->settled_on->toDateString());
        $this->assertSame($admin->id, $settlement->admin_user_id);
    }

    public function test_the_sync_never_records_a_boundary_payout_itself_once_paid(): void
    {
        $this->order('r1', 1000, 19, '2026-11-28 10:00:00');
        $this->payout('p9', 9.81, '2026-11-30T09:30:00+08:00', '2026-12-01');
        $this->charges['p9'] = [[$this->charge('c1', 'r1', 10.00, 0.19)]];

        $this->service()->sync('hitpay');

        $this->assertSame(0, PaymentSettlement::query()->count());
    }

    public function test_the_window_starts_two_days_before_the_month_end_of_creation(): void
    {
        $at = fn (string $created, string $arrival) => GatewayPayoutSyncService::needsBankDate(new GatewayPayout([
            'gateway_created_at' => Carbon::parse($created), 'arrival_date' => $arrival,
        ]));

        $this->assertFalse($at('2026-12-27T09:30:00+08:00', '2026-12-28'));
        $this->assertTrue($at('2026-12-28T09:30:00+08:00', '2026-12-29'));
        $this->assertTrue($at('2026-12-31T09:30:00+08:00', '2027-01-01'));
        // Created in January: it can't be on December's statement.
        $this->assertFalse($at('2027-01-01T09:30:00+08:00', '2027-01-02'));
    }

    public function test_a_bank_date_outside_the_payouts_own_dates_is_refused(): void
    {
        $this->payout('p9', 9.81, '2026-11-30T09:30:00+08:00', '2026-12-01');
        $this->charges['p9'] = [[$this->charge('c1', 'r1', 10.00, 0.19)]];
        $this->service()->sync('hitpay');

        $this->expectException(ValidationException::class);
        $this->service()->confirmBankDate(GatewayPayout::query()->sole(), Carbon::parse('2026-11-20'), AdminUser::factory()->create()->id);
    }

    public function test_a_foreign_currency_payout_is_kept_with_its_reason_and_alerted_never_recorded(): void
    {
        $this->payout('sg1', 10.00, '2026-12-07T09:30:48+08:00', '2026-12-08', 'paid', 'sgd');

        $this->service()->sync('hitpay');

        $this->assertSame(0, PaymentSettlement::query()->count());
        $this->assertStringContainsString('SGD', (string) GatewayPayout::query()->sole()->unrecordable_reason);
        $this->assertStringContainsString("can't be recorded", implode("\n", $this->service()->attentionLines()));
    }

    public function test_a_payout_dated_in_a_closed_month_is_kept_with_its_reason_and_the_sync_goes_on(): void
    {
        AccountingPeriodClose::query()->create([
            'period_month' => '2026-11-01',
            'operating_profit_sen' => 0, 'prior_adjustment_sen' => 0, 'allocated_sen' => 0,
            'profit_lines' => [], 'cash_balances' => [], 'equation' => [], 'gap_sen' => 0,
            'closed_by' => AdminUser::factory()->create()->id,
        ]);
        $this->order('r1', 1000, 19, '2026-11-20 10:00:00');
        $this->order('r2', 2000, 38);
        $this->payout('old', 9.81, '2026-11-22T09:30:00+08:00', '2026-11-23');
        $this->charges['old'] = [[$this->charge('c1', 'r1', 10.00, 0.19)]];
        $this->payout('new', 19.62, '2026-12-08T09:30:00+08:00', '2026-12-09');
        $this->charges['new'] = [[$this->charge('c2', 'r2', 20.00, 0.38)]];

        $this->service()->sync('hitpay');

        $this->assertSame(1, PaymentSettlement::query()->count());
        $this->assertStringContainsString('closed', (string) GatewayPayout::query()->where('external_id', 'old')->value('unrecordable_reason'));
    }

    public function test_an_api_failure_fails_the_sync_and_leaves_the_last_sync_time(): void
    {
        $this->apiDown = true;

        $this->assertSame(1, $this->artisan('app:sync-gateway-payouts')->run());
        $this->assertNull(PaymentGateway::query()->where('gateway_key', 'hitpay')->value('last_synced_at'));
    }

    public function test_a_payout_stuck_after_its_arrival_date_or_leaving_paid_is_alerted(): void
    {
        $this->order('r1', 1000, 19);
        $this->payout('stuck', 5.00, '2026-12-05T09:30:00+08:00', '2026-12-07', 'request_pending');
        $this->payout('ok', 9.81, '2026-12-08T09:30:00+08:00', '2026-12-09');
        $this->charges['ok'] = [[$this->charge('c1', 'r1', 10.00, 0.19)]];
        $this->service()->sync('hitpay');

        $this->payouts['ok']['status'] = 'returned';
        $this->service()->sync('hitpay');

        $lines = implode("\n", $this->service()->attentionLines());
        $this->assertStringContainsString('stuck', $lines);
        $this->assertStringContainsString("now 'returned'", $lines);
        // The books are never reversed by the sync.
        $this->assertSame(1, PaymentSettlement::query()->count());
    }

    /** Banks pay out on working days: a payout due on a Friday is late only after Tuesday (2026-12-12). */
    public function test_a_payout_is_late_two_working_days_after_its_arrival_date(): void
    {
        $this->payout('friday', 5.00, '2026-12-10T09:30:00+08:00', '2026-12-11', 'request_pending');
        $this->service()->sync('hitpay');

        $this->travelTo(Carbon::parse('2026-12-15T09:00:00+08:00'));
        $this->assertStringNotContainsString('friday', implode("\n", $this->service()->attentionLines()), 'Tuesday: not late yet');

        $this->travelTo(Carbon::parse('2026-12-16T09:00:00+08:00'));
        $this->assertStringContainsString('two working days after its arrival date 2026-12-11', implode("\n", $this->service()->attentionLines()));
    }
}
