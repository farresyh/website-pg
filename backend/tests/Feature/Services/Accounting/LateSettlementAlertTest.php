<?php

namespace Tests\Feature\Services\Accounting;

use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\PaymentSettlement;
use App\Models\SettledTransaction;
use App\Services\Accounting\PayoutCharges;
use App\Services\Accounting\PayoutSource;
use App\Services\Accounting\SettlementReconciliationService;
use App\Services\Backup\BackupFailureAlerter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\LazyCollection;
use Tests\TestCase;

/**
 * ADR-022 2026-12-04 addendum, decision 25 (CHIP half): a payment the
 * gateway should have settled by now. "By now" is the last day the
 * gateway's settlements cover, not today: CHIP's are uploaded by hand, so
 * today would measure the upload habit, not CHIP.
 */
class LateSettlementAlertTest extends TestCase
{
    use RefreshDatabase;

    private function order(string $paidAt, array $attributes = []): Order
    {
        return Order::factory()->delivered()->create([
            'payment_gateway' => 'chip', 'payment_ref' => 'chip-'.uniqid(), 'final_amount' => 1100, 'transaction_fee' => 100,
            'paid_at' => $paidAt, 'delivered_at' => $paidAt, ...$attributes,
        ]);
    }

    private function settlement(string $dateTo, ?Order $settles = null): void
    {
        $batch = PaymentSettlement::query()->create([
            'gateway' => 'chip', 'date_from' => $dateTo, 'date_to' => $dateTo, 'matched_gross_sen' => 0, 'matched_fee_sen' => 0, 'matched_net_sen' => 0,
            'file_gross_sen' => 0, 'file_fee_sen' => 0, 'file_net_sen' => 0, 'status' => 'matched', 'original_filename' => 'chip.xlsx',
        ]);
        if ($settles !== null) {
            SettledTransaction::query()->create([
                'gateway' => 'chip', 'transaction_id' => $settles->payment_ref, 'payment_ref' => $settles->payment_ref, 'matched_type' => 'order', 'matched_id' => $settles->id,
                'amount_sen' => 1100, 'fee_sen' => 100, 'net_amount_sen' => 1000, 'acquirer' => 'fpx', 'settled_on' => $dateTo, 'payment_settlement_id' => $batch->id,
            ]);
        }
    }

    /** @return array<string, list<string>> */
    private function overdue(): array
    {
        return array_map(fn (LazyCollection $rows) => $rows->pluck('reference')->all(), app(SettlementReconciliationService::class)->overdueByGateway());
    }

    public function test_a_payment_older_than_n_days_before_the_last_covered_day_is_overdue(): void
    {
        $late = $this->order('2026-11-05 10:00:00');           // KL 5 Nov: more than 3 days before 10 Nov
        $this->order('2026-11-08 10:00:00');                   // KL 8 Nov: within 3 days
        $settled = $this->order('2026-11-04 10:00:00');
        $this->order('2026-11-01 10:00:00', ['payment_gateway' => 'hitpay']); // another gateway's: never CHIP's
        $this->settlement('2026-11-10', $settled);

        $this->assertSame(['chip' => [$late->order_number], 'curlec' => [], 'fiuu' => [], 'hitpay' => []], $this->overdue());
    }

    public function test_no_settlement_yet_means_nothing_to_measure(): void
    {
        $this->order('2026-01-01 10:00:00');

        $this->assertSame(['chip' => [], 'curlec' => [], 'fiuu' => [], 'hitpay' => []], $this->overdue());
    }

    public function test_the_days_come_from_the_panel_setting(): void
    {
        $this->order('2026-11-05 10:00:00');
        $this->settlement('2026-11-10');
        PaymentGateway::query()->create(['gateway_key' => 'chip', 'api_config' => [], 'settlement_alert_days' => 6]);

        $this->assertSame(['chip' => [], 'curlec' => [], 'fiuu' => [], 'hitpay' => []], $this->overdue());
    }

    public function test_the_daily_check_is_quiet_when_nothing_is_overdue(): void
    {
        $this->mock(BackupFailureAlerter::class)->shouldNotReceive('alert');

        $this->artisan('app:check-late-settlements')->assertSuccessful();
    }

