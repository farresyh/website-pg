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

    /** The theme field a branding payload carries. @return array{theme: string} */
    public static function payload(?string $theme): array
    {
        return ['theme' => $theme ?? self::DEFAULT];
    }
}
