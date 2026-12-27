<?php

namespace App\Http\Controllers\Affiliate;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Onboarding\PartnerApplicationController as OnboardingApplicationController;
use App\Http\Middleware\UsePortalCookie;
use App\Http\Requests\Affiliate\AffiliateForgotPasswordRequest;
use App\Http\Requests\Affiliate\AffiliateLoginRequest;
use App\Http\Requests\Affiliate\AffiliateSetPasswordRequest;
use App\Models\AffiliateImpersonationSession;
use App\Models\AffiliateUser;
use App\Services\Affiliate\AffiliateInviteService;
use App\Services\Auth\AccountOwnerType;
use App\Services\Auth\PortalEmailCheck;
use App\Services\Auth\PortalSignIn;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\PartnerApplication\PartnerApplicationService;
use App\Services\Reseller\ResellerAccountStatus;
use App\Support\AccountLoginThrottle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

use function Illuminate\Support\defer;

/**
 * ADR-058 (58a): affiliate-portal authentication, on the `affiliate`
 * Sanctum guard. Mirrors App\Http\Controllers\Auth\AuthController's
 * shape (bearer token, generic credential error, deactivated-account
 * check, IP-logged failures — email only, never the attempted password)
 * against the separate affiliate_users table.
 */
class AffiliateAuthController extends Controller
{
    public function __construct(private readonly BackupFailureAlerter $alerter) {}

    public function login(AffiliateLoginRequest $request, ResellerAccountStatus $accountStatus, PartnerApplicationService $applications): JsonResponse
    {
        $email = $request->validated('email');
        $throttle = new AccountLoginThrottle('affiliate', $email);
        $throttle->ensureNotLocked();

        // ADR-133 2026-12-23 addendum, decision 13: an unpaid self-serve applicant signs in here
        // too, behind the same lockout, and gets its onboarding step — never a portal token.
        if (($onboarding = $applications->signInToOnboarding($email, $request->validated('password'))) !== null) {
            $throttle->clear();
            Log::info('Onboarding sign-in succeeded', ['email' => $email, 'ip' => $request->ip()]);

            return response()->json(['onboarding' => true, ...$onboarding, 'onboarding_url' => OnboardingApplicationController::onboardingUrl($onboarding['onboarding_token'])]);
        }

        $user = AffiliateUser::query()->where('email', $email)->first();

        // A row whose invite is still unaccepted has a null password —
        // Hash::check() would throw on null, so short-circuit to the same
        // generic error an unknown email gets.
        // ADR-148 S3: a PekanClip login signs in only at /api/clipper/login.
        if (! $user || $user->owner_type === AccountOwnerType::Clipper || $user->password === null || ! Hash::check($request->validated('password'), $user->password)) {
            // Only a real account alerts: made-up emails can't flood the inbox.
            if ($throttle->recordFailure() && $user) {
                $this->alerter->alert('Account locked', "Portal account {$email} was locked for 15 minutes after too many wrong passwords (last from IP {$request->ip()}).", 'Security');
            }
            Log::warning('Affiliate login failed: invalid credentials', [
                'email' => $email,
                'ip' => $request->ip(),
            ]);

            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        if (! $user->is_active) {
            Log::warning('Affiliate login failed: account deactivated', [
                'affiliate_user_id' => $user->id,
                'ip' => $request->ip(),
            ]);

            throw ValidationException::withMessages([
                'email' => ['This account has been deactivated.'],
            ]);
        }

        // ADR-142 decision 6: a deactivated reseller is refused at login, with the reason
        // and the way back, instead of a session that meets a 403 on every page. A
        // deactivated affiliate still logs in to a read-only portal (RES-5).
        $reseller = $user->resellerOwner();
        if ($reseller !== null && ($denial = $accountStatus->denial($reseller)) !== null) {
            Log::warning('Affiliate login failed: reseller deactivated', [
                'affiliate_user_id' => $user->id,
                'reason' => $denial->reason->value,
                'ip' => $request->ip(),
            ]);

            throw ValidationException::withMessages(['email' => [$denial->message]]);
        }

        $throttle->clear();
        $user->forceFill(['last_login_at' => now()])->save();

        Log::info('Affiliate login succeeded', [
            'affiliate_user_id' => $user->id,
            'owner_type' => $user->owner_type->value,
            'owner_id' => $user->owner_id,
            'ip' => $request->ip(),
        ]);

        // ADR-159 decisions 1 and 2: the portal gets a reseller's sign-in as a cookie, never as text.
        $cookie = $reseller !== null && UsePortalCookie::fromPortal($request) ? PortalSignIn::start($user, $request->isSecure()) : null;

        $response = response()->json([
            'token' => $cookie === null ? $user->createToken('affiliate')->plainTextToken : null,
            'affiliate_user' => $user->only(['id', 'owner_type', 'owner_id', 'name', 'email']),
            // ADR-072 decision 5 / PR-G: a Reseller (wallet) portal
            // account logs in through this exact same endpoint (PR-G
            // planning addendum decision 6) — 'affiliate' is only
            // populated for an owner_type=affiliate row, 'reseller' only
            // for owner_type=reseller, never both.
            'affiliate' => $user->affiliateOwner()?->only(['id', 'business_name', 'status']),
            'reseller' => $user->resellerOwner()?->only(['id', 'business_name', 'is_active']),
        ]);

        return $cookie === null ? $response : $response->withCookie($cookie);
    }

    /**
     * ADR-058 2026-11-12 addendum, decision 1: one generic answer whatever
     * the email, and the mail goes out after the response, so neither the
     * wording nor the timing tells whether an account exists.
     */
    public function forgotPassword(AffiliateForgotPasswordRequest $request, AffiliateInviteService $invites, PartnerApplicationService $applications): JsonResponse
    {
        $email = $request->validated('email');

        defer(function () use ($email, $invites, $applications) {
            // ADR-133 2026-12-23 addendum, decision 3: before payment the answer is a fresh onboarding link.
            if ($applications->sendOnboardingLink($email)) {
                Log::info('Onboarding link sent for a forgotten password', ['email' => $email]);

                return;
            }
            $user = AffiliateUser::query()->where('email', $email)->first();
            // ADR-148 S3: a clipper resets on PekanClip, never through the portal's link.
            $status = $user === null || $user->owner_type === AccountOwnerType::Clipper ? Password::INVALID_USER : $invites->sendPasswordReset($user);

            Log::info('Portal password reset requested', ['affiliate_user_id' => $user?->id, 'status' => $status]);
        });

        return response()->json(['message' => 'If an active account uses this email, a reset link is on its way. It expires in 24 hours.']);
    }

    /**
     * Accept the emailed invite (AffiliateInviteService) or a later reset:
     * the affiliate sets their own password. Uses the `affiliate_users`
     * broker so an admin never handles a plaintext password (ADR-058
     * decision 2).
     */
    public function setPassword(AffiliateSetPasswordRequest $request, PortalEmailCheck $check): JsonResponse
    {
        $status = Password::broker('affiliate_users')->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (AffiliateUser $user, string $password) use ($check) {
                $isReset = $user->password !== null;
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();
                // ADR-058 2026-11-12 addendum, decision 5: a session opened with the old password ends.
                $user->tokens()->delete();
                // ADR-159 decision 8: a first password (an accepted invite) starts no wait.
                if ($isReset && $user->owner_type === AccountOwnerType::Reseller) {
                    $check->holdAfterReset($user);
                }
            }
        );

        if ($status !== Password::PasswordReset) {
            throw ValidationException::withMessages([
                'email' => [__($status)],
            ]);
        }

        return response()->json(['message' => 'Password set. You can now log in.']);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out'])->withCookie(PortalSignIn::forget($request->isSecure()));
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user->owner_type === AccountOwnerType::Clipper, 403, 'Forbidden: this endpoint is for portal accounts only.');

