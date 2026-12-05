<?php

namespace Tests\Feature\Services\Accounting;

use App\Models\ChipSettledTransaction;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\PaymentSettlement;
use App\Services\Accounting\SettlementReconciliationService;
use App\Services\Backup\BackupFailureAlerter;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            ChipSettledTransaction::query()->create([
                'gateway' => 'chip', 'transaction_id' => $settles->payment_ref, 'payment_ref' => $settles->payment_ref, 'matched_type' => 'order', 'matched_id' => $settles->id,
                'amount_sen' => 1100, 'fee_sen' => 100, 'net_amount_sen' => 1000, 'acquirer' => 'fpx', 'settled_on' => $dateTo, 'payment_settlement_id' => $batch->id,
            ]);
        }
    }

    /** @return array<string, list<string>> */
    private function overdue(): array
    {
        return array_map(fn (array $rows) => array_column($rows, 'reference'), app(SettlementReconciliationService::class)->overdueByGateway());
    }

    public function test_a_payment_older_than_n_days_before_the_last_covered_day_is_overdue(): void
    {
        $late = $this->order('2026-11-05 10:00:00');           // KL 5 Nov: more than 3 days before 10 Nov
        $this->order('2026-11-08 10:00:00');                   // KL 8 Nov: within 3 days
        $settled = $this->order('2026-11-04 10:00:00');
        $this->order('2026-11-01 10:00:00', ['payment_gateway' => 'hitpay']); // another gateway's: never CHIP's
        $this->settlement('2026-11-10', $settled);

        $this->assertSame(['chip' => [$late->order_number], 'hitpay' => []], $this->overdue());
    }

    public function test_no_settlement_yet_means_nothing_to_measure(): void
    {
        $this->order('2026-01-01 10:00:00');

        $this->assertSame(['chip' => [], 'hitpay' => []], $this->overdue());
    }

    public function test_the_days_come_from_the_panel_setting(): void
    {
        $this->order('2026-11-05 10:00:00');
        $this->settlement('2026-11-10');
        PaymentGateway::query()->create(['gateway_key' => 'chip', 'api_config' => [], 'settlement_alert_days' => 6]);

        $this->assertSame(['chip' => [], 'hitpay' => []], $this->overdue());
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
}
