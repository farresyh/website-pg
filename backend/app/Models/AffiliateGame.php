<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAffiliate;
use App\Services\Region\Region;
use App\Services\Region\RegionalProduct;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-060 PR-6 (planning addendum decision 3): per-brand catalog
 * visibility. One row per (affiliate, game) the affiliate has an
 * explicit opinion on. No row = visible (default-on) — the storefront
 * catalog only excludes a game when a row exists with `is_visible = false`.
 *
 * Full join with an explicit `is_visible` rather than a sparse
 * disabled-list so a future `sort_order` / featured flag slots in
 * without a migration, and so an affiliate's choice survives a game
 * being globally deactivated then reactivated.
 */
class AffiliateGame extends Model
{
    /** ADR-057: tenant-scoped to the current affiliate under the affiliate guard. */
    use BelongsToAffiliate;

    protected $table = 'affiliate_game';

    protected $fillable = [
        'affiliate_id',
        'game_id',
        'is_visible',
    ];

    protected $casts = [
        'is_visible' => 'boolean',
    ];

    /**
     * The game ids a brand's storefront must not list or sell through its
     * ordinary game page: the ones the brand turned off (absent row =
     * visible), plus every joki game, which is never in any catalog
     * (ADR-126 decision 2; it is sold only through `/joki`). The one place
     * the storefront's catalog, checkout and Game ID Checker and the
     * affiliate portal's catalog and pricing read it (ADR-123 decision 9).
     * Abroad, login games join it (ADR-154 decision 4, 2026-12-16 PR 7
     * addendum, point 7); the region is always named, never assumed.
     *
     * @return list<int>
     */
    public static function hiddenGameIdsFor(int $affiliateId, Region $region): array
    {
        $hidden = static::withoutAffiliateScope()
            ->where('affiliate_id', $affiliateId)
            ->where('is_visible', false)
            ->pluck('game_id')
            ->merge(Game::query()->joki()->pluck('id'));

        if (! $region->sells(RegionalProduct::LoginTopUp)) {
            // ponytail: read in PHP, since a login game is derived from its JSON schema
            // (ADR-125 decision 5); the games table is small. A column if it ever is not.
            $hidden = $hidden->merge(Game::query()->whereNotNull('validation_rules')->get(['id', 'validation_rules'])
                ->filter(fn (Game $game) => $game->isLoginGame())->pluck('id'));
        }

        return $hidden->unique()->values()->all();
    }

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }
}
