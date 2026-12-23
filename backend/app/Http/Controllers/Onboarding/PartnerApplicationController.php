<?php

namespace App\Http\Controllers\Onboarding;

use App\Http\Controllers\Controller;
use App\Http\Requests\Onboarding\PayStageTwoRequest;
use App\Http\Requests\Onboarding\SaveStageTwoRequest;
use App\Http\Requests\Onboarding\SetOnboardingPasswordRequest;
use App\Http\Requests\Onboarding\StoreStageOneRequest;
use App\Http\Requests\Onboarding\SubmitStageTwoRequest;
use App\Http\Requests\Onboarding\UploadDocumentRequest;
use App\Http\Requests\Onboarding\VerifyEmailRequest;
use App\Models\PartnerApplication;
use App\Models\PartnerApplicationDocument;
use App\Models\PlatformSettings;
use App\Models\ResellerTier;
use App\Models\WalletTopupAttempt;
use App\Services\PartnerApplication\PartnerApplicationDocuments;
use App\Services\PartnerApplication\PartnerApplicationNotice;
use App\Services\PartnerApplication\PartnerApplicationService;
use App\Services\PartnerApplication\SelfServeSignupService;
use App\Services\Payment\Chip\FpxBankRedirect;
use App\Services\PlayerCheck\TurnstileVerifier;
use App\Services\Reseller\InvalidWalletTopupAmountException;
use App\Services\Reseller\PendingWalletTopupAlreadyExistsException;
use App\Services\Reseller\PublicResellerPriceListService;
use App\Services\Reseller\WalletTopupAttemptStatus;
use App\Services\Reseller\WalletTopupCheckoutFailedException;
use Illuminate\Http\JsonResponse;

/**
 * ADR-133 decisions 3–8: the public reseller application, no login. Stage 1 is behind the admin's
 * "Public applications open" switch, a throttle and Turnstile; stage 2 is reached only through the
 * single-use link emailed to the verified address, so it needs neither. Responses carry the
 * applicant's own answers only, never a storage path.
 */
class PartnerApplicationController extends Controller
{
    public function __construct(
        private readonly PartnerApplicationService $applications,
        private readonly PartnerApplicationDocuments $documents,
        private readonly PublicResellerPriceListService $priceList,
    ) {}

    public function status(): JsonResponse
    {
        return response()->json([
            'open' => PlatformSettings::current()->partner_applications_open,
            'notice' => PartnerApplicationNotice::stage(1),
            // 2026-12-23 addendum, decision 3: an unfinished sign-up signs in on the portal's one login.
            'portal_login_url' => rtrim((string) config('services.reseller_portal.url'), '/').'/login',
        ]);
    }

    public function store(StoreStageOneRequest $request, TurnstileVerifier $turnstile): JsonResponse
    {
        if (! PlatformSettings::current()->partner_applications_open) {
            return response()->json(['message' => 'Applications are not open right now.', 'reason' => 'applications_closed'], 403);
        }
        if (! $turnstile->isConfigured()) {
            return response()->json(['message' => 'Applications are not available right now.', 'reason' => 'verification_unavailable'], 503);
        }

        $data = $request->validated();
        if (! $turnstile->verify($data['turnstile_token'], $request->ip())) {
            return response()->json(['message' => 'Please complete the verification and try again.', 'reason' => 'turnstile_failed'], 422);
        }

        $this->applications->submitStageOne($data);

        return response()->json(['message' => 'Check your email for a link to confirm your application.'], 202);
    }

    public function verify(VerifyEmailRequest $request): JsonResponse
    {
        $verified = $this->applications->verifyEmail($request->validated('token'));
        if ($verified === false) {
            return response()->json(['message' => 'This link has expired or was already used.', 'reason' => 'link_invalid'], 422);
        }
        if (is_string($verified)) {
            return response()->json(['message' => 'Thanks, your email is confirmed. Next, send your documents.', 'onboarding_url' => self::onboardingUrl($verified)]);
        }

        return response()->json(['message' => 'Thanks, your email is confirmed. We will review your application and contact you.']);
    }

    public function show(string $token): JsonResponse
    {
        return response()->json($this->shape($this->resolve($token)));
    }

    public function update(SaveStageTwoRequest $request, string $token): JsonResponse
    {
        return response()->json($this->shape($this->applications->saveStageTwo($this->resolve($token), $request->validated())));
    }

    public function upload(UploadDocumentRequest $request, string $token): JsonResponse
    {
        $application = $this->resolve($token);
        $this->documents->store($application, $request->validated('kind'), $request->file('file'));

        return response()->json($this->shape($application->fresh()), 201);
    }

    public function destroyDocument(string $token, int $document): JsonResponse
    {
        $application = $this->resolve($token);
        $this->documents->delete($application->documents()->findOrFail($document));

        return response()->json($this->shape($application->fresh()));
    }

