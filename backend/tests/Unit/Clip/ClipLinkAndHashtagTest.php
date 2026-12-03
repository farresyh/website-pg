<?php

namespace Tests\Unit\Clip;

use App\Services\Clip\ClipHashtag;
use App\Services\Clip\ClipVideoLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** ADR-148 F5 and decision 30: link parsing, TikTok posting time from the ID, the hashtag rule. */
class ClipLinkAndHashtagTest extends TestCase
{
    /** @return array<string, array{string, ?string, ?string, ?string}> */
    public static function links(): array
    {
        return [
            'tiktok web' => ['https://www.tiktok.com/@pekan.game/video/7710230841766497542?is_from_webapp=1', 'tiktok', '7710230841766497542', 'https://www.tiktok.com/@pekan.game/video/7710230841766497542'],
            'tiktok mobile host' => ['https://m.tiktok.com/@aina/video/7710230841766497542/', 'tiktok', '7710230841766497542', 'https://www.tiktok.com/@aina/video/7710230841766497542'],
            'tiktok photo post' => ['https://www.tiktok.com/@aina/photo/7710230841766497542', null, null, null],
            'shorts' => ['https://youtube.com/shorts/dQw4w9WgXcQ?si=x', 'youtube', 'dQw4w9WgXcQ', 'https://www.youtube.com/shorts/dQw4w9WgXcQ'],
            'youtu.be' => ['https://youtu.be/dQw4w9WgXcQ', 'youtube', 'dQw4w9WgXcQ', 'https://www.youtube.com/shorts/dQw4w9WgXcQ'],
            'watch' => ['https://m.youtube.com/watch?v=dQw4w9WgXcQ&t=3', 'youtube', 'dQw4w9WgXcQ', 'https://www.youtube.com/shorts/dQw4w9WgXcQ'],
            'bad youtube id' => ['https://youtube.com/shorts/short', null, null, null],
            'lookalike host' => ['https://tiktok.com.evil.test/@a/video/7710230841766497542', null, null, null],
            'no scheme' => ['javascript:alert(1)', null, null, null],
        ];
    }

    #[DataProvider('links')]
    public function test_links_parse_to_a_platform_and_video(string $url, ?string $platform, ?string $id, ?string $canonical): void
    {
        $link = ClipVideoLink::parse($url);

        $this->assertSame($platform, $link?->platform);
        $this->assertSame($id, $link?->videoId);
        $this->assertSame($canonical, $link?->url);
    }

    public function test_a_tiktok_id_carries_its_posting_time(): void
    {
        // @pekangame's video posted 2026-11-20 12:33 UTC (TikTok Studio).
        $this->assertSame('2026-11-20 12:33:29', ClipVideoLink::tiktokPostedAt('7710230841766497542')->format('Y-m-d H:i:s'));
    }

    /** @return array<string, array{string, bool}> */
    public static function captions(): array
    {
        return [
            'exact' => ['Best play #PekanGame', true],
            'any case' => ['#pekangame best play', true],
            'punctuation after' => ['go #PEKANGAME!', true],
            'longer tag' => ['#PekanGameFans only', false],
            'inside a word' => ['abc#PekanGame', false],
            'double hash' => ['##PekanGame', false],
            'missing' => ['no tags here', false],
        ];
    }

    #[DataProvider('captions')]
    public function test_the_hashtag_must_be_a_whole_tag(string $caption, bool $present): void
    {
        $this->assertSame($present, ClipHashtag::present($caption, '#PekanGame'));
    }

    public function test_every_required_hashtag_must_be_there(): void
    {
        $tags = ['#PekanGame', '#MLBB'];

        $this->assertTrue(ClipHashtag::allPresent('savage! #mlbb #PEKANGAME', $tags));
        $this->assertFalse(ClipHashtag::allPresent('savage! #PekanGame', $tags));
        $this->assertSame(['#MLBB'], ClipHashtag::missing('savage! #PekanGame #MLBBFans', $tags));
        $this->assertFalse(ClipHashtag::allPresent('anything #PekanGame', []));
    }
}