    public function test_the_daily_check_emails_what_is_overdue(): void
    {
        $late = $this->order('2026-11-05 10:00:00');
        $this->settlement('2026-11-10');
        $this->mock(BackupFailureAlerter::class)->shouldReceive('alert')->once()
            ->withArgs(fn (string $subject, string $body) => $subject === 'Payments not settled' && str_contains($body, $late->order_number));

        $this->artisan('app:check-late-settlements')->assertSuccessful();
    }

    /** ADR-083 2026-12-29 addendum, decision 14: an email of every reference of a busy month would not be sent. */
    public function test_a_long_list_is_counted_in_full_and_named_in_part(): void
    {
        $orders = array_map(fn () => $this->order('2026-11-05 10:00:00')->order_number, range(1, SettlementReconciliationService::LISTED + 2));
        $this->settlement('2026-11-10');
        $this->mock(BackupFailureAlerter::class)->shouldReceive('alert')->once()
            ->withArgs(fn (string $subject, string $body) => str_contains($body, 'CHIP: 102 payment(s) not settled: '.$orders[0]) && str_contains($body, $orders[99].' and 2 more') && ! str_contains($body, $orders[100]));

        $this->artisan('app:check-late-settlements')->assertSuccessful();
    }

    /**
     * ADR-022 2026-12-11 Curlec addendum, decision 18: a synced gateway's alert
     * waits only below its own payout minimum, and a balance that could not be
     * read is unknown, never 0.
     */
    public function test_a_synced_gateway_waits_below_its_own_minimum_and_never_on_an_unknown_balance(): void
    {
        $this->app->instance('payout-source.hitpay', new class implements PayoutSource
        {
            public function isConfigured(): bool
            {
                return true;
            }

            public function isPaidStatus(string $status): bool
            {
                return $status === 'paid';
            }

            public function payoutMinimumSen(): int
            {
                return 500;
            }

            public function payouts(Carbon $since): array
            {
                return [];
            }

            public function balanceSen(): ?int
            {
                return null;
            }

            public function charges(string $externalId, Carbon $bookDate): PayoutCharges
            {
                throw new \RuntimeException('not used');
            }
        });
        $late = $this->order('2026-11-01 10:00:00', ['payment_gateway' => 'hitpay']);
        $state = PaymentGateway::query()->create(['gateway_key' => 'hitpay', 'api_config' => [], 'last_synced_at' => '2026-11-10 10:00:00', 'last_sync_balance_sen' => 100]);

        $this->assertSame([], $this->overdue()['hitpay'], 'below RM5 HitPay holds the money by design');

        $state->update(['last_sync_balance_sen' => null]);
        $this->assertSame([$late->order_number], $this->overdue()['hitpay'], 'an unread balance must not silence the alert');

        $state->update(['last_sync_balance_sen' => 600]);
        $this->assertSame([$late->order_number], $this->overdue()['hitpay']);
    }

    /** ADR-022 2026-12-11 Curlec addendum, decision 10: a payment no gateway ever finished is emailed once a day. */
    public function test_the_daily_check_emails_an_order_still_pending_past_the_flag_hours(): void
    {
        Carbon::setTestNow('2026-12-11 01:00:00');
        $stuck = $this->order('2026-12-10 00:30:00', ['payment_status' => 'pending', 'delivery_status' => 'not_started', 'paid_at' => null, 'delivered_at' => null, 'created_at' => '2026-12-10 00:30:00']);
        $this->order('2026-12-10 23:00:00', ['payment_status' => 'pending', 'delivery_status' => 'not_started', 'paid_at' => null, 'delivered_at' => null, 'created_at' => '2026-12-10 23:00:00']);
        $this->mock(BackupFailureAlerter::class)->shouldReceive('alert')->once()
            ->withArgs(fn (string $subject, string $body) => $subject === 'Payments need attention' && str_contains($body, "1 order(s) still pending after 24 hours: {$stuck->order_number}."));

        $this->artisan('app:check-late-settlements')->assertSuccessful();
    }
}