        return response()->json([
            'affiliate_user' => $user->only(['id', 'owner_type', 'owner_id', 'name', 'email', 'last_login_at']),
            'affiliate' => $user->affiliateOwner()?->only(['id', 'business_name', 'status']),
            'reseller' => $user->resellerOwner()?->only(['id', 'business_name', 'is_active']),
            // ADR-058 RES-4 / ADR-059 59c: non-null only when this token
            // was minted for an admin impersonation session (ability
            // `impersonate`) and that session is still open. Drives the
            // portal's persistent "Impersonating … — acting as …" banner.
            // ADR-072/PR-G decision 10: impersonation is not extended to
            // Reseller — this is always null for an owner_type=reseller
            // session (no AffiliateImpersonationSession row can exist
            // for one).
            'impersonation' => $this->impersonationContext($request),
        ]);
    }

    /**
     * @return array{session_id: int, admin_name: string|null, started_at: string|null}|null
     */
    private function impersonationContext(Request $request): ?array
    {
        $token = $request->user()->currentAccessToken();

        if ($token === null) {
            return null;
        }

        // Keyed on the session row, not the token's ability list — see
        // ImpersonationController::end() for why.
        $session = AffiliateImpersonationSession::query()
            ->with('admin:id,name')
            ->where('personal_access_token_id', $token->getKey())
            ->whereNull('ended_at')
            ->first();

        if ($session === null) {
            return null;
        }

        return [
            'session_id' => $session->id,
            'admin_name' => $session->admin?->name,
            'started_at' => $session->started_at?->toIso8601String(),
        ];
    }
}
