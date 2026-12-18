<?php

namespace App\Providers;

use App\Http\Controllers\Mcp\McpAuthorizationController;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

/**
 * ADR-155: the admin MCP server's OAuth (Passport). Passport's own routes are
 * off; routes/ai.php registers the few it needs behind the super_admin gate.
 */
class AdminMcpServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Passport::ignoreRoutes();

        // Passport binds the admin's session guard for its own controller only.
        $this->app->when(McpAuthorizationController::class)->needs(StatefulGuard::class)->give(fn () => Auth::guard('web'));
    }

    public function boot(): void
    {
        // Decision 5: an hour per access token, renewed by the client; 30 days to the next Allow.
        Passport::tokensExpireIn(now()->addHour());
        Passport::refreshTokensExpireIn(now()->addDays(30));
        Passport::authorizationView('mcp.authorize');

        // Decision 6: open client registration, rate-limited.
        RateLimiter::for('mcp-oauth', fn (Request $request) => Limit::perMinute(20)->by('mcp-oauth|'.$request->ip()));
    }
}
