<?php

namespace App\Services\Clip\Platform\TikTok;

use App\Services\Clip\Platform\ClipPlatformOAuth;
use App\Services\Clip\Platform\ClipPlatformUnavailable;
use App\Services\Clip\Platform\PlatformTokens;
use App\Services\Clip\Platform\VideoStats;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * ADR-148 PR 7: the TikTok Login Kit and Display API calls PekanClip makes, and nothing else.
 * Consent addendum C2/C3: scopes `user.info.basic` + `video.list`; from videos only `view_count`,
 * the caption (`video_description`) and, since TikTok's 2026-12-06 grant, `like_count` and
 * `comment_count` in the same call (risk signals only); from the user only `open_id`,
 * `display_name`, `avatar_url`.
 *
 * Errors: TikTok answering with a refusal (a 4xx, or an `error` it names) is TikTokRefused; a
 * timeout, a 5xx or a 429 is ClipPlatformUnavailable (try later, change nothing).
 */
final class TikTokApi implements ClipPlatformOAuth
{
    public const AUTHORIZE_URL = 'https://www.tiktok.com/v2/auth/authorize/';

    private const API = 'https://open.tiktokapis.com/v2';

    /** @var list<string> */
    public const SCOPES = ['user.info.basic', 'video.list'];

    /**
     * The OAuth error for a refresh token that is "invalid, expired, revoked, ... or was issued to
     * another client" (TikTok's OAuth error page, read 2026-12-23). `invalid_client` (our own key)
     * is not it. The last clause is why ClipPlatformAccessCheck has a fuse.
     */
    private const GRANT_GONE = 'invalid_grant';

    /** TikTok's `/v2/video/query/` limit. */
    public const QUERY_BATCH = 20;

    public function scopes(): array
    {
        return self::SCOPES;
    }

    public function authorizeUrl(string $state): string
    {
        return self::AUTHORIZE_URL.'?'.http_build_query([
            'client_key' => config('services.tiktok.client_key'),
            'scope' => implode(',', self::SCOPES),
            'response_type' => 'code',
            'redirect_uri' => config('services.tiktok.redirect_uri'),
            'state' => $state,
        ]);
    }

    /** The token answer carries the account's `open_id`, kept as the tokens' account ID. */
    public function exchangeCode(string $code): PlatformTokens
    {
        $body = $this->token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => config('services.tiktok.redirect_uri')]);

        return self::tokens($body, (string) $body['open_id']);
    }

    public function account(PlatformTokens $tokens): array
    {
        return ['external_id' => (string) $tokens->accountId, ...$this->userInfo($tokens->accessToken)];
    }

    /** M3: TikTok returns a different refresh token every time; the caller must store it at once. */
    public function refresh(string $refreshToken): PlatformTokens
    {
        return self::tokens($this->token(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken]));
    }

    /** Best-effort (M8): a failure is logged, the local data is deleted regardless. */
    public function revoke(string $accessToken, ?string $refreshToken = null): void
    {
        try {
            Http::asForm()->timeout(10)->post(self::API.'/oauth/revoke/', [
                'client_key' => config('services.tiktok.client_key'),
                'client_secret' => config('services.tiktok.client_secret'),
                'token' => $accessToken,
            ])->throw();
        } catch (\Throwable $e) {
            Log::warning('TikTok token revoke failed', ['error' => $e->getMessage()]);
        }
    }

    public function revokeEndsEveryGrant(): bool
    {
        return false;
    }

    /** @return array{display_name: ?string, avatar_url: ?string} */
    public function userInfo(string $accessToken): array
    {
        $user = $this->api(fn () => Http::withToken($accessToken)->timeout(15)
            ->get(self::API.'/user/info/', ['fields' => 'open_id,display_name,avatar_url']))['data']['user'] ?? [];

        return ['display_name' => $user['display_name'] ?? null, 'avatar_url' => $user['avatar_url'] ?? null];
    }

    /**
     * Up to 20 of the token owner's public videos among `$videoIds`, keyed by ID. A video not
     * returned is not the owner's, not public, or gone.
     *
     * @param  list<string>  $videoIds
     * @return array<string, VideoStats>
     */
    public function queryVideos(string $accessToken, array $videoIds): array
    {
        $videos = $this->api(fn () => Http::withToken($accessToken)->timeout(15)->asJson()
            ->withQueryParameters(['fields' => 'id,view_count,like_count,comment_count,video_description'])
            ->post(self::API.'/video/query/', ['filters' => ['video_ids' => array_values($videoIds)]]))['data']['videos'] ?? [];

        $out = [];
        foreach ($videos as $video) {
            if (isset($video['id'])) {
                $out[(string) $video['id']] = new VideoStats(
                    (int) ($video['view_count'] ?? 0),
                    (string) ($video['video_description'] ?? ''),
                    isset($video['like_count']) ? (int) $video['like_count'] : null,
                    isset($video['comment_count']) ? (int) $video['comment_count'] : null,
                );
            }
        }

        return $out;
    }

    /** @param  array<string, string>  $grant */
    private function token(array $grant): array
    {
        $body = $this->send(fn () => Http::asForm()->timeout(15)->post(self::API.'/oauth/token/', [
            'client_key' => config('services.tiktok.client_key'),
            'client_secret' => config('services.tiktok.client_secret'),
            ...$grant,
        ]));
        if (isset($body['error']) && $body['error'] !== '') {
            throw new TikTokRefused('TikTok token error: '.$body['error'], accessGone: $body['error'] === self::GRANT_GONE);
        }
        if (! isset($body['access_token'], $body['refresh_token'])) {
            throw new ClipPlatformUnavailable('TikTok token response had no tokens.');
        }

        return $body;
    }

    /** A Display API call: success only when TikTok says `ok` (M2: anything else never reads as "no videos"). */
    private function api(callable $call): array
    {
        $body = $this->send($call);
        $code = $body['error']['code'] ?? null;
        if ($code !== 'ok') {
            throw new ClipPlatformUnavailable('TikTok API error: '.($code ?? 'no error code'));
        }

        return $body;
    }

    private function send(callable $call): array
    {
        try {
            /** @var Response $response */
            $response = $call();
        } catch (ConnectionException $e) {
            throw new ClipPlatformUnavailable('TikTok unreachable: '.$e->getMessage());
        }

        if ($response->status() === 429 || $response->serverError()) {
            throw new ClipPlatformUnavailable('TikTok answered '.$response->status());
        }
        if ($response->clientError()) {
            $error = $response->json('error');

            throw new TikTokRefused('TikTok refused ('.$response->status().'): '.($response->json('error.code') ?? $error ?? ''), accessGone: $error === self::GRANT_GONE);
        }

        return (array) $response->json();
    }

    private static function tokens(array $body, ?string $openId = null): PlatformTokens
    {
        $now = CarbonImmutable::now();

        return new PlatformTokens(
            (string) $body['access_token'],
            $now->addSeconds((int) ($body['expires_in'] ?? 0)),
            (string) $body['refresh_token'],
            $now->addSeconds((int) ($body['refresh_expires_in'] ?? 0)),
            array_values(array_filter(array_map('trim', explode(',', (string) ($body['scope'] ?? ''))))),
            $openId,
        );
    }
}
