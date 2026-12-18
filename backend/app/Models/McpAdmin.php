<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * ADR-155: an admin as the MCP server sees one, on `admin_users`. Its own
 * model because AdminUser carries Sanctum's HasApiTokens, whose methods and
 * `$accessToken` clash with Passport's. Read-only by intent: nothing writes
 * through it.
 */
class McpAdmin extends Authenticatable implements OAuthenticatable
{
    use HasApiTokens;

    protected $table = 'admin_users';

    protected $hidden = ['password', 'remember_token', 'mfa_secret', 'mfa_recovery_codes', 'mfa_last_timestep'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'mfa_enabled' => 'boolean'];
    }

    /** Decisions 3 and 4: only an active super_admin with MFA on holds MCP access, checked on every call. */
    public function mayUseMcp(): bool
    {
        return $this->is_active && $this->mfa_enabled && $this->role === 'super_admin';
    }
}
