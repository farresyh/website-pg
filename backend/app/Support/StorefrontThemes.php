<?php

namespace App\Support;

/**
 * ADR-150: the storefront's theme list, read from `config/storefront-themes.json`,
 * which `scripts/sync-shared-files.mjs` generates from
 * `storefront/src/lib/theme-presets.ts` (CI's `theme-preset-drift` fails on a
 * stale copy). The colours live only in that TS file; the backend needs the
 * ids, each theme's mode and whether only an owned brand may pick it.
 */
final class StorefrontThemes
{
    public const DEFAULT = 'default';

    /** @var list<array{id: string, mode: string, owned_only: bool}>|null */
    private static ?array $themes = null;

    /** @return list<array{id: string, mode: string, owned_only: bool}> */
    public static function all(): array
    {
        return self::$themes ??= json_decode(
            (string) file_get_contents(config_path('storefront-themes.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }

    /** @return list<string> */
    public static function affiliateSelectable(): array
    {
        return array_values(array_map(
            fn (array $theme) => $theme['id'],
            array_filter(self::all(), fn (array $theme) => ! $theme['owned_only']),
        ));
    }

    public static function exists(string $id): bool
    {
        return in_array($id, array_column(self::all(), 'id'), true);
    }

    /**
     * Decision 10 (expand, then contract): the theme for the old
     * `theme_preset` + `theme_mode` pair. Removed with the old columns.
     */
    public static function fromLegacy(?string $preset, ?string $mode): string
    {
        if ($mode === 'dark' && self::exists("{$preset}-dark")) {
            return "{$preset}-dark";
        }

        return $preset !== null && self::exists($preset) ? $preset : self::DEFAULT;
    }

    /**
     * The old pair for a theme, written beside `theme` and sent to a reader
     * that predates it. Removed with the old columns.
     *
     * @return array{0: string, 1: string} [theme_preset, theme_mode]
     */
    public static function toLegacy(string $theme): array
    {
        $base = substr($theme, 0, -strlen('-dark'));

        return str_ends_with($theme, '-dark') && self::exists($base) ? [$base, 'dark'] : [$theme, 'light'];
    }

    /**
     * The theme fields a branding payload carries: `theme`, and the old pair
     * for a reader that predates it (decision 10).
     *
     * @return array{theme: string, theme_preset: string, theme_mode: string}
     */
    public static function payload(?string $theme): array
    {
        $theme ??= self::DEFAULT;
        [$preset, $mode] = self::toLegacy($theme);

        return ['theme' => $theme, 'theme_preset' => $preset, 'theme_mode' => $mode];
    }

    /** @return list<string> the old affiliate preset ids (light themes an Affiliate may pick) */
    public static function legacyAffiliatePresets(): array
    {
        return array_values(array_filter(self::affiliateSelectable(), fn (string $id) => ! str_ends_with($id, '-dark')));
    }
}
