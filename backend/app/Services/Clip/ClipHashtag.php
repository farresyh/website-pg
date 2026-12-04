<?php

namespace App\Services\Clip;

/**
 * ADR-148 decision 30, PR 8 addendum G5: every required campaign hashtag must be in the caption,
 * each as a whole tag and in any case. `#PekanGame` matches "#pekangame!" but not
 * "#PekanGameFans". The caption is read for this check only and never stored (consent addendum C3).
 */
final class ClipHashtag
{
    /**
     * @param  list<string>  $tags
     * @return list<string> the required tags the caption lacks; empty when all are there
     */
    public static function missing(string $caption, array $tags): array
    {
        return array_values(array_filter($tags, fn (string $tag) => ! self::present($caption, $tag)));
    }

    /** @param  list<string>  $tags */
    public static function allPresent(string $caption, array $tags): bool
    {
        return $tags !== [] && self::missing($caption, $tags) === [];
    }

    public static function present(string $caption, string $hashtag): bool
    {
        $tag = ltrim(trim($hashtag), '#');
        if ($tag === '') {
            return false;
        }

        return preg_match('/(?<![\p{L}\p{N}_#])#'.preg_quote($tag, '/').'(?![\p{L}\p{N}_])/iu', $caption) === 1;
    }
}
