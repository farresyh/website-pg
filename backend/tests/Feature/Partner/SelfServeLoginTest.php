<?php

namespace Tests\Feature\Partner;

use App\Models\AdminUser;
use App\Models\AffiliateUser;
use App\Models\PartnerApplication;
use App\Models\PaymentMethod;
use App\Models\Reseller;
use App\Models\ResellerTier;
use App\Services\PartnerApplication\PartnerApplicationDocuments;
use App\Services\PartnerApplication\PartnerApplicationService;
use App\Services\PartnerApplication\PartnerApplicationStatus as Status;
use App\Services\PartnerApplication\SelfServeSignupService;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\PaymentRequest;
use App\Services\Payment\PaymentResponse;
use App\Services\Payment\PaymentWebhookEvent;
use App\Services\Reseller\ResellerWalletService;
use App\Support\AccountLoginThrottle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * ADR-133 2026-12-23 addendum, decisions 2–3 and 13: an applicant signs up with a password, signs
 * in on the portal's one login before paying and lands on its step, and signs in to the portal with
 * the same password once paid.
 */
class SelfServeLoginTest extends TestCase
{
    use RefreshDatabase;

    private PartnerApplicationService $applications;

    private ResellerTier $tier;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.resend.api_key' => 'sk_test', 'services.onboarding.url' => 'https://onboarding.test', 'filesystems.kyc_disk' => 'local']);
        Storage::fake('local');
        Http::fake(fn () => Http::response(['success' => true]));
        $this->app->bind('payment-gateway.chip', fn () => new class implements PaymentGateway
        {
            public function createPayment(PaymentRequest $request): PaymentResponse
            {
                return PaymentResponse::success(['payment_request_id' => 'pr-'.$request->referenceId, 'actions' => [['type' => 'REDIRECT', 'value' => 'https://gate.chip-in.asia/p/'.$request->referenceId]]]);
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
        });
        PaymentMethod::query()->create(['channel_code' => 'fpx', 'label' => 'FPX', 'category' => 'fpx', 'gateway' => 'chip', 'is_active' => true, 'percentage_rate' => 0.0, 'flat_fee_minor' => 100]);
        $this->tier = ResellerTier::query()->create(['name' => 'Tier S', 'markup_percent' => 8, 'is_active' => true, 'sort_order' => 3, 'self_serve_first_topup_sen' => 100_00]);
        $this->applications = app(PartnerApplicationService::class);
    }

    /** @return array<string, mixed> */
    private function answers(array $overrides = []): array
    {
        return array_merge([
            'applicant_type' => PartnerApplication::TYPE_COMPANY, 'owner_name' => 'Aina', 'business_name' => 'Aina Gaming Sdn Bhd',
            'email' => 'Aina@Example.test', 'phone' => '0123456789', 'experience' => '2 years', 'monthly_sales_range' => '1k_5k',
            'main_games' => 'MLBB', 'order_channel' => 'portal', 'heard_from' => 'a friend', 'password' => 'secret-pass-1',
        ], $overrides);
    }

    private function lastToken(string $marker): string
    {
        $body = Http::recorded()->map(fn ($pair) => (string) ($pair[0]['html'] ?? ''))->filter(fn ($b) => str_contains($b, $marker))->last();
        $this->assertNotNull($body, "no email with {$marker}");
        preg_match('#'.preg_quote($marker, '#').'([A-Za-z0-9]{64})#', $body, $m);

        return $m[1];
    }

    /** Signed up with a password and confirmed: the self-serve applicant at the documents step. */
    private function confirmed(): PartnerApplication
    {
        $this->applications->submitStageOne($this->answers());
        $this->assertIsString($this->applications->verifyEmail($this->lastToken('token=')), 'a self-serve confirmation answers with its stage-two token');

        return PartnerApplication::query()->sole();
    }

    private function login(string $password = 'secret-pass-1', string $email = 'aina@example.test')
    {
        return $this->postJson('/api/affiliate/login', ['email' => $email, 'password' => $password]);
    }

    private function withDocuments(PartnerApplication $application): void
    {
        $this->applications->saveStageTwo($application, ['owner_address' => '1 Jalan A', 'business_address' => '2 Jalan B']);
        $documents = app(PartnerApplicationDocuments::class);
        $documents->store($application, 'ssm', UploadedFile::fake()->create('ssm.pdf', 100, 'application/pdf'));
        $documents->store($application, 'bank_statement', UploadedFile::fake()->create('bank.pdf', 100, 'application/pdf'));
    }

    public function test_a_sign_up_with_a_password_is_self_serve_and_goes_straight_to_documents(): void
    {
        $application = $this->confirmed();

        $this->assertTrue($application->self_serve);
        $this->assertSame(Status::Invited, $application->status, 'no screening step');
        $this->assertTrue(Hash::check('secret-pass-1', $application->password));
        $this->assertArrayNotHasKey('password', $application->toArray());
    }

