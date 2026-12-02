<?php

namespace App\Services\Clip;

use App\Services\Clip\Platform\ClipPlatformUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * ADR-148 F5: a pasted TikTok or YouTube Shorts link, reduced to its platform and video ID.
 *
 * TikTok's share button gives a short link (vm./vt.tiktok.com, tiktok.com/t/…); it is resolved
 * by following TikTok's own redirect, reading only the Location header (no page content).
 */
final class ClipVideoLink
{
    private const TIKTOK_HOSTS = ['tiktok.com', 'www.tiktok.com', 'm.tiktok.com'];

    private const TIKTOK_SHORT_HOSTS = ['vm.tiktok.com', 'vt.tiktok.com'];

    private const YOUTUBE_HOSTS = ['youtube.com', 'www.youtube.com', 'm.youtube.com'];

    private function __construct(
        public readonly string $platform,
        public readonly string $videoId,
        public readonly string $url,
    ) {}

    /**
     * @throws ClipRefused not_a_link
     * @throws ClipPlatformUnavailable when a short link cannot be resolved
     */
    public static function resolve(string $input): self
    {
        $url = trim($input);
        for ($hop = 0; $hop < 3 && self::isTikTokShort($url); $hop++) {
            $url = self::follow($url);
        }

        return self::parse($url) ?? throw new ClipRefused('not_a_link', 'Paste the link of a TikTok video or a YouTube Short.');
    }

    /** Pure parsing of a full link; null when it is not a TikTok video or a YouTube Short. */
    public static function parse(string $url): ?self
    {
        $parts = parse_url(trim($url));
        $host = strtolower($parts['host'] ?? '');
        $path = $parts['path'] ?? '';
        if (! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }

        if (in_array($host, self::TIKTOK_HOSTS, true) && preg_match('#^/@([A-Za-z0-9._]{1,64})/video/(\d{15,25})/?$#', $path, $m)) {
            return new self('tiktok', $m[2], "https://www.tiktok.com/@{$m[1]}/video/{$m[2]}");
        }

        $youtubeId = match (true) {
            $host === 'youtu.be' => self::youtubeId(ltrim($path, '/')),
            in_array($host, self::YOUTUBE_HOSTS, true) && preg_match('#^/shorts/([^/]+)/?$#', $path, $m) === 1 => self::youtubeId($m[1]),
            in_array($host, self::YOUTUBE_HOSTS, true) && $path === '/watch' => self::youtubeId(self::query($parts['query'] ?? '', 'v')),
            default => null,
        };

        return $youtubeId === null ? null : new self('youtube', $youtubeId, "https://www.youtube.com/shorts/{$youtubeId}");
    }

    /**
     * A TikTok video ID carries its posting time in its top 32 bits (seconds since the epoch),
     * so the "posted after the campaign opened" check needs no field beyond what the consent
     * allows (C3). Checked against @pekangame's own videos, 2026-12-02.
     */
    public static function tiktokPostedAt(string $videoId): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestampUTC(((int) $videoId) >> 32);
    }

    private static function isTikTokShort(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');

        return in_array($host, self::TIKTOK_SHORT_HOSTS, true)
            || (in_array($host, self::TIKTOK_HOSTS, true) && str_starts_with($parts['path'] ?? '', '/t/'));
    }

    private static function follow(string $url): string
    {
        try {
            $response = Http::timeout(5)->withOptions(['allow_redirects' => false])->head($url);
        } catch (ConnectionException) {
            throw new ClipPlatformUnavailable('TikTok did not answer the short link.');
        }

        $location = $response->header('Location');
        if (! $response->redirect() || $location === '') {
            throw new ClipRefused('not_a_link', 'Paste the link of a TikTok video or a YouTube Short.');
        }

        return $location;
    }

    private static function youtubeId(?string $candidate): ?string
    {
        return $candidate !== null && preg_match('/^[A-Za-z0-9_-]{11}$/', $candidate) === 1 ? $candidate : null;
    }

    private static function query(string $query, string $key): ?string
    {
        parse_str($query, $values);

        return is_string($values[$key] ?? null) ? $values[$key] : null;
    }
}
