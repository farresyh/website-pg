<?php

namespace App\Http\Controllers\Clipper;

use App\Http\Controllers\Controller;
use App\Http\Requests\Clipper\ClipperForgotPasswordRequest;
use App\Http\Requests\Clipper\ClipperGoogleExchangeRequest;
use App\Http\Requests\Clipper\ClipperGoogleStartRequest;
use App\Http\Requests\Clipper\ClipperLoginRequest;
use App\Http\Requests\Clipper\ClipperRegisterRequest;
use App\Http\Requests\Clipper\ClipperSetPasswordRequest;
use App\Http\Requests\Clipper\UpdateClipperProfileRequest;
use App\Models\AffiliateUser;
use App\Models\PlatformSettings;
use App\Services\Auth\AccountOwnerType;
use App\Services\Clipper\ClipperAccountService;
use App\Services\Clipper\ClipperRules;
use App\Services\Clipper\ClipperTerms;
use App\Services\Clipper\OAuth\ClipperOAuthService;
use App\Services\PlayerCheck\TurnstileVerifier;
use App\Support\AccountLoginThrottle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

use function Illuminate\Support\defer;

/**
 * ADR-148 PR 1 (2026-12-01 addendum S3): PekanClip's own auth endpoints. They accept only
 * clipper logins; the partner portal's endpoints refuse clippers. Same guard and token store as
 * the portal (decision 17), separate flows.
 */
class ClipperAuthController extends Controller
{
    private const SENT = 'Check your email for a link to set your password.';

    /** ADR-148 2026-12-07 addendum: a clipper stays signed in across tabs for 30 days, or until they sign out. */
    private const SESSION_DAYS = 30;

    public function __construct(
        private readonly ClipperAccountService $accounts,
        private readonly ClipperOAuthService $oauth,
    ) {}

    public function status(): JsonResponse
    {
        // F8, G3: every rule the site shows comes from here.
        $settings = PlatformSettings::current();

        // SEO/GEO addendum G3: `launched` drives indexing; `open` only whether sign-up is offered.
        return response()->json(['open' => $settings->clipper_signups_open, 'launched' => $settings->pekanClipLaunched(), 'terms_version' => ClipperTerms::VERSION, 'rules' => ClipperRules::current()]);
    }

    public function register(ClipperRegisterRequest $request, TurnstileVerifier $turnstile): JsonResponse
    {
        if (! PlatformSettings::current()->clipper_signups_open) {
            return response()->json(['message' => 'Sign-ups are not open right now.', 'reason' => 'signups_closed'], 403);
        }
        if (! $turnstile->isConfigured()) {
            return response()->json(['message' => 'Sign-up is not available right now.', 'reason' => 'verification_unavailable'], 503);
        }

        $data = $request->validated();
        if (! $turnstile->verify($data['turnstile_token'], $request->ip())) {
            return response()->json(['message' => 'Please complete the verification and try again.', 'reason' => 'turnstile_failed'], 422);
        }

        // ADR-148 PR 7 (M7): a Google sign-up is verified at once and signed in.
        if (filled($data['google_ticket'] ?? null)) {
            $email = $this->oauth->takeSignupEmail($data['google_ticket'], (string) $data['nonce']);
            if ($email === null) {
                return response()->json(['message' => 'Your Google sign-in expired. Please continue with Google again.', 'reason' => 'google_expired'], 422);
            }
            $user = $this->accounts->register($data, $request->ip(), $email);

            return $user === null
                ? response()->json(['message' => 'This email already has a PekanClip account. Sign in instead.', 'reason' => 'email_in_use'], 409)
                : response()->json(self::session($user), 201);
        }

        $this->accounts->register($data, $request->ip());

        return response()->json(['message' => self::SENT], 202);
    }

    /** ADR-148 PR 7 (M5, M6): where to send the browser for "Sign in with Google". */
    public function googleStart(ClipperGoogleStartRequest $request): JsonResponse
    {
        abort_if(blank(config('services.google_signin.client_id')), 503, 'Google sign-in is not available right now.');

        return response()->json(['url' => $this->oauth->startGoogle($request->validated('nonce'))]);
    }

