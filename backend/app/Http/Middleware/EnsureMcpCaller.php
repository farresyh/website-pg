<?php

namespace App\Http\Middleware;

use App\Models\McpAdmin;
use App\Models\PlatformSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-155 decisions 3, 4 and 14, on every MCP call after `auth:mcp`: the
 * token's admin must still be an active super_admin with MFA on, and MCP
 * must be switched on.
 */
class EnsureMcpCaller
{
    public function handle(Request $request, Closure $next): Response
    {
        $admin = $request->user('mcp');

        if (! PlatformSettings::current()->mcp_enabled || ! $admin instanceof McpAdmin || ! $admin->mayUseMcp()) {
            return response()->json(['error' => 'access_denied', 'error_description' => 'MCP access is not allowed for this account.'], 403);
        }

        return $next($request);
    }
}
