<?php

namespace App\Http\Controllers\Mcp;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Passport\Client;
use Laravel\Passport\Http\Controllers\AuthorizationController;

/**
 * ADR-155 decision 3: the Allow page shows every time, so every connection
 * takes a fresh TOTP code. Passport would otherwise approve a client the
 * admin allowed before without asking.
 */
class McpAuthorizationController extends AuthorizationController
{
    protected function hasGrantedScopes(Authenticatable $user, Client $client, array $scopes): bool
    {
        return false;
    }
}
