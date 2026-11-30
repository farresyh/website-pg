<?php

namespace App\Rules;

use App\Models\Affiliate;
use App\Support\BrandIdentity;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * ADR-140 2026-11-22 addendum (2): text that renders on every brand (FAQ, the
 * central SEO settings and templates, per-game copy, shared CS knowledge,
 * platform-wide storefront facts) never names the primary brand. Another
 * brand's page would otherwise name it to Google and AI search. `{store_name}`
 * renders each brand's own name instead.
 *
 * Any form counts, an email or a link included: "PekanGame", "Pekan Game",
 * "pekangame.com". The legal pages are the one shared text allowed to name the
 * operator, so they do not use this rule. The name is read from the primary's
 * branding, so a rename needs no code change.
 */
class SharedBrandText implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        if (self::names($value)) {
            $fail('This text shows on every brand, so it cannot name '.self::primaryName().'. Write {store_name} instead.');
        }
    }

    /** Whether the text names the primary brand in any form. */
    public static function names(string $text): bool
    {
        $pattern = self::pattern();

        return $pattern !== null && preg_match($pattern, $text) === 1;
    }

    /** "PekanGame" → /pekan\s*game/i, so the spaced and joined forms both match. Null when there is no primary. */
    private static function pattern(): ?string
    {
        $name = self::primaryName();
        if ($name === null) {
            return null;
        }

        $words = preg_split('/(?<=[a-z0-9])(?=[A-Z])|\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return '/'.implode('\s*', array_map(fn (string $word) => preg_quote($word, '/'), $words)).'/i';
    }

    private static function primaryName(): ?string
    {
        $primaryId = Affiliate::query()->where('is_primary', true)->value('id');

        return $primaryId === null ? null : BrandIdentity::of($primaryId)->name;
    }
}
