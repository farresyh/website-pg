<?php

namespace App\Services\Clip;

/**
 * ADR-148 decision 30: the campaign hashtag must be in the caption, as a whole tag and in any
 * case. `#PekanGame` matches "#pekangame!" but not "#PekanGameFans". The caption is read for
 * this check only and never stored (consent addendum C3).
 */
final class ClipHashtag
{
    public static function present(string $caption, string $hashtag): bool
    {
        $tag = ltrim(trim($hashtag), '#');
        if ($tag === '') {
            return false;
        }

        return preg_match('/(?<![\p{L}\p{N}_#])#'.preg_quote($tag, '/').'(?![\p{L}\p{N}_])/iu', $caption) === 1;
    }
}
