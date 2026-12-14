<?php

namespace Tests\Feature\Console;

use App\Models\PaymentMethod;
use App\Models\Reseller;
use App\Models\ResellerBotWalletTopup;
use App\Models\WalletTopupAttempt;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\Charge;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\PaymentRequest;
use App\Services\Payment\PaymentResponse;
use App\Services\Payment\PaymentWebhookEvent;
use App\Services\Reseller\WalletTopupAttemptStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use RuntimeException;
use Tests\TestCase;

/**
 * PR-G planning addendum decision 9 — ReconcilePendingWalletTopupsCommand
 * catches a self-serve wallet top-up whose CHIP webhook never arrived.
 * Mirrors ReconcilePendingMembershipPaymentsCommandTest's own shape
 * exactly, expiry driven by the attempt's own hard `expires_at` rather
 * than a separate expire-after-hours config.
 */
class ReconcilePendingWalletTopupsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PaymentMethod::query()->create([
            'channel_code' => 'fpx', 'label' => 'FPX', 'category' => 'fpx', 'gateway' => 'chip',
            'is_active' => true, 'percentage_rate' => 0.0, 'flat_fee_minor' => 100,
        ]);
    }

    private function reseller(): Reseller
    {
        $reseller = Reseller::query()->create(['business_name' => 'Wallet Reseller', 'is_active' => true]);
        app(LedgerService::class)->openAccount(LedgerOwnerType::ResellerWallet, $reseller->id);

        return $reseller;
    }

    private function stalePending(array $overrides = []): WalletTopupAttempt
    {
        $reseller = $overrides['reseller'] ?? $this->reseller();
        unset($overrides['reseller']);

        $attempt = WalletTopupAttempt::query()->create(array_merge([
            'reseller_id' => $reseller->id,
            'reference' => 'WT-'.uniqid(),
            'amount_sen' => 5000,
            'total_charged_sen' => 5100,
            'channel_code' => 'fpx',
            'gateway' => 'chip',
            'status' => WalletTopupAttemptStatus::Pending->value,
            'chip_payment_ref' => 'chip-purchase-'.uniqid(),
            'expires_at' => now()->addMinutes(30),
        ], $overrides));

        $attempt->forceFill(['created_at' => now()->subMinutes(10)])->save();

        return $attempt->fresh();
    }

    private function bindGateway(string $rawStatus, ?int $amountSen): void
    {
        $this->app->bind('payment-gateway.chip', fn () => new class($rawStatus, $amountSen) implements PaymentGateway
        {
            public function __construct(private readonly string $rawStatus, private readonly ?int $amountSen) {}

            public function createPayment(PaymentRequest $request): PaymentResponse
            {
                throw new RuntimeException('not used');
            }

            public function getPayment(string $paymentRequestId): PaymentResponse
            {
                $status = match ($this->rawStatus) {
                    'paid' => PaymentStatus::Paid,
                    'error' => PaymentStatus::Failed,
                    default => PaymentStatus::Pending,
                };

                $data = ['status' => $this->rawStatus];
                if ($this->amountSen !== null) {
                    $data['charge'] = Charge::myr($this->amountSen);
                }

                return PaymentResponse::success($data, status: $status);
            }

            public function cancelPayment(string $paymentRequestId): PaymentResponse
            {
                return $this->getPayment($paymentRequestId);
            }

            public function verifyWebhookSignature(Request $request): bool
            {
                throw new RuntimeException('not used');
            }

            public function parseWebhookEvent(array $payload): PaymentWebhookEvent
            {
                throw new RuntimeException('not used');
            }
        });
    }

    public function test_a_paid_gateway_status_credits_the_wallet(): void
    {
        $attempt = $this->stalePending();
        $this->bindGateway('paid', $attempt->total_charged_sen);

        $this->artisan('app:reconcile-pending-wallet-topups')->assertSuccessful();

        $this->assertSame(WalletTopupAttemptStatus::Paid, $attempt->fresh()->status);
        $this->assertSame(5000, app(LedgerService::class)->balance(LedgerOwnerType::ResellerWallet, $attempt->reseller_id));
    }

    /**
     * ADR-022 2026-11-14 addendum: a top-up stays on the gateway it started on.
     * The method row now pointing elsewhere (an unbound gateway would throw)
     * and even being switched off doesn't change where it is reconciled.
     */
    public function test_a_started_top_up_is_reconciled_on_its_own_gateway_whatever_the_method_maps_to_now(): void
    {
        $attempt = $this->stalePending();
        PaymentMethod::query()->where('channel_code', 'fpx')->update(['gateway' => 'hitpay', 'is_active' => false]);
        $this->bindGateway('paid', $attempt->total_charged_sen);

        $this->artisan('app:reconcile-pending-wallet-topups')->assertSuccessful();

        $this->assertSame(WalletTopupAttemptStatus::Paid, $attempt->fresh()->status);
        $this->assertSame(5000, app(LedgerService::class)->balance(LedgerOwnerType::ResellerWallet, $attempt->reseller_id));
    }

    public function test_an_amount_mismatch_refuses_to_credit(): void
    {
        $attempt = $this->stalePending();
        $this->bindGateway('paid', 1);

        $this->artisan('app:reconcile-pending-wallet-topups')->assertSuccessful();

        $this->assertSame(WalletTopupAttemptStatus::Pending, $attempt->fresh()->status);
        $this->assertSame(0, app(LedgerService::class)->balance(LedgerOwnerType::ResellerWallet, $attempt->reseller_id));
    }

    public function test_a_failed_gateway_status_marks_the_attempt_failed(): void
    {
        $attempt = $this->stalePending();
        $this->bindGateway('error', null);

        $this->artisan('app:reconcile-pending-wallet-topups')->assertSuccessful();

        $this->assertSame(WalletTopupAttemptStatus::Failed, $attempt->fresh()->status);
    }

    public function test_a_still_pending_attempt_past_its_hard_expiry_window_is_expired(): void
    {
        $attempt = $this->stalePending(['expires_at' => now()->subMinute()]);
        $this->bindGateway('pending', null);

        $this->artisan('app:reconcile-pending-wallet-topups')->assertSuccessful();

        $this->assertSame(WalletTopupAttemptStatus::Expired, $attempt->fresh()->status);
    }

    public function test_an_attempt_with_no_chip_payment_ref_is_expired_once_past_its_window(): void
    {
        $attempt = $this->stalePending(['chip_payment_ref' => null, 'expires_at' => now()->subMinute()]);

        $this->artisan('app:reconcile-pending-wallet-topups')->assertSuccessful();

        $this->assertSame(WalletTopupAttemptStatus::Expired, $attempt->fresh()->status);
    }

    public function test_a_still_pending_attempt_within_its_window_is_left_alone(): void
    {
        $attempt = $this->stalePending();
        $this->bindGateway('pending', null);

        $this->artisan('app:reconcile-pending-wallet-topups')->assertSuccessful();

        $this->assertSame(WalletTopupAttemptStatus::Pending, $attempt->fresh()->status);
    }

    /**
     * Item 40 (2026-09-27 money-critical audit) — a `.topupbaki` Bot
     * top-up that was charged/credited (attempt already Paid) but whose
     * `ResellerBotWalletTopup` row was created after
     * `ResellerBotWalletTopupNotifier::notifyPaid()` already ran once and
     * found nothing (so `notified_at` stayed null forever). This command
     * now sweeps for exactly that state and sends the missed reply.
     */
    public function test_a_paid_bot_topup_missing_its_notification_gets_notified(): void
    {
        $reseller = $this->reseller();
        $attempt = WalletTopupAttempt::query()->create([
            'reseller_id' => $reseller->id,
            'reference' => 'WT-'.uniqid(),
            'amount_sen' => 5000,
            'total_charged_sen' => 5100,
            'channel_code' => 'fpx',
            'gateway' => 'chip',
            'status' => WalletTopupAttemptStatus::Paid->value,
            'expires_at' => now()->addMinutes(30),
        ]);
        $row = ResellerBotWalletTopup::query()->create([
            'reseller_id' => $reseller->id,
            'wallet_topup_attempt_id' => $attempt->id,
            'whatsapp_group_id' => 'g1@g.us',
        ]);

        $this->artisan('app:reconcile-pending-wallet-topups')->assertSuccessful();

        $this->assertNotNull($row->fresh()->notified_at);
    }

    public function test_an_already_notified_bot_topup_is_left_alone(): void
    {
        $reseller = $this->reseller();
        $attempt = WalletTopupAttempt::query()->create([
            'reseller_id' => $reseller->id,
            'reference' => 'WT-'.uniqid(),
            'amount_sen' => 5000,
            'total_charged_sen' => 5100,
            'channel_code' => 'fpx',
            'gateway' => 'chip',
            'status' => WalletTopupAttemptStatus::Paid->value,
            'expires_at' => now()->addMinutes(30),
        ]);
        $notifiedAt = now()->subMinute();
        $row = ResellerBotWalletTopup::query()->create([
            'reseller_id' => $reseller->id,
            'wallet_topup_attempt_id' => $attempt->id,
            'whatsapp_group_id' => 'g1@g.us',
            'notified_at' => $notifiedAt,
        ]);

        $this->artisan('app:reconcile-pending-wallet-topups')->assertSuccessful();

        $this->assertSame($notifiedAt->toDateTimeString(), $row->fresh()->notified_at->toDateTimeString());
    }

    public function test_a_bot_topup_whose_attempt_is_still_pending_is_not_notified_yet(): void
    {
        $reseller = $this->reseller();
        $attempt = WalletTopupAttempt::query()->create([
            'reseller_id' => $reseller->id,
            'reference' => 'WT-'.uniqid(),
            'amount_sen' => 5000,
            'total_charged_sen' => 5100,
            'channel_code' => 'fpx',
            'gateway' => 'chip',
            'status' => WalletTopupAttemptStatus::Pending->value,
            'expires_at' => now()->addMinutes(30),
        ]);
        $row = ResellerBotWalletTopup::query()->create([
            'reseller_id' => $reseller->id,
            'wallet_topup_attempt_id' => $attempt->id,
            'whatsapp_group_id' => 'g1@g.us',
        ]);

        $this->artisan('app:reconcile-pending-wallet-topups')->assertSuccessful();

        $this->assertNull($row->fresh()->notified_at);
    }

    // --- ADR-135 decision 10: re-check top-ups that ended in the last 24 hours ---

    private function ended(string $status, int $endedHoursAgo, ?string $chipRef = 'chip-ended'): WalletTopupAttempt
    {
        $attempt = $this->stalePending(['status' => $status, 'chip_payment_ref' => $chipRef]);
        $attempt->forceFill(['updated_at' => now()->subHours($endedHoursAgo)])->saveQuietly();

        return $attempt;
    }

    /** A payment that landed after the attempt ended, its webhook lost, is credited within the sweep. */
    public function test_a_recently_ended_top_up_chip_says_is_paid_is_credited(): void
    {
        $failed = $this->ended(WalletTopupAttemptStatus::Failed->value, 2);
        $expired = $this->ended(WalletTopupAttemptStatus::Expired->value, 23);
        $this->bindGateway('paid', 5100);

        $this->artisan('app:reconcile-pending-wallet-topups')->assertSuccessful();

        $this->assertSame(WalletTopupAttemptStatus::Paid, $failed->fresh()->status);
        $this->assertSame(WalletTopupAttemptStatus::Paid, $expired->fresh()->status);
        $this->assertSame(5000, app(LedgerService::class)->balance(LedgerOwnerType::ResellerWallet, $failed->reseller_id));
    }

    public function test_an_ended_top_up_older_than_a_day_or_with_no_purchase_is_not_asked_about(): void
    {
        $old = $this->ended(WalletTopupAttemptStatus::Failed->value, 25);
        $noPurchase = $this->ended(WalletTopupAttemptStatus::Failed->value, 1, chipRef: null);
        $this->bindGateway('paid', 5100);

        $this->artisan('app:reconcile-pending-wallet-topups')->assertSuccessful();

        $this->assertSame(WalletTopupAttemptStatus::Failed, $old->fresh()->status);
        $this->assertSame(WalletTopupAttemptStatus::Failed, $noPurchase->fresh()->status);
    }

    public function test_a_recently_ended_top_up_still_unpaid_at_chip_is_left_as_it_is(): void
    {
        $failed = $this->ended(WalletTopupAttemptStatus::Failed->value, 2);
        $this->bindGateway('error', null);

        $this->artisan('app:reconcile-pending-wallet-topups')->assertSuccessful();

        $this->assertSame(WalletTopupAttemptStatus::Failed, $failed->fresh()->status);
    }
}