    /** ADR-133 2026-12-23 addendum, decision 3: the new password from a forgot-password onboarding link. */
    public function setPassword(SetOnboardingPasswordRequest $request, string $token): JsonResponse
    {
        $this->applications->setOnboardingPassword($this->resolve($token), $request->validated('password'));

        return response()->json(['message' => 'Your password is set. Sign in with it to carry on.']);
    }

    public function submit(SubmitStageTwoRequest $request, string $token): JsonResponse
    {
        $this->applications->submitStageTwo($this->resolve($token));

        return response()->json(['message' => 'Thanks, your documents are submitted. We will review them and email you.']);
    }

    /**
     * ADR-133 2026-12-23 addendum, decisions 5–7: the self-serve Pay. Answers like the portal's
     * Add Balance (`WalletController::topup()`): the checkout to open, or why it cannot start.
     */
    public function pay(PayStageTwoRequest $request, string $token, SelfServeSignupService $signup): JsonResponse
    {
        try {
            $attempt = $signup->startPayment(
                $this->resolve($token),
                (int) $request->validated('reseller_tier_id'),
                $request->validated('channel_code'),
                $request->validated('channel_properties') ?? [],
            );
        } catch (InvalidWalletTopupAmountException|PendingWalletTopupAlreadyExistsException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (WalletTopupCheckoutFailedException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json([
            'reference' => $attempt->reference,
            'checkout_url' => $attempt->status === WalletTopupAttemptStatus::Pending
                ? FpxBankRedirect::applyToUrl($attempt->checkout_url, $request->validated('fpx_bank_code'))
                : $attempt->checkout_url,
            'amount_sen' => $attempt->amount_sen,
            'total_charged_sen' => $attempt->total_charged_sen,
            'expires_at' => $attempt->expires_at?->toIso8601String(),
        ], 201);
    }

    /** The onboarding page for a stage-two token (the sign-in and the email confirmation lead here). */
    public static function onboardingUrl(string $token): string
    {
        return rtrim((string) config('services.onboarding.url'), '/').'/onboard/'.$token;
    }

    private function resolve(string $token): PartnerApplication
    {
        $application = strlen($token) === 64 ? $this->applications->findByStageTwoToken($token) : null;
        abort_if($application === null, 404, 'This link has expired or was already used.');

        return $application;
    }

    /** @return array<string, mixed> */
    private function shape(PartnerApplication $application): array
    {
        return [
            'status' => $application->status->value,
            'step' => $this->applications->step($application),
            'applicant_type' => $application->applicant_type,
            'owner_name' => $application->owner_name,
            'business_name' => $application->business_name,
            'email' => $application->email,
            'owner_address' => $application->owner_address,
            'business_address' => $application->business_address,
            'tax_number' => $application->tax_number,
            'expires_at' => $application->token_expires_at?->toISOString(),
            'required_documents' => PartnerApplicationDocuments::REQUIRED[$application->applicant_type],
            'document_limits' => PartnerApplicationDocuments::LIMITS,
            'documents' => $application->documents()->orderBy('id')->get()
                ->map(fn (PartnerApplicationDocument $d) => ['id' => $d->id, 'kind' => $d->kind, 'original_name' => $d->original_name, 'size_bytes' => $d->size_bytes])
                ->all(),
            'notice' => PartnerApplicationNotice::stage(2),
            'self_serve' => (bool) $application->self_serve,
            ...($application->self_serve ? $this->payStep($application) : []),
        ];
    }

    /**
     * Decisions 4 and 8: the tiers offered with their fixed first top-up and sample prices (never a
     * markup), and the unfinished first payment to continue, if one is still payable.
     *
     * @return array<string, mixed>
     */
    private function payStep(PartnerApplication $application): array
    {
        $tiers = ResellerTier::query()->where('is_active', true)->whereNotNull('self_serve_first_topup_sen')
            ->orderByDesc('sort_order')->orderByDesc('id')->get(['id', 'name', 'markup_percent', 'self_serve_first_topup_sen']);

        $pending = $application->reseller_id === null ? null : WalletTopupAttempt::query()->with('firstTier:id,name')
            ->where('reseller_id', $application->reseller_id)->where('status', WalletTopupAttemptStatus::Pending->value)
            ->where('expires_at', '>', now())->latest('id')->first();

        return [
            'tiers' => $tiers->map(fn (ResellerTier $t) => ['id' => $t->id, 'name' => $t->name, 'first_topup_sen' => $t->self_serve_first_topup_sen])->values()->all(),
            'samples' => $this->priceList->samples($tiers),
            'pending_payment' => $pending === null ? null : [
                'checkout_url' => $pending->checkout_url,
                'amount_sen' => $pending->amount_sen,
                'tier_name' => $pending->firstTier?->name,
                'expires_at' => $pending->expires_at?->toIso8601String(),
            ],
        ];
    }
}
