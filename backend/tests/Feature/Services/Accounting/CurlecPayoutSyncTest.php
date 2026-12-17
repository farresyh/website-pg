<?php

namespace Tests\Feature\Services\Accounting;

use App\Models\AdminUser;
use App\Models\GatewayPayout;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\PaymentSettlement;
use App\Models\SettledTransaction;
use App\Services\Accounting\GatewayPayoutSyncService;
use App\Services\Order\PaymentStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * ADR-022 2026-12-11 Curlec addendum, decision 17 (PR B): a processed Curlec
 * settlement is a payout, dated by its `created_at` in Malaysia (the founder
 * saw both December settlements reach Maybank that same day), its rows from
 * `GET /v1/settlements/recon/combined`. Shapes as read on production,
 * 2026-12-17.
 */
class CurlecPayoutSyncTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string, mixed>> newest first, as Curlec lists them */
    private array $settlements = [];

    /** @var list<array<string, mixed>> */
    private array $recon = [];

    /** @var list<array<string, string>> recon queries seen */
    private array $reconQueries = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.accounting_disk'));
        config(['services.curlec.key_id' => 'rzp_live_x', 'services.curlec.key_secret' => 'secret', 'services.curlec.api_url' => 'https://curlec.test']);
        Carbon::setTestNow('2026-12-17 06:00:00');

        Http::fake(function (Request $request) {
            $url = parse_url($request->url());
            parse_str($url['query'] ?? '', $query);
            $skip = (int) ($query['skip'] ?? 0);
            // A server-side cap below what is asked: the reader must still get every row.
            $count = min((int) ($query['count'] ?? 10), 50);

            if ($url['path'] === '/v1/balance') {
                return Http::response(['type' => 'primary', 'currency' => 'MYR', 'balance' => 201530, 'locked_balance' => 0]);
            }
            if ($url['path'] === '/v1/settlements') {
                $from = (int) ($query['from'] ?? 0);
                $all = array_values(array_filter($this->settlements, fn ($s) => $s['created_at'] >= $from));

                return Http::response(['entity' => 'collection', 'count' => count(array_slice($all, $skip, $count)), 'items' => array_slice($all, $skip, $count)]);
            }
            if (preg_match('#^/v1/settlements/(setl_\w+)$#', $url['path'], $m)) {
                $one = collect($this->settlements)->firstWhere('id', $m[1]);

                return $one ? Http::response($one) : Http::response(['error' => ['code' => 'BAD_REQUEST_ERROR']], 400);
            }
            if ($url['path'] === '/v1/settlements/recon/combined') {
                $this->reconQueries[] = $query;
                $day = sprintf('%04d-%02d-%02d', $query['year'], $query['month'], $query['day']);
                $all = array_values(array_filter($this->recon, fn ($r) => Carbon::createFromTimestamp($r['settled_at'], 'Asia/Kuala_Lumpur')->toDateString() === $day));

                return Http::response(['entity' => 'collection', 'count' => count(array_slice($all, $skip, $count)), 'items' => array_slice($all, $skip, $count)]);
            }

            return Http::response([], 404);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function settlement(string $id, int $amount, string $createdAtUtc, string $status = 'processed'): void
    {
        array_unshift($this->settlements, [
            'id' => $id, 'entity' => 'settlement', 'amount' => $amount, 'status' => $status, 'fees' => 0, 'tax' => 0,
            'utr' => $status === 'processed' ? 'UTR'.$id : null, 'created_at' => Carbon::parse($createdAtUtc, 'UTC')->getTimestamp(), 'currency' => 'MYR',
        ]);
    }

    private function row(string $settlementId, string $settledAtUtc, string $orderId, int $amount, int $fee, string $type = 'payment', ?string $receipt = null): void
    {
        $this->recon[] = [
            'entity_id' => 'pay_'.$orderId, 'type' => $type, 'debit' => 0, 'credit' => $amount - $fee, 'amount' => $amount, 'currency' => 'MYR',
            'fee' => $fee, 'tax' => 0, 'on_hold' => false, 'settled' => true, 'created_at' => Carbon::parse($settledAtUtc)->subDays(2)->getTimestamp(),
            'settled_at' => Carbon::parse($settledAtUtc, 'UTC')->getTimestamp(), 'settlement_id' => $settlementId, 'posted_at' => null, 'method' => 'wallet',
            'payment_id' => 'pay_'.$orderId, 'order_id' => $orderId, 'order_receipt' => $receipt ?? 'PG-'.$orderId, 'settlement_utr' => 'UTR'.$settlementId,
        ];
    }

    private function order(string $orderId, int $grossSen, int $feeSen, string $paidAt = '2026-12-12 03:00:00'): Order
    {
        return Order::factory()->create([
            'order_number' => 'PG-'.$orderId, 'payment_gateway' => 'curlec', 'payment_ref' => $orderId,
            'payment_status' => PaymentStatus::Paid, 'paid_at' => $paidAt, 'final_amount' => $grossSen, 'transaction_fee' => $feeSen,
        ]);
    }

    private function service(): GatewayPayoutSyncService
    {
        return app(GatewayPayoutSyncService::class);
    }

    public function test_a_processed_settlement_is_recorded_on_its_malaysia_date_and_matched(): void
    {
        $this->order('order_A', 487, 8);
        $this->order('order_B', 1050, 17);
        // 05:01 UTC = 13:01 in Malaysia, Curlec's 1 PM run.
        $this->settlement('setl_one', (487 - 8) + (1050 - 17), '2026-12-15 05:01:13');
        $this->row('setl_one', '2026-12-15 05:01:13', 'order_A', 487, 8);
        $this->row('setl_one', '2026-12-15 05:01:13', 'order_B', 1050, 17);

        $this->assertSame(['curlec'], array_values(array_intersect(['curlec'], $this->service()->syncedGateways())));
        $this->assertSame(['seen' => 1, 'recorded' => 1], $this->service()->sync('curlec'));

        $payout = GatewayPayout::query()->sole();
        $this->assertSame(['processed', 1512, '2026-12-15'], [$payout->status, $payout->amount_sen, $payout->arrival_date->toDateString()]);
        $settlement = PaymentSettlement::query()->sole();
        $this->assertSame(['curlec', 'matched', '2026-12-15'], [$settlement->gateway, $settlement->status, $settlement->date_to->toDateString()]);
        $rows = SettledTransaction::query()->orderBy('amount_sen')->get();
        $this->assertSame([[487, 8, 479, 'pay_order_A'], [1050, 17, 1033, 'pay_order_B']], $rows->map(fn ($r) => [$r->amount_sen, $r->fee_sen, $r->net_amount_sen, $r->transaction_id])->all());
        $this->assertSame([], $this->service()->unreadableBefore(now()), 'the close guard lifts once Curlec settlements can be read');
        $this->assertSame(201530, PaymentGateway::query()->where('gateway_key', 'curlec')->value('last_sync_balance_sen'));

        // Curlec's paid status is `processed`, not HitPay's `paid`: no "bank returned it" alarm,
        // and the admin list shows it paid (found on production after the first Sync now, 2026-12-17).
        $this->assertSame([], $this->service()->attentionLines());
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
        $this->getJson('/api/accounting/settlements/payouts?gateway=curlec')->assertOk()->assertJsonPath('payouts.0.is_paid', true);

        // Idempotent: a second run records nothing.
        $this->assertSame(['seen' => 1, 'recorded' => 0], $this->service()->sync('curlec'));
        $this->assertSame(2, SettledTransaction::query()->count());
    }

    public function test_only_the_settlements_own_rows_are_read_across_recon_pages(): void
    {
        foreach (range(1, 120) as $i) {
            $this->order("order_{$i}", 500, 8);
            $this->row($i <= 110 ? 'setl_big' : 'setl_other', '2026-12-16 05:00:34', "order_{$i}", 500, 8);
        }
        $this->settlement('setl_big', 110 * 492, '2026-12-16 05:00:34');

        $this->service()->sync('curlec');

        $this->assertSame(110, SettledTransaction::query()->count());
        $this->assertSame('matched', PaymentSettlement::query()->sole()->status);
        $this->assertSame([['year' => '2026', 'month' => '12', 'day' => '16']], array_values(array_unique(array_map(fn ($q) => array_intersect_key($q, array_flip(['year', 'month', 'day'])), $this->reconQueries), SORT_REGULAR)));
        $this->assertGreaterThan(1, count($this->reconQueries), 'recon is read page by page');
    }

    public function test_a_settlement_not_yet_processed_waits(): void
    {
        $this->order('order_A', 487, 8);
        $this->settlement('setl_one', 479, '2026-12-17 05:00:00', 'created');
        $this->row('setl_one', '2026-12-17 05:00:00', 'order_A', 487, 8);

        $this->assertSame(['seen' => 1, 'recorded' => 0], $this->service()->sync('curlec'));
        $this->assertNull(GatewayPayout::query()->sole()->payment_settlement_id);

        // Two working days after its date, still `created`: late.
        Carbon::setTestNow('2026-12-22 06:00:00');
        $this->assertNotEmpty(array_filter($this->service()->attentionLines(), fn ($l) => str_contains($l, "still 'created'")));
    }

    public function test_a_refund_adjustment_or_transfer_line_makes_the_payout_unrecordable(): void
    {
        $this->order('order_A', 487, 8);
        $this->settlement('setl_one', 479 - 200, '2026-12-15 05:01:13');
        $this->row('setl_one', '2026-12-15 05:01:13', 'order_A', 487, 8);
        $this->row('setl_one', '2026-12-15 05:01:13', 'order_A', 200, 0, 'refund');

        $this->assertSame(['seen' => 1, 'recorded' => 0], $this->service()->sync('curlec'));

        $payout = GatewayPayout::query()->sole();
        $this->assertNull($payout->payment_settlement_id);
        $this->assertStringContainsString('refund', $payout->unrecordable_reason);
        $this->assertSame(0, SettledTransaction::query()->count());
        $this->assertNotEmpty(array_filter($this->service()->attentionLines(), fn ($l) => str_contains($l, 'setl_one')));
    }

    public function test_a_row_whose_credit_is_not_its_amount_less_fee_is_never_guessed(): void
    {
        $this->order('order_A', 487, 8);
        $this->settlement('setl_one', 470, '2026-12-15 05:01:13');
        $this->row('setl_one', '2026-12-15 05:01:13', 'order_A', 487, 8);
        $this->recon[0]['credit'] = 470;

        $this->service()->sync('curlec');

        $this->assertStringContainsString('credit', GatewayPayout::query()->sole()->unrecordable_reason);
    }

    public function test_a_row_without_an_order_id_matches_by_our_receipt(): void
    {
        $this->order('order_A', 487, 8);
        $this->settlement('setl_one', 479, '2026-12-15 05:01:13');
        $this->row('setl_one', '2026-12-15 05:01:13', 'order_A', 487, 8);
        $this->recon[0]['order_id'] = null;

        $this->service()->sync('curlec');

        $this->assertSame('order_A', SettledTransaction::query()->sole()->payment_ref);
        $this->assertSame('matched', PaymentSettlement::query()->sole()->status);
    }

    public function test_a_settlement_near_a_month_end_waits_for_the_founders_bank_date(): void
    {
        $this->order('order_A', 487, 8, '2026-12-26 03:00:00');
        Carbon::setTestNow('2027-01-02 06:00:00');
        $this->settlement('setl_one', 479, '2026-12-30 05:00:00');
        $this->row('setl_one', '2026-12-30 05:00:00', 'order_A', 487, 8);

        $this->assertSame(['seen' => 1, 'recorded' => 0], $this->service()->sync('curlec'));
        $this->assertTrue(GatewayPayoutSyncService::needsBankDate(GatewayPayout::query()->sole()));
    }
}
