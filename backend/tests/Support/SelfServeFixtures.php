<?php

namespace Tests\Support;

use App\Models\AdminUser;
use App\Models\PartnerApplication;
use App\Models\PaymentMethod;
use App\Models\Reseller;
use App\Models\ResellerTier;
use App\Models\WalletTopupAttempt;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\PartnerApplication\PartnerApplicationDocuments;
use App\Services\PartnerApplication\PartnerApplicationService;
use App\Services\PartnerApplication\SelfServeSignupService;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\PaymentRequest;
use App\Services\Payment\PaymentResponse;
use App\Services\Payment\PaymentWebhookEvent;
use App\Services\Reseller\ResellerWalletService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/** ADR-133 2026-12-23 addendum: a self-serve application, its Pay and its first paid top-up, for tests. */
trait SelfServeFixtures
{
    private PartnerApplicationService $applications;

    private SelfServeSignupService $signup;

    private ResellerTier $tierS;

    private ResellerTier $tierSS;

    protected function setUpSelfServe(): void
    {
        config(['services.resend.api_key' => 'sk_test', 'services.onboarding.url' => 'https://onboarding.test', 'filesystems.kyc_disk' => 'local']);
        Storage::fake('local');
        Http::fake(fn () => Http::response(['success' => true]));
        $this->bindGateway();
        PaymentMethod::query()->create([
            'channel_code' => 'fpx', 'label' => 'Online Banking (FPX)', 'category' => 'fpx', 'gateway' => 'chip',
            'is_active' => true, 'percentage_rate' => 0.0, 'flat_fee_minor' => 100,
        ]);
        $this->tierS = ResellerTier::query()->create(['name' => 'Tier S', 'markup_percent' => 8, 'is_active' => true, 'sort_order' => 3, 'self_serve_first_topup_sen' => 100_00]);
        $this->tierSS = ResellerTier::query()->create(['name' => 'Tier SS', 'markup_percent' => 6, 'is_active' => true, 'sort_order' => 2, 'self_serve_first_topup_sen' => 300_00]);
        $this->applications = app(PartnerApplicationService::class);
        $this->signup = app(SelfServeSignupService::class);
    }

    private function bindGateway(): void
    {
        $gateway = new class implements PaymentGateway
        {
            public function createPayment(PaymentRequest $request): PaymentResponse
            {
                return PaymentResponse::success([
                    'payment_request_id' => 'pr-'.$request->referenceId,
                    'actions' => [['type' => 'REDIRECT', 'value' => 'https://gate.chip-in.asia/p/'.$request->referenceId]],
                ]);
            }

            public function getPayment(string $paymentRequestId): PaymentResponse
            {
                return PaymentResponse::success(['payment_request_id' => $paymentRequestId], status: null);
            }

            public function cancelPayment(string $paymentRequestId): PaymentResponse
            {
                return PaymentResponse::success(['payment_request_id' => $paymentRequestId]);
            }

            public function verifyWebhookSignature(Request $request): bool
            {
                return true;
            }

            public function parseWebhookEvent(array $payload): PaymentWebhookEvent
            {
                throw new \LogicException('not used');
            }
        };
        $this->app->bind('payment-gateway.chip', fn () => $gateway);
    }

    /** A self-serve application at the documents step with every required document uploaded. */
    private function readyApplication(bool $selfServe = true, string $email = 'aina@example.test'): PartnerApplication
    {
        $application = $this->applications->inviteDirectly([
            'applicant_type' => PartnerApplication::TYPE_COMPANY, 'owner_name' => 'Aina', 'business_name' => 'Aina Gaming Sdn Bhd',
            'email' => $email, 'phone' => '0123456789', 'experience' => '2 years', 'monthly_sales_range' => '1k_5k',
            'main_games' => 'MLBB', 'order_channel' => 'portal', 'heard_from' => 'a friend',
        ], AdminUser::factory()->superAdmin()->create()->id);
        $application->update(['self_serve' => $selfServe]);
        $this->applications->saveStageTwo($application, ['owner_address' => '1 Jalan A', 'business_address' => '2 Jalan B']);
        $documents = app(PartnerApplicationDocuments::class);
        $documents->store($application, 'ssm', UploadedFile::fake()->create('ssm.pdf', 100, 'application/pdf'));
        $documents->store($application, 'bank_statement', UploadedFile::fake()->create('bank.pdf', 100, 'application/pdf'));

        return $application->fresh();
    }

    private function pay(PartnerApplication $application, ResellerTier $tier): WalletTopupAttempt
    {
        return $this->signup->startPayment($application->fresh(), $tier->id, 'fpx', []);
    }

    private function paid(WalletTopupAttempt $attempt): void
    {
        app(ResellerWalletService::class)->completeTopup($attempt->fresh());
    }

    private function balance(Reseller $reseller): int
    {
        return app(LedgerService::class)->balance(LedgerOwnerType::ResellerWallet, $reseller->id);
    }
}
