<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\CatalogController;
use App\Http\Controllers\Controller;
use App\Http\Controllers\GameController;
use App\Http\Requests\Seo\UpdateGameContentRequest;
use App\Models\Game;
use App\Models\GameContent;
use App\Services\Seo\IndexNow;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * ADR-140 decisions 6–7 and the 2026-12-17 addendum: the one writer of a
 * game's content, one locale at a time. What reaches the storefront, and for
 * whom, is decided in `Game::publishedContentFor`.
 */
class GameContentController extends Controller
{
    private const FIELDS = ['summary', 'about', 'faq'];

    public function update(UpdateGameContentRequest $request, Game $game, string $locale): JsonResponse
    {
        $data = $request->validated();

        $content = GameContent::query()->firstOrNew(['game_id' => $game->id, 'locale' => $locale]);
        $content->fill([
            'summary' => $data['summary'] ?? null,
            'about' => $data['about'] ?? null,
            'faq' => array_values($data['faq'] ?? []) ?: null,
        ]);

        if ($data['published'] && ! $content->hasContent()) {
            throw ValidationException::withMessages(['published' => 'Add some content before publishing.']);
        }

        // An honest lastmod (ADR-140 decision 4), per locale: the date moves only
        // when this locale is published, or when its published content changes.
        if (! $data['published']) {
            $content->published_at = null;
        } elseif ($content->published_at === null || $content->isDirty(self::FIELDS)) {
            $content->published_at = now();
        }

        // What a crawler sees changes only when published_at moved or the set
        // was taken down (ADR-140 2026-12-17 addendum (2), decision 8).
        $visibleChange = $content->isDirty('published_at');
        $content->save();
        if ($visibleChange) {
            IndexNow::submit(['/order/'.$game->slug]);
        }

        // Same purge as GameSeoController::update: the catalog index (every brand
        // and region) and the storefront's Next cache show the summary.
        GameController::forgetIndexCache();
        CatalogController::forgetPackagesCache($game->id);

        return response()->json(GameSeoController::detail($game->fresh()));
    }
}
