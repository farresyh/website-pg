<?php

namespace Tests\Feature\Services\Accounting;

use App\Models\AccountingPeriodClose;
use App\Models\AdminUser;
use App\Models\FxQuote;
use App\Models\GatewayPayout;
use App\Models\MembershipCheckoutAttempt;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\PaymentSettlement;
use App\Models\SettledTransaction;
use App\Services\Accounting\GatewayPayoutSyncService;
use App\Services\Accounting\MonthlyAccountingSummaryService;
use App\Services\Accounting\SettlementReconciliationReport;
use App\Services\Backup\BackupFailureAlerter;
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

    /** @var array<string, array<string, mixed>> `GET /v1/charges/{id}` by charge id */
    private array $chargeDetails = [];

    private bool $chargeDetailDown = false;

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
            if (preg_match('#^/v1/charges/([^/]+)$#', $url['path'], $m)) {
                if ($this->chargeDetailDown) {
                    return Http::response(['message' => 'Too Many Attempts.'], 429);
                }

                return isset($this->chargeDetails[$m[1]]) ? Http::response($this->chargeDetails[$m[1]]) : Http::response([], 404);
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

    /**
     * An SGD charge as HitPay lists it: amount in SGD, fees and home amount
     * in MYR (HitPay's email, 2026-12-14). `$home` null = the list leaves it out.
     */
    private function sgdCharge(string $id, string $requestId, float $sgd, ?float $home, float $feeMyr): array
    {
        $charge = ['id' => $id, 'currency' => 'sgd', 'amount' => $sgd, 'fixed_fee' => 0, 'discount_fee' => $feeMyr,
            'payment_request_id' => $requestId, 'order_reference_number' => 'PG-'.$requestId, 'payment_method' => ['name' => 'paynow_online', 'data' => null], 'status' => 'succeeded'];
        if ($home !== null) {
            $charge += ['home_currency' => 'myr', 'home_currency_amount' => $home, 'exchange_rate' => round($home / $sgd, 6), 'net_amount' => round($home - $feeMyr, 2)];
        }

        return $charge;
    }

    /** A Singapore order: charged S$3.36, booked RM10.80 at the quote (rate 0.3111 SGD per MYR, 50 bps buffer). */
    private function sgdOrder(string $requestId, int $chargeMinor = 336, int $bookedSen = 1080, int $bookedFeeSen = 64): Order
    {
        $quote = FxQuote::query()->firstOrCreate(
            ['currency' => 'SGD', 'valid_from' => '2026-12-06 06:00:00'],
            ['local_per_myr' => '0.3111000000', 'source' => 'hitpay_probe', 'buffer_bps' => 50, 'valid_until' => '2026-12-07 06:00:00'],
        );

        return Order::factory()->create([
            'order_number' => 'PG-'.$requestId, 'payment_gateway' => 'hitpay', 'payment_ref' => $requestId,
            'payment_status' => PaymentStatus::Paid, 'paid_at' => '2026-12-06 10:00:00',
            'final_amount' => $bookedSen, 'transaction_fee' => $bookedFeeSen,
            'region' => 'SG', 'currency' => 'SGD', 'fx_quote_id' => $quote->id, 'fx_rate' => '0.3111000000',
            'charge_amount_minor' => $chargeMinor, 'charge_fee_minor' => 20,
        ]);
    }

    public function test_a_foreign_charge_is_booked_in_the_myr_hitpay_paid_and_matched_in_its_own_currency(): void
    {
        $this->sgdOrder('sg1');
        // HitPay: S$3.36 at mid ÷ 1.01 = RM10.69, fee RM0.10 → RM10.59 paid out.
        $this->payout('p1', 10.59, '2026-12-07T09:30:00+08:00', '2026-12-08');
        $this->charges['p1'] = [[$this->sgdCharge('c1', 'sg1', 3.36, 10.69, 0.10)]];

        $this->service()->sync('hitpay');

        $row = SettledTransaction::query()->sole();
        $this->assertSame([1069, 10, 1059], [$row->amount_sen, $row->fee_sen, $row->net_amount_sen]);
        $this->assertSame(['SGD', 336, 'SGD', 336], [$row->charge_currency, $row->charge_amount_minor, $row->local_charge_currency, $row->local_charge_minor]);
        $this->assertFalse($row->hasGrossMismatch());
        $this->assertSame('matched', PaymentSettlement::query()->sole()->status);

        [$from, $to] = MonthlyAccountingSummaryService::monthBounds(2026, 12);
        $lines = app(MonthlyAccountingSummaryService::class)->profitLines($from, $to);
        // FX: RM10.69 paid − RM10.80 booked. Processing: RM0.64 the customer paid − RM0.10 HitPay took.
        $this->assertSame(-11, $lines['foreign_exchange_gain_loss_sen']);
        $this->assertSame(54, $lines['payment_processing_gain_loss_sen']);
        $this->assertSame(54, $lines['payment_processing_gain_loss_hitpay_sen']);
    }

    public function test_a_foreign_charge_without_its_myr_in_the_list_is_read_from_the_charge_and_kept_as_evidence(): void
    {
        $this->sgdOrder('sg1');
        $this->payout('p1', 10.59, '2026-12-07T09:30:00+08:00', '2026-12-08');
        $this->charges['p1'] = [[$this->sgdCharge('c1', 'sg1', 3.36, null, 0.10)]];
        $this->chargeDetails['c1'] = $this->sgdCharge('c1', 'sg1', 3.36, 10.69, 0.10);

        $this->service()->sync('hitpay');

        $this->assertSame(1069, SettledTransaction::query()->sole()->amount_sen);
        $evidence = Storage::disk(config('filesystems.accounting_disk'))->get(PaymentSettlement::query()->sole()->file_path);
        $this->assertSame(10.69, json_decode($evidence, true)['charge_details']['c1']['home_currency_amount']);
    }

    public function test_a_foreign_charge_with_no_myr_amount_is_never_guessed(): void
    {
        $this->sgdOrder('sg1');
        $this->payout('p1', 10.59, '2026-12-07T09:30:00+08:00', '2026-12-08');
        $this->charges['p1'] = [[$this->sgdCharge('c1', 'sg1', 3.36, null, 0.10)]];
        $this->chargeDetails['c1'] = $this->sgdCharge('c1', 'sg1', 3.36, null, 0.10);

        $this->service()->sync('hitpay');

        $this->assertSame(0, PaymentSettlement::query()->count());
        $this->assertStringContainsString('MYR', (string) GatewayPayout::query()->sole()->unrecordable_reason);
    }

    public function test_a_failed_charge_read_fails_the_sync_to_retry_rather_than_parking_the_payout(): void
    {
        $this->sgdOrder('sg1');
        $this->payout('p1', 10.59, '2026-12-07T09:30:00+08:00', '2026-12-08');
        $this->charges['p1'] = [[$this->sgdCharge('c1', 'sg1', 3.36, null, 0.10)]];
        $this->chargeDetailDown = true;

        try {
            $this->service()->sync('hitpay');
            $this->fail('A 429 must fail the sync.');
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, PaymentSettlement::query()->count());
        $this->assertNull(GatewayPayout::query()->sole()->unrecordable_reason);
    }

    public function test_a_foreign_charge_paid_for_a_different_amount_is_variance_everywhere(): void
    {
        $this->sgdOrder('sg1', chargeMinor: 336);
        $this->payout('p1', 10.62, '2026-12-07T09:30:00+08:00', '2026-12-08');
        $this->charges['p1'] = [[$this->sgdCharge('c1', 'sg1', 3.37, 10.72, 0.10)]];

        $this->service()->sync('hitpay');

        $row = SettledTransaction::query()->sole();
        $this->assertTrue($row->hasGrossMismatch());
        $this->assertSame('variance', PaymentSettlement::query()->sole()->status);
        $report = app(SettlementReconciliationReport::class)->forMonth(2026, 12, 'hitpay');
        $this->assertTrue($report['transactions']->first()['gross_mismatch']);
    }

    public function test_a_conversion_beyond_the_quotes_buffer_is_alerted_once_per_payout(): void
    {
        $this->sgdOrder('sg1');
        $this->sgdOrder('sg2');
        // Healthy: RM10.69 ≈ RM10.80 ÷ 1.01. Off: RM10.40 is 2.7% short of that, beyond the 50 bps buffer.
        $this->payout('p1', 20.89, '2026-12-07T09:30:00+08:00', '2026-12-08');
        $this->charges['p1'] = [[$this->sgdCharge('c1', 'sg1', 3.36, 10.69, 0.10), $this->sgdCharge('c2', 'sg2', 3.36, 10.40, 0.10)]];
        $this->mock(BackupFailureAlerter::class)->shouldReceive('alert')->once()
            ->withArgs(fn (string $context, string $message, string $area) => $area === 'FX' && str_contains($message, 'PG-sg2') && ! str_contains($message, 'PG-sg1'));

        $this->service()->sync('hitpay');

        $this->assertSame(2, SettledTransaction::query()->count());
    }

    /** ADR-154 2026-12-15 PR 5 addendum, point 11: a foreign membership attempt carries its quote, so its conversion is checked too. */
    public function test_a_foreign_membership_payment_beyond_the_buffer_is_alerted(): void
    {
        $quote = $this->sgdOrder('sg1')->fx_quote_id;
        MembershipCheckoutAttempt::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id, 'email' => 'm@example.com',
            'membership_plan_id' => MembershipPlan::query()->value('id'),
            'region' => 'SG', 'currency' => 'SGD', 'fx_quote_id' => $quote, 'fx_rate' => '0.3111000000',
            'fee_sen' => 1016, 'total_charged_sen' => 1080, 'charge_fee_minor' => 316, 'charge_amount_minor' => 336,
            'channel_code' => 'paynow_m', 'gateway' => 'hitpay', 'payment_ref' => 'sgm',
            'subscription_number' => 'MS-SG0001', 'idempotency_key' => 'idem-sgm', 'status' => 'paid',
        ]);
        $this->payout('p1', 20.89, '2026-12-07T09:30:00+08:00', '2026-12-08');
        $this->charges['p1'] = [[$this->sgdCharge('c1', 'sg1', 3.36, 10.69, 0.10), $this->sgdCharge('c2', 'sgm', 3.36, 10.40, 0.10)]];
        $this->mock(BackupFailureAlerter::class)->shouldReceive('alert')->once()
            ->withArgs(fn (string $context, string $message, string $area) => $area === 'FX' && str_contains($message, 'MS-SG0001') && ! str_contains($message, 'PG-sg1'));

        $this->service()->sync('hitpay');

        $this->assertSame(2, SettledTransaction::query()->whereNotNull('matched_id')->count());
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

    /** ADR-154 2026-12-15 PR 5 addendum, point 6: a payout short of its charges (a refund at the gateway) is alerted until accepted. */
    public function test_a_payout_short_of_its_charges_is_alerted_until_accepted(): void
    {
        $this->order('r1', 1000, 19);
        $this->payout('short', 4.81, '2026-12-08T09:30:00+08:00', '2026-12-09');
        $this->charges['short'] = [[$this->charge('c1', 'r1', 10.00, 0.19)]];
        $this->service()->sync('hitpay');

        $this->assertStringContainsString('paid RM5.00 less than its charges', implode("\n", $this->service()->attentionLines()));

        PaymentSettlement::query()->sole()->update(['accepted_at' => now()]);
        $this->assertStringNotContainsString('less than its charges', implode("\n", $this->service()->attentionLines()));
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