    public function googleCallback(Request $request): RedirectResponse
    {
        return redirect()->away($this->oauth->googleCallback(
            self::param($request, 'code'), self::param($request, 'state'), self::param($request, 'error'),
        ));
    }

    /** The page trades the callback's one-time code for a session, or a Google sign-up ticket (M7). */
    public function googleExchange(ClipperGoogleExchangeRequest $request): JsonResponse
    {
        $result = $this->oauth->exchangeGoogle($request->validated('code'), $request->validated('nonce'));
        if ($result === null) {
            return response()->json(['message' => 'This sign-in link has expired. Please try again.', 'reason' => 'google_expired'], 422);
        }
        if (isset($result['signup'])) {
            return response()->json(['signup' => $result['signup']]);
        }

        return response()->json(self::session($result['user']));
    }

    public function setPassword(ClipperSetPasswordRequest $request): JsonResponse
    {
        $this->accounts->setPassword($request->validated('email'), $request->validated('token'), $request->validated('password'));

        return response()->json(['message' => 'Password set. You can now log in.']);
    }

    /** One generic answer; the mail goes out after the response, so timing tells nothing either. */
    public function forgotPassword(ClipperForgotPasswordRequest $request): JsonResponse
    {
        $email = $request->validated('email');

        defer(function () use ($email) {
            $status = $this->accounts->sendPasswordLink($email);
            Log::info('Clipper password link requested', ['status' => $status]);
        });

        return response()->json(['message' => 'If a PekanClip account uses this email, a link is on its way. It expires in 24 hours.']);
    }

    public function login(ClipperLoginRequest $request): JsonResponse
    {
        $email = Str::lower(trim($request->validated('email')));
        $throttle = new AccountLoginThrottle('clipper', $email);
        $throttle->ensureNotLocked();

        $user = AffiliateUser::query()->where('email', $email)->first();
        $clipper = $user?->clipperOwner();

        // A partner login, an unverified clipper (no password yet) and a wrong password all get
        // the same error.
        if ($clipper === null || $user->password === null || $clipper->email_verified_at === null
            || ! Hash::check($request->validated('password'), $user->password)) {
            $throttle->recordFailure();
            Log::warning('Clipper login failed: invalid credentials', ['ip' => $request->ip()]);

            throw ValidationException::withMessages(['email' => ['The provided credentials are incorrect.']]);
        }

        if (! $clipper->isActive() || ! $user->is_active) {
            Log::warning('Clipper login failed: suspended', ['clipper_id' => $clipper->id, 'ip' => $request->ip()]);

            throw ValidationException::withMessages(['email' => ['This account is suspended.']]);
        }

        $throttle->clear();

        return response()->json(self::session($user));
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['clipper' => self::profile($request->user())]);
    }

    /** G4. */
    public function updateProfile(UpdateClipperProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        $this->accounts->updateProfile($user->clipperOwner(), $request->validated());

        return response()->json(['clipper' => self::profile($user->refresh())]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out']);
    }

    /** A new clipper session: the bearer token and the profile. @return array{token: string, clipper: array<string, mixed>} */
    private static function session(AffiliateUser $user): array
    {
        $user->forceFill(['last_login_at' => now()])->save();

        return ['token' => $user->createToken('clipper', ['*'], now()->addDays(self::SESSION_DAYS))->plainTextToken, 'clipper' => self::profile($user)];
    }

    private static function param(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @return array<string, mixed> */
    private static function profile(AffiliateUser $user): array
    {
        $clipper = $user->clipperOwner();
        abort_if($user->owner_type !== AccountOwnerType::Clipper || $clipper === null, 403);

        return [
            'id' => $clipper->id,
            'display_name' => $clipper->display_name,
            'email' => $user->email,
            'country' => $clipper->country,
            'language' => $clipper->language,
            'status' => $clipper->status->value,
            // G4, F10. ADR-116 2026-12-13 addendum: international (+MSISDN), so the profile
            // re-saves it the same whichever country its selector shows.
            'phone' => '+'.$clipper->phone_normalized,
            'date_of_birth' => $clipper->date_of_birth?->format('Y-m-d'),
            'joined_at' => $clipper->created_at?->toISOString(),
            'sign_in_method' => $user->password === null ? 'google' : 'password',
        ];
    }
}
