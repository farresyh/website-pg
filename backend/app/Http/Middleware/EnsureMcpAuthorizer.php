<?php

namespace App\Http\Middleware;

use App\Models\AdminUser;
use App\Models\PlatformSettings;
use App\Services\Auth\AdminMfa;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-155 decisions 2, 3 and 14, on the OAuth authorize, approve and deny
 * routes. Signed out: off to the admin panel's own login, which comes back
 * here. Signed in: only an active super_admin with MFA on, while MCP is
 * switched on. Approving also takes a fresh TOTP code, checked here before
 * Passport issues anything.
 */
class EnsureMcpAuthorizer
{
    public function __construct(private readonly AdminMfa $mfa) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! PlatformSettings::current()->mcp_enabled) {
            return $this->refuse('MCP access is switched off in Admin → Settings.');
        }

        $admin = Auth::guard('web')->user();

        // ADR-121's 7-day login limit (EnsureAdminSessionFresh), as a redirect here, not JSON.
        if ($admin instanceof AdminUser && (int) $request->session()->get('authenticated_at', 0) < now()->timestamp - EnsureAdminSessionFresh::MAX_AGE_SECONDS) {
            Auth::guard('web')->logout();
            $admin = null;
        }

        if (! $admin instanceof AdminUser) {
            return $request->isMethod('GET')
                ? redirect()->away(self::loginUrl($request->fullUrl()))
                : $this->refuse('Your admin session has ended. Start the connection again.');
        }

        if (! $admin->is_active || $admin->role !== 'super_admin' || ! $admin->mfa_enabled) {
            return $this->refuse('Only a super admin with MFA switched on can connect an agent.');
        }

        if ($request->isMethod('POST') && ! $this->mfa->verify($admin, (string) $request->input('code', ''))) {
            return back()->withErrors(['code' => 'That code is not right. Enter the current code from your authenticator app.']);
        }

        return $next($request);
    }

    /** The admin panel's login, told to return to this authorize URL (it checks the address itself). */
    public static function loginUrl(string $returnTo): string
    {
        return rtrim((string) config('mcp.admin_url'), '/').'/login?next='.rawurlencode($returnTo);
    }

    private function refuse(string $message): Response
    {
        return response($message, 403)->header('Content-Type', 'text/plain; charset=utf-8');
    }
}
