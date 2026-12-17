<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\CatalogController;
use App\Http\Controllers\Controller;
use App\Http\Controllers\GameController;
use App\Http\Requests\Seo\UpdateGameSeoRequest;
use App\Models\Game;
use App\Services\Region\Region;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * ADR-029 decision 11: per-game SEO's own list+edit screen — data stays
 * on Game (decision 1), only the editing surface moved out of
 * EditGameModal into here, mirroring the codebase's existing list-page-
 * plus-edit pattern (/admin/vouchers, /admin/withdrawals).
 */
class GameSeoController extends Controller
{
    /** The old content columns stay on `games` until the contract release; no reader sends them. */
    private const DROPPED_CONTENT_COLUMNS = ['content_summary', 'content_about', 'content_faq', 'content_published_at'];

    /**
     * `filter` — `{locale}:{status}` (ADR-140 decision 8 and its 2026-12-17
     * addendum), e.g. `en:empty`; omit for all. The per-game SEO fields are
     * exceptions and no longer count.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Game::query()
            ->select(['id', 'name', 'slug', 'is_active', 'seo_title', 'seo_description', 'seo_og_image', 'no_index'])
            ->with('contents:id,game_id,locale,summary,about,faq,published_at');

        if ($search = $request->query('search')) {
            $query->where('name', 'like', "%{$search}%");
        }

        // The list carries each locale's status, never the bodies.
        $games = $query->orderBy('name')->get()->map(fn (Game $game) => array_merge(
            Arr::except($game->toArray(), ['contents']),
            ['content_status' => self::statuses($game)],
        ));

        [$locale, $status] = array_pad(explode(':', (string) $request->query('filter'), 2), 2, null);
        if (in_array($locale, Region::locales(), true) && in_array($status, ['empty', 'draft', 'published'], true)) {
            $games = $games->filter(fn (array $game) => $game['content_status'][$locale] === $status)->values();
        }

        return response()->json($games);
    }

    public function show(Game $game): JsonResponse
    {
        return response()->json(self::detail($game));
    }

    public function update(UpdateGameSeoRequest $request, Game $game): JsonResponse
    {
        $game->update($request->validated());
        GameController::forgetIndexCache();
        CatalogController::forgetPackagesCache($game->id);

        return response()->json(self::detail($game));
    }

    /**
     * The edit screen's payload: the game's SEO fields and one entry per locale,
     * named with the regions that show it, so the admin's tabs follow
     * `Region::locale()` instead of keeping a second list.
     *
     * @return array<string, mixed>
     */
    public static function detail(Game $game): array
    {
        $game->loadMissing('contents');

        return array_merge(Arr::except($game->toArray(), [...self::DROPPED_CONTENT_COLUMNS, 'contents']), [
            'contents' => array_map(function (string $locale) use ($game) {
                $content = $game->contentIn($locale);

                return [
                    'locale' => $locale,
                    'regions' => array_map(fn (Region $region) => $region->label(), Region::forLocale($locale)),
                    'summary' => $content?->summary,
                    'about' => $content?->about,
                    'faq' => $content?->faq,
                    'published_at' => $content?->published_at?->toISOString(),
                    'status' => $content?->status() ?? 'empty',
                ];
            }, Region::locales()),
        ]);
    }

    /** @return array<string, string> each locale's status, keyed by locale. */
    public static function statuses(Game $game): array
    {
        return array_combine(Region::locales(), array_map(fn (string $locale) => $game->contentStatus($locale), Region::locales()));
    }
}
