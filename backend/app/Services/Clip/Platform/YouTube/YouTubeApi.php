<?php

namespace App\Services\Clip\Platform\YouTube;

use App\Services\Clip\ClipRefused;
use App\Services\Clip\Platform\ClipPlatformOAuth;
use App\Services\Clip\Platform\ClipPlatformUnavailable;
use App\Services\Clip\Platform\PlatformTokens;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * ADR-148 2026-12-23 addendum, Y2, Y3: the Google OAuth and YouTube Data API calls PekanClip
 * makes, and nothing else. One scope (`youtube.readonly`), on the same Google client as sign-in.
 *
 * Errors: a rejected token or a missing scope is YouTubeRefused; a timeout, a 5xx, our quota or
 * our project's own set-up is ClipPlatformUnavailable (try later, change nothing, M2).
 */
final class YouTubeApi implements ClipPlatformOAuth
{
    private const AUTHORIZE_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const OAUTH = 'https://oauth2.googleapis.com';

    private const API = 'https://www.googleapis.com/youtube/v3';

    /** @var list<string> */
    public const SCOPES = ['https://www.googleapis.com/auth/youtube.readonly'];

    /** `videos.list`'s limit. */
    public const QUERY_BATCH = 50;

    public function scopes(): array
    {
        return self::SCOPES;
    }

    /**
     * `offline` with `consent`: Google returns a refresh token on the first authorization only,
     * unless consent is asked again (a reconnect needs one too).
     */
    public function authorizeUrl(string $state): string
    {
        return self::AUTHORIZE_URL.'?'.http_build_query([
            'client_id' => config('services.youtube.client_id'),
            'redirect_uri' => config('services.youtube.redirect_uri'),
            'response_type' => 'code',
            'scope' => implode(' ', self::SCOPES),
            'access_type' => 'offline',
            'prompt' => 'consent select_account',
            'state' => $state,
        ]);
    }

    public function exchangeCode(string $code): PlatformTokens
    {
        $tokens = $this->token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => config('services.youtube.redirect_uri')]);

        return $tokens->refreshToken !== null ? $tokens : throw new ClipPlatformUnavailable('Google returned no refresh token.');
    }

    /** @throws ClipRefused no_channel when the Google account has no YouTube channel */
    public function account(PlatformTokens $tokens): array
    {
        $channel = $this->list('channels', ['part' => 'snippet', 'mine' => 'true'], $tokens->accessToken)[0] ?? throw self::noChannel();

        return [
            'external_id' => (string) $channel['id'],
            'display_name' => $channel['snippet']['title'] ?? null,
            'avatar_url' => $channel['snippet']['thumbnails']['default']['url'] ?? null,
        ];
    }

    /** Google returns no new refresh token: the stored one is kept (Y11). */
    public function refresh(string $refreshToken): PlatformTokens
    {
        return $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken]);
    }

    /** The access token lasts an hour and an expired one cannot be revoked, so the refresh token goes first. */
    public function revoke(string $accessToken, ?string $refreshToken = null): void
    {
        try {
            Http::asForm()->timeout(10)->post(self::OAUTH.'/revoke', ['token' => $refreshToken ?? $accessToken])->throw();
        } catch (\Throwable $e) {
            Log::warning('YouTube token revoke failed', ['error' => $e->getMessage()]);
        }
    }

    public function revokeEndsEveryGrant(): bool
    {
        return true;
    }

    /**
     * Up to 50 videos by ID, as the API returns them; an unknown or inaccessible ID is left out.
     *
     * @param  list<string>  $videoIds
     * @return list<array<string, mixed>>
     */
    public function videos(string $accessToken, array $videoIds): array
    {
        return $this->list('videos', ['part' => 'snippet,statistics,status,contentDetails,paidProductPlacementDetails', 'id' => implode(',', $videoIds), 'maxResults' => self::QUERY_BATCH], $accessToken);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return list<array<string, mixed>>
     */
    private function list(string $resource, array $query, string $accessToken): array
    {
        $response = $this->send(fn () => Http::withToken($accessToken)->timeout(15)->get(self::API."/{$resource}", $query));
        if ($response->successful()) {
            $items = $response->json('items');

            // `channels.list` may leave `items` out when there is nothing; for videos that is a broken answer (M2).
            return match (true) {
                is_array($items) => array_values($items),
                $resource === 'channels' => [],
                default => throw new ClipPlatformUnavailable('YouTube answered without items.'),
            };
        }

        $reason = (string) $response->json('error.errors.0.reason');
        throw match (true) {
            $reason === 'youtubeSignupRequired' => self::noChannel(),
            $response->status() === 401, $reason === 'insufficientPermissions' => new YouTubeRefused("YouTube refused ({$response->status()}): {$reason}"),
            // Quota, rate, a disabled API: ours to fix, never the clipper's to reconnect.
            default => new ClipPlatformUnavailable("YouTube answered {$response->status()}: {$reason}"),
        };
    }

    /** @param  array<string, mixed>  $grant */
    private function token(array $grant): PlatformTokens
    {
        $response = $this->send(fn () => Http::asForm()->timeout(15)->post(self::OAUTH.'/token', [
            'client_id' => config('services.youtube.client_id'),
            'client_secret' => config('services.youtube.client_secret'),
            ...$grant,
        ]));
        if ($response->clientError()) {
            $error = $response->json('error');

            // `invalid_grant` with a subtype (`invalid_rapt`) is a Workspace session policy, not a revocation.
            throw new YouTubeRefused('Google token error: '.(is_string($error) ? $error : $response->status()), accessGone: $error === 'invalid_grant' && $response->json('error_subtype') === null);
        }
        if (! is_string($response->json('access_token'))) {
            throw new ClipPlatformUnavailable('Google token response had no token.');
        }

        return new PlatformTokens(
            $response->json('access_token'),
            CarbonImmutable::now()->addSeconds((int) $response->json('expires_in')),
            $response->json('refresh_token'),
            null,
            array_values(array_filter(explode(' ', (string) $response->json('scope')))),
        );
    }

    private function send(callable $call): Response
    {
        try {
            /** @var Response $response */
            $response = $call();
        } catch (ConnectionException $e) {
            throw new ClipPlatformUnavailable('Google unreachable: '.$e->getMessage());
        }
        if ($response->status() === 429 || $response->serverError()) {
            throw new ClipPlatformUnavailable('Google answered '.$response->status());
        }

        return $response;
    }

    private static function noChannel(): ClipRefused
    {
        return new ClipRefused('no_channel', 'This Google account has no YouTube channel.');
    }
}