    public function test_signing_in_before_payment_lands_on_the_step_with_an_onboarding_session(): void
    {
        $application = $this->confirmed();

        $answer = $this->login()->assertOk()->assertJson(['onboarding' => true, 'step' => 'documents'])->json();
        $this->assertArrayNotHasKey('token', $answer, 'never a portal token before payment');

        $this->getJson('/api/onboarding/stage-two/'.$answer['onboarding_token'])->assertOk()->assertJson(['step' => 'documents']);

        $this->withDocuments($application);
        $this->login()->assertOk()->assertJson(['step' => 'pay']);
    }

    public function test_a_wrong_password_gets_the_generic_error_and_counts_toward_the_one_lockout(): void
    {
        $this->confirmed();

        $throttle = new AccountLoginThrottle('affiliate', 'aina@example.test');
        foreach (range(1, 9) as $_) {
            $throttle->recordFailure();
        }

        $this->login('wrong-pass-1')->assertStatus(422)->assertJsonPath('errors.email.0', 'The provided credentials are incorrect.');
        $this->login()->assertStatus(429)->assertJsonMissingPath('onboarding');
    }

    public function test_after_pay_and_before_payment_lands_says_payment_pending(): void
    {
        $application = $this->confirmed();
        $this->withDocuments($application);
        app(SelfServeSignupService::class)->startPayment($application->fresh(), $this->tier->id, 'fpx', []);

        $this->login()->assertOk()->assertJson(['onboarding' => true, 'step' => 'payment_pending']);
    }

    public function test_once_paid_the_same_password_signs_in_to_the_portal_with_no_set_password_email(): void
    {
        $application = $this->confirmed();
        $this->withDocuments($application);
        $attempt = app(SelfServeSignupService::class)->startPayment($application->fresh(), $this->tier->id, 'fpx', []);
        $mailsBefore = Http::recorded()->count();

        app(ResellerWalletService::class)->completeTopup($attempt->fresh());

        $this->login()->assertOk()->assertJsonStructure(['token', 'reseller' => ['id']])->assertJsonMissingPath('onboarding');
        $bodies = Http::recorded()->slice($mailsBefore)->map(fn ($pair) => (string) ($pair[0]['html'] ?? ''))->implode("\n");
        $this->assertStringNotContainsString('set-password', $bodies);
        $this->assertNull($application->fresh()->password, 'the hash moved to the portal login');
    }

    public function test_forgot_password_before_payment_emails_the_onboarding_link_never_a_portal_reset(): void
    {
        $application = $this->confirmed();
        $this->withDocuments($application);
        app(SelfServeSignupService::class)->startPayment($application->fresh(), $this->tier->id, 'fpx', []);

        $this->postJson('/api/affiliate/forgot-password', ['email' => 'aina@example.test'])->assertOk();

        $token = $this->lastToken('/onboard/');
        $this->assertStringNotContainsString('set-password', Http::recorded()->map(fn ($pair) => (string) ($pair[0]['html'] ?? ''))->last());
        $this->putJson("/api/onboarding/stage-two/{$token}/password", ['password' => 'fresh-pass-22', 'password_confirmation' => 'fresh-pass-22'])->assertOk();
        $this->login('fresh-pass-22')->assertOk()->assertJson(['onboarding' => true]);
        $this->assertNull(AffiliateUser::query()->where('owner_id', $application->fresh()->reseller_id)->value('password'));
    }

    public function test_invite_directly_is_self_serve_and_without_a_password_gets_the_invite_once_paid(): void
    {
        $application = $this->applications->inviteDirectly(array_merge($this->answers(), ['email' => 'zul@example.test']), AdminUser::factory()->superAdmin()->create()->id);
        $this->assertTrue($application->self_serve);
        $this->withDocuments($application);
        $attempt = app(SelfServeSignupService::class)->startPayment($application->fresh(), $this->tier->id, 'fpx', []);

        app(ResellerWalletService::class)->completeTopup($attempt->fresh());

        $this->assertStringContainsString('set-password', Http::recorded()->map(fn ($pair) => (string) ($pair[0]['html'] ?? ''))->implode("\n"));
        $this->assertSame(1, Reseller::query()->count());
    }

    public function test_a_self_serve_application_cannot_take_the_old_submit(): void
    {
        $application = $this->confirmed();
        $this->withDocuments($application);

        $this->expectException(ValidationException::class);
        $this->applications->submitStageTwo($application->fresh());
    }

    public function test_a_sign_up_without_a_password_keeps_the_old_screened_flow(): void
    {
        $this->applications->submitStageOne($this->answers(['password' => null]));
        $this->applications->verifyEmail($this->lastToken('token='));

        $application = PartnerApplication::query()->sole();
        $this->assertFalse($application->self_serve);
        $this->assertSame(Status::New, $application->status);
    }
}
