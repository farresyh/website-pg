<?php

use App\Http\Controllers\Mcp\McpAuthorizationController;
use App\Http\Middleware\EnsureMcpAuthorizer;
use App\Http\Middleware\EnsureMcpCaller;
use App\Mcp\Servers\AdminServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController;
use Laravel\Passport\Http\Controllers\DenyAuthorizationController;

/*
 * ADR-155: the admin MCP server and the OAuth it signs in with. Passport's
 * own routes are off (AdminMcpServiceProvider); these are the only ones,
 * under Passport's route names, which laravel/mcp's metadata points at.
 */

Route::middleware('throttle:mcp-oauth')->group(function () {
    Mcp::oauthRoutes();

    Route::post('/oauth/token', [AccessTokenController::class, 'issueToken'])->name('passport.token');

    Route::middleware(['web', EnsureMcpAuthorizer::class])->group(function () {
        Route::get('/oauth/authorize', [McpAuthorizationController::class, 'authorize'])->name('passport.authorizations.authorize');
        Route::post('/oauth/authorize', [ApproveAuthorizationController::class, 'approve'])->name('passport.authorizations.approve');
        Route::delete('/oauth/authorize', [DenyAuthorizationController::class, 'deny'])->name('passport.authorizations.deny');
    });
});

Mcp::web('/mcp', AdminServer::class)
    ->middleware(['auth:mcp', EnsureMcpCaller::class, 'throttle:120,1']);
