<?php

namespace App\Http\Controllers\Clipper;

use App\Http\Controllers\Controller;
use App\Http\Requests\Clipper\ClipperForgotPasswordRequest;
use App\Http\Requests\Clipper\ClipperLoginRequest;
use App\Http\Requests\Clipper\ClipperRegisterRequest;
use App\Http\Requests\Clipper\ClipperSetPasswordRequest;
use App\Models\AffiliateUser;
use App\Models\PlatformSettings;
use App\Services\Auth\AccountOwnerType;
use App\Services\Clipper\ClipperAccountService;
use App\Services\Clipper\ClipperTerms;
use App\Services\PlayerCheck\TurnstileVerifier;
use App\Support\AccountLoginThrottle;
use Illuminate\Http\JsonResponse;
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

    public function __construct(private readonly ClipperAccountService $accounts) {}

    public function status(): JsonResponse
    {
        return response()->json(['open' => PlatformSettings::current()->clipper_signups_open, 'terms_version' => ClipperTerms::VERSION]);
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

        $this->accounts->register($data, $request->ip());

        return response()->json(['message' => self::SENT], 202);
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
        $user->forceFill(['last_login_at' => now()])->save();

        return response()->json([
            'token' => $user->createToken('clipper')->plainTextToken,
            'clipper' => self::profile($user),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['clipper' => self::profile($request->user())]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out']);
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
        ];
    }
}
