<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-140 decision 6 and its 2026-12-17 addendum: a game's own page content in
 * one locale (`Region::locale()`). Plain text, all optional; the status is
 * derived (empty, draft, published), never stored. Written only by
 * `Admin\GameContentController`; read for the storefront only through
 * `Game::publishedContentFor()`.
 */
class GameContent extends Model
{
    protected $fillable = ['game_id', 'locale', 'summary', 'about', 'faq', 'published_at'];

    protected function casts(): array
    {
        return [
            'faq' => 'array',
            'published_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Game, $this> */
    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    /** Any of the three fields has something in it. */
    public function hasContent(): bool
    {
        return filled($this->summary) || filled($this->about) || ! empty($this->faq);
    }

    /** ADR-140 decision 6: derived, never stored. A missing row is `empty` (`Game::contentStatus()`). */
    public function status(): string
    {
        if ($this->published_at !== null) {
            return 'published';
        }

        return $this->hasContent() ? 'draft' : 'empty';
    }
}
