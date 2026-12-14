<?php

namespace Tests\Feature\Http\Controllers\ResellerPortal;

use App\Models\AffiliateUser;
use App\Models\PaymentMethod;
use App\Models\Reseller;
use App\Models\ResellerTier;
use App\Models\WalletTopupAttempt;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\PaymentRequest;
use App\Services\Payment\PaymentResponse;
use App\Services\Payment\PaymentWebhookEvent;
use App\Services\Reseller\WalletTopupAttemptStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

/**
 * ADR-072 decision 5 / PR-G: the Reseller (wallet) portal's Wallet
 * screen — balance + ledger history + self-serve CHIP top-up.
 */
class WalletControllerTest extends TestCase
{
    use RefreshDatabase;

    private function tokenFor(Reseller $reseller): string
    {
        $user = AffiliateUser::query()->create([
            'owner_type' => 'reseller', 'owner_id' => $reseller->id,
            'name' => 'Reseller Staff', 'email' => 'staff+'.$reseller->id.'@wallet-reseller.test',
            'password' => Hash::make('secret-password'), 'is_active' => true,
        ]);

        return $user->createToken('affiliate')->plainTextToken;
    }

    private function reseller(bool $withTier = true): Reseller
    {
        $tierId = $withTier
            ? ResellerTier::query()->create(['name' => 'Gold', 'markup_percent' => 5, 'is_active' => true, 'sort_order' => 1])->id
            : null;
        $reseller = Reseller::query()->create(['business_name' => 'Wallet Reseller', 'is_active' => true, 'reseller_tier_id' => $tierId]);
        app(LedgerService::class)->openAccount(LedgerOwnerType::ResellerWallet, $reseller->id);

        return $reseller;
    }

    private function activeFpx(): void
    {
        PaymentMethod::query()->create([
            'channel_code' => 'fpx', 'label' => 'Online Banking (FPX)', 'category' => 'fpx',
            'gateway' => 'chip', 'is_active' => true, 'percentage_rate' => 0.0, 'flat_fee_minor' => 100,
        ]);
    }

