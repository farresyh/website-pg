<?php

namespace App\Http\Middleware;

use App\Models\AffiliateUser;
use App\Services\Auth\PortalEmailCheck;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-159 decisions 3, 5 and 8, on a portal route: `portal.code:once` (this
 * sign-in answered a code before) or `portal.code:each` (every change needs its
 * own). The portal reacts to the `code` field, never to the wording.
 */
class RequirePortalEmailCode
{
    public function __construct(private readonly PortalEmailCheck $check) {}

    public function handle(Request $request, Closure $next, string $mode): Response
    {
        $user = $request->user();
        $signIn = $user instanceof AffiliateUser ? $user->currentAccessToken() : null;

        if (! $signIn instanceof PersonalAccessToken) {
            abort(403);
        }

        if (($until = $this->check->heldUntil($user)) !== null) {
            return self::refuse('password_reset_hold', 'Your password was changed recently. For your safety, this opens again on '
                .$until->copy()->timezone('Asia/Kuala_Lumpur')->format('j M Y, g:i A').'. Contact us on WhatsApp if you need it sooner.');
        }

        if ($mode === 'once') {
            // One code, one use: the code that opened ordering must not also open a key change.
            $this->check->spend($signIn);

            return $this->check->answered($signIn) ? $next($request) : self::codeRequired();
        }

        if (! $this->check->spend($signIn)) {
            return self::codeRequired();
        }

        $response = $next($request);

        if (! $response->isSuccessful()) {
            $this->check->giveBack($signIn);
        }

        return $response;
    }

    private static function codeRequired(): JsonResponse
    {
        return self::refuse('email_code_required', 'Enter the code we email you to continue.');
    }

    private static function refuse(string $code, string $message): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], 403);
    }
}
