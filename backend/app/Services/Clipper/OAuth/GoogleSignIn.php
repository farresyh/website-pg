<?php

namespace App\Services\Clipper\OAuth;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * ADR-148 decision 17, PR 7 (M6): "Sign in with Google" for clippers, basic scopes only
 * (`openid email profile`, no sensitive-scope review). Authorisation-code flow with PKCE.
 *
 * The ID token is received directly from Google's token endpoint over TLS, so its issuer is
 * trusted without a signature check (OpenID Connect Core 3.1.3.7); its audience, issuer and
 * expiry are still checked. A thin HTTP client: no Socialite (T16).
 */
final class GoogleSignIn
{
    private const AUTHORIZE_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const ISSUERS = ['https://accounts.google.com', 'accounts.google.com'];

    public function authorizeUrl(string $state, string $codeVerifier): string
    {
        return self::AUTHORIZE_URL.'?'.http_build_query([
            'client_id' => config('services.google_signin.client_id'),
            'redirect_uri' => config('services.google_signin.redirect_uri'),
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'code_challenge' => self::challenge($codeVerifier),
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ]);
    }

    /**
     * The Google account's email, only if Google says it is verified.
     *
     * @return array{email: string, name: ?string}|null
     *
     * @throws RuntimeException when Google cannot be asked or refuses the code
     */
    public function verifiedIdentity(string $code, string $codeVerifier): ?array
    {
        try {
            $response = Http::asForm()->timeout(15)->post(self::TOKEN_URL, [
                'code' => $code,
                'client_id' => config('services.google_signin.client_id'),
                'client_secret' => config('services.google_signin.client_secret'),
                'redirect_uri' => config('services.google_signin.redirect_uri'),
                'grant_type' => 'authorization_code',
                'code_verifier' => $codeVerifier,
            ]);
        } catch (ConnectionException $e) {
            throw new RuntimeException('Google unreachable: '.$e->getMessage());
        }
        if (! $response->successful() || ! is_string($response->json('id_token'))) {
            throw new RuntimeException('Google refused the code ('.$response->status().').');
        }

        $claims = self::claims($response->json('id_token'));
        $valid = $claims !== null
            && ($claims['aud'] ?? null) === config('services.google_signin.client_id')
            && in_array($claims['iss'] ?? null, self::ISSUERS, true)
            && (int) ($claims['exp'] ?? 0) > time()
            && ($claims['email_verified'] ?? false) === true
            && is_string($claims['email'] ?? null);

        return $valid ? ['email' => $claims['email'], 'name' => is_string($claims['name'] ?? null) ? $claims['name'] : null] : null;
    }

    public static function newVerifier(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    }

    private static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /** @return array<string, mixed>|null */
    private static function claims(string $jwt): ?array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }
        $json = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $claims = $json === false ? null : json_decode($json, true);

        return is_array($claims) ? $claims : null;
    }
}