    /** @param  list<string>  $endedRefs  purchases CHIP has ended for good (single_attempt: cancelled at the bank) */
    private function bindGateway(array $endedRefs = []): void
    {
        $gateway = new class($endedRefs) implements PaymentGateway
        {
            public function __construct(private readonly array $endedRefs) {}

            public function createPayment(PaymentRequest $request): PaymentResponse
            {
                return PaymentResponse::success([
                    'payment_request_id' => 'pr-'.$request->referenceId,
                    'actions' => [['type' => 'REDIRECT', 'value' => 'https://gate.chip-in.asia/p/'.$request->referenceId]],
                ]);
            }

            public function getPayment(string $paymentRequestId): PaymentResponse
            {
                $ended = in_array($paymentRequestId, $this->endedRefs, true);

                return PaymentResponse::success(
                    ['payment_request_id' => $paymentRequestId, 'failure_is_final' => $ended],
                    status: $ended ? PaymentStatus::Failed : null,
                );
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
        };

        $this->app->bind('payment-gateway.chip', fn () => $gateway);
    }

    public function test_show_returns_the_wallet_balance_and_ledger_history(): void
    {
        $reseller = $this->reseller();
        app(LedgerService::class)->credit(LedgerOwnerType::ResellerWallet, $reseller->id, 5000, 'wallet_topup');
        $token = $this->tokenFor($reseller);

        $this->withToken($token)->getJson('/api/reseller-portal/wallet')
            ->assertOk()
            ->assertJsonPath('balance', 5000)
            ->assertJsonPath('entries.data.0.type', 'wallet_topup');
    }

    public function test_topup_creates_a_pending_attempt_and_returns_a_checkout_url(): void
    {
        $this->activeFpx();
        $this->bindGateway();
        $reseller = $this->reseller();
        $token = $this->tokenFor($reseller);

        $response = $this->withToken($token)->postJson('/api/reseller-portal/wallet/topup', [
            'amount_sen' => 5000, 'channel_code' => 'fpx',
        ]);

        $response->assertCreated()
            ->assertJsonPath('amount_sen', 5000)
            ->assertJsonPath('total_charged_sen', 5100);
        $this->assertStringContainsString('gate.chip-in.asia', $response->json('checkout_url'));
    }

    public function test_topup_rejects_an_amount_below_the_minimum(): void
    {
        $this->activeFpx();
        $this->bindGateway();
        $token = $this->tokenFor($this->reseller());

        $this->withToken($token)->postJson('/api/reseller-portal/wallet/topup', [
            'amount_sen' => 999, 'channel_code' => 'fpx',
        ])->assertUnprocessable();
    }

    public function test_topup_rejects_a_second_attempt_while_one_is_pending(): void
    {
        $this->activeFpx();
        $this->bindGateway();
        $reseller = $this->reseller();
        $token = $this->tokenFor($reseller);

        $this->withToken($token)->postJson('/api/reseller-portal/wallet/topup', [
            'amount_sen' => 5000, 'channel_code' => 'fpx',
        ])->assertCreated();

        $this->withToken($token)->postJson('/api/reseller-portal/wallet/topup', [
            'amount_sen' => 5000, 'channel_code' => 'fpx',
        ])->assertUnprocessable();
    }

    // --- ADR-130: the bank picked on the portal ---

    public function test_topup_with_a_bank_goes_straight_to_it_and_stores_the_plain_url(): void
    {
        $this->activeFpx();
        $this->bindGateway();
        $token = $this->tokenFor($this->reseller());

        $response = $this->withToken($token)->postJson('/api/reseller-portal/wallet/topup', [
            'amount_sen' => 5000, 'channel_code' => 'fpx', 'fpx_bank_code' => 'MB2U0227',
        ]);

        $stored = WalletTopupAttempt::query()->firstOrFail()->checkout_url;
        $response->assertCreated();
        $this->assertSame($stored.'?preferred=fpx&fpx_bank_code=MB2U0227', $response->json('checkout_url'));
        $this->assertStringNotContainsString('fpx_bank_code', $stored);
    }

    public function test_topup_refuses_an_unlisted_bank_and_a_bank_on_another_channel(): void
    {
        $this->activeFpx();
        PaymentMethod::query()->create([
            'channel_code' => 'dnqr', 'label' => 'DuitNow QR', 'category' => 'duitnow_qr', 'gateway' => 'chip',
            'is_active' => true, 'percentage_rate' => 0.0, 'flat_fee_minor' => 100,
        ]);
        $this->bindGateway();
        $token = $this->tokenFor($this->reseller());

        $this->withToken($token)->postJson('/api/reseller-portal/wallet/topup', [
            'amount_sen' => 5000, 'channel_code' => 'fpx', 'fpx_bank_code' => 'XXX9999',
        ])->assertUnprocessable()->assertJsonValidationErrors('fpx_bank_code');
        $this->withToken($token)->postJson('/api/reseller-portal/wallet/topup', [
            'amount_sen' => 5000, 'channel_code' => 'dnqr', 'fpx_bank_code' => 'MB2U0227',
        ])->assertUnprocessable()->assertJsonValidationErrors('fpx_bank_code');
        $this->assertDatabaseCount('wallet_topup_attempts', 0);
    }

    // --- ADR-110 2026-10-29: a failed attempt is final ---

    public function test_a_top_up_whose_purchase_was_cancelled_at_the_bank_does_not_block_a_new_one(): void
    {
        $this->activeFpx();
        $this->bindGateway();
        $token = $this->tokenFor($this->reseller());
        $first = $this->withToken($token)->postJson('/api/reseller-portal/wallet/topup', ['amount_sen' => 5000, 'channel_code' => 'fpx'])->assertCreated();
        $this->bindGateway([WalletTopupAttempt::query()->firstOrFail()->chip_payment_ref]);

        $second = $this->withToken($token)->postJson('/api/reseller-portal/wallet/topup', ['amount_sen' => 5000, 'channel_code' => 'fpx']);

        $second->assertCreated();
        $this->assertNotSame($first->json('reference'), $second->json('reference'));
        $this->assertSame(
            [WalletTopupAttemptStatus::Failed, WalletTopupAttemptStatus::Pending],
            WalletTopupAttempt::query()->orderBy('id')->get()->pluck('status')->all(),
        );
    }

    public function test_a_top_up_still_open_at_chip_keeps_blocking_a_second_one(): void
    {
        $this->activeFpx();
        $this->bindGateway();
        $token = $this->tokenFor($this->reseller());
        $this->withToken($token)->postJson('/api/reseller-portal/wallet/topup', ['amount_sen' => 5000, 'channel_code' => 'fpx'])->assertCreated();

        $this->withToken($token)->postJson('/api/reseller-portal/wallet/topup', ['amount_sen' => 5000, 'channel_code' => 'fpx'])->assertUnprocessable();

        $this->assertSame(1, WalletTopupAttempt::query()->count());
    }

    /** ADR-133 decision 20. */
    public function test_topup_is_refused_for_a_reseller_with_no_tier(): void
    {
        $this->activeFpx();
        $this->bindGateway();
        $token = $this->tokenFor($this->reseller(withTier: false));

        $this->withToken($token)->postJson('/api/reseller-portal/wallet/topup', [
            'amount_sen' => 5000, 'channel_code' => 'fpx',
        ])->assertUnprocessable()
            ->assertJsonPath('message', 'Your account has no pricing set up yet, so you cannot add balance. Contact PekanGame to set it up.');

        $this->assertSame(0, WalletTopupAttempt::query()->count());
    }

    // --- ADR-135: the pending card, resume and cancel ---

    private function startTopup(string $token): string
    {
        return $this->withToken($token)->postJson('/api/reseller-portal/wallet/topup', ['amount_sen' => 5000, 'channel_code' => 'fpx'])
            ->assertCreated()->json('reference');
    }

    /** Decision 1: the card comes from GET /wallet, a database read with no link in it. */
    public function test_show_carries_the_pending_top_up_without_its_link(): void
    {
        $this->activeFpx();
        $this->bindGateway();
        $token = $this->tokenFor($this->reseller());
        $this->withToken($token)->getJson('/api/reseller-portal/wallet')->assertOk()->assertJsonPath('pending_topup', null);
        $reference = $this->startTopup($token);

        $this->withToken($token)->getJson('/api/reseller-portal/wallet')
            ->assertOk()
            ->assertJsonPath('pending_topup.reference', $reference)
            ->assertJsonPath('pending_topup.amount_sen', 5000)
            ->assertJsonPath('pending_topup.total_charged_sen', 5100)
            ->assertJsonPath('pending_topup.has_link', true)
            ->assertJsonMissingPath('pending_topup.checkout_url');
    }

    public function test_resume_returns_the_link_and_a_dead_one_is_refused(): void
    {
        $this->activeFpx();
        $this->bindGateway();
        $token = $this->tokenFor($this->reseller());
        $reference = $this->startTopup($token);

        $this->withToken($token)->postJson("/api/reseller-portal/wallet/topup/{$reference}/resume")
            ->assertOk()->assertJsonPath('checkout_url', 'https://gate.chip-in.asia/p/'.$reference);

        $this->bindGateway([WalletTopupAttempt::query()->firstOrFail()->chip_payment_ref]);
        $this->withToken($token)->postJson("/api/reseller-portal/wallet/topup/{$reference}/resume")->assertConflict();
        $this->assertSame(WalletTopupAttemptStatus::Failed, WalletTopupAttempt::query()->firstOrFail()->status);
    }

    public function test_cancel_ends_the_top_up_and_unblocks_a_new_one(): void
    {
        $this->activeFpx();
        $this->bindGateway();
        $token = $this->tokenFor($this->reseller());
        $reference = $this->startTopup($token);
        $this->bindGateway([WalletTopupAttempt::query()->firstOrFail()->chip_payment_ref]);

        $this->withToken($token)->postJson("/api/reseller-portal/wallet/topup/{$reference}/cancel")
            ->assertOk()->assertJsonPath('outcome', 'cancelled');

        $this->withToken($token)->getJson('/api/reseller-portal/wallet')->assertJsonPath('pending_topup', null);
        $this->startTopup($token);
    }

    /** A purchase CHIP still takes payment for is not cancelled here (the double says "still open"). */
    public function test_cancel_of_a_payment_still_in_progress_is_refused(): void
    {
        $this->activeFpx();
        $this->bindGateway();
        $token = $this->tokenFor($this->reseller());
        $reference = $this->startTopup($token);

        $this->withToken($token)->postJson("/api/reseller-portal/wallet/topup/{$reference}/cancel")
            ->assertStatus(409)->assertJsonPath('outcome', 'in_flight');

        $this->assertSame(WalletTopupAttemptStatus::Pending, WalletTopupAttempt::query()->firstOrFail()->status);
    }

    public function test_another_resellers_top_up_is_not_found(): void
    {
        $this->activeFpx();
        $this->bindGateway();
        $reference = $this->startTopup($this->tokenFor($this->reseller()));
        $stranger = $this->tokenFor($this->reseller());
        $this->app['auth']->forgetGuards(); // Sanctum otherwise keeps the first user for the whole test

        $this->withToken($stranger)->postJson("/api/reseller-portal/wallet/topup/{$reference}/cancel")->assertNotFound();
        $this->withToken($stranger)->postJson("/api/reseller-portal/wallet/topup/{$reference}/resume")->assertNotFound();
    }

    /** Decision 9: every call reaches CHIP, so each route has its own limit. */
    public function test_cancel_is_rate_limited(): void
    {
        $this->activeFpx();
        $this->bindGateway();
        $token = $this->tokenFor($this->reseller());
        $reference = $this->startTopup($token);

        for ($i = 0; $i < 5; $i++) {
            $this->withToken($token)->postJson("/api/reseller-portal/wallet/topup/{$reference}/cancel")->assertStatus(409);
        }

        $this->withToken($token)->postJson("/api/reseller-portal/wallet/topup/{$reference}/cancel")->assertTooManyRequests();
    }
}
