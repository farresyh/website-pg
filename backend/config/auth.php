<?php

use App\Models\AdminUser;
use App\Models\AffiliateUser;
use App\Models\McpAdmin;

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Defaults
    |--------------------------------------------------------------------------
    |
    | This option defines the default authentication "guard" and password
    | reset "broker" for your application. You may change these values
    | as required, but they're a perfect start for most applications.
    |
    */

    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
        'passwords' => env('AUTH_PASSWORD_BROKER', 'admin_users'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Guards
    |--------------------------------------------------------------------------
    |
    | Next, you may define every authentication guard for your application.
    | Of course, a great default configuration has been defined for you
    | which utilizes session storage plus the Eloquent user provider.
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | Supported: "session"
    |
    */

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'admin_users',
        ],

        // ADR-058 (58a): the affiliate portal's own guard, fully separate
        // from the admin surface — its own user table, its own token
        // namespace. `auth:affiliate` resolves a Sanctum bearer token and
        // (Sanctum v4 `Guard::hasValidProvider`) rejects any token whose
        // tokenable is not an `affiliate_users` model, so an admin token
        // can never authenticate an affiliate route and vice versa. The
        // SetAffiliateContext middleware then activates ADR-057's tenant
        // scope from the authenticated user's `affiliate_id`.
        'affiliate' => [
            'driver' => 'sanctum',
            'provider' => 'affiliate_users',
        ],

        // ADR-155: the MCP server's OAuth access tokens (Passport), resolved to McpAdmin.
        'mcp' => [
            'driver' => 'passport',
            'provider' => 'mcp_admins',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | User Providers
    |--------------------------------------------------------------------------
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | If you have multiple user tables or models you may configure multiple
    | providers to represent the model / table. These providers may then
    | be assigned to any extra authentication guards you have defined.
    |
    | Supported: "database", "eloquent"
    |
    */

    'providers' => [
        'admin_users' => [
            'driver' => 'eloquent',
            'model' => env('AUTH_MODEL', AdminUser::class),
        ],

        // ADR-058 (58a).
        'affiliate_users' => [
            'driver' => 'eloquent',
            'model' => AffiliateUser::class,
        ],

        'mcp_admins' => [
            'driver' => 'eloquent',
            'model' => McpAdmin::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Resetting Passwords
    |--------------------------------------------------------------------------
    |
    | These configuration options specify the behavior of Laravel's password
    | reset functionality, including the table utilized for token storage
    | and the user provider that is invoked to actually retrieve users.
    |
    | The expiry time is the number of minutes that each reset token will be
    | considered valid. This security feature keeps tokens short-lived so
    | they have less time to be guessed. You may change this as needed.
    |
    | The throttle setting is the number of seconds a user must wait before
    | generating more password reset tokens. This prevents the user from
    | quickly generating a very large amount of password reset tokens.
    |
    */

    'passwords' => [
        'admin_users' => [
            'provider' => 'admin_users',
            'table' => env('AUTH_PASSWORD_RESET_TOKEN_TABLE', 'password_reset_tokens'),
            'expire' => 60,
            'throttle' => 60,
        ],

        // ADR-058 (58a): its own token table so a shared email address
        // between an admin_user and an affiliate_user can never collide on
        // the `password_reset_tokens` email-primary-key. `expire` is 24h
        // rather than 60min — this broker also backs the first-time
        // set-password invite (AffiliateInviteService), which is an
        // onboarding link, not a just-requested reset.
        'affiliate_users' => [
            'provider' => 'affiliate_users',
            'table' => 'affiliate_password_reset_tokens',
            'expire' => 60 * 24,
            'throttle' => 60,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Confirmation Timeout
    |--------------------------------------------------------------------------
    |
    | Here you may define the number of seconds before a password confirmation
    | window expires and users are asked to re-enter their password via the
    | confirmation screen. By default, the timeout lasts for three hours.
    |
    */

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

];
