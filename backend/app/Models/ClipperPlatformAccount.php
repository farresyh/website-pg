<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-148 decisions 20, 22, 23: a TikTok or YouTube account a clipper connected. Written only
 * by ClipperPlatformAccountService. `account_hmac` (S7) outlives the platform data, which is
 * deleted at disconnect (2026-11-26 decision 5).
 */
class ClipperPlatformAccount extends Model
{
    protected $guarded = ['*'];

    protected $hidden = ['external_id', 'account_hmac'];

    protected function casts(): array
    {
        return [
            'clipper_id' => 'integer',
            'external_id' => 'encrypted',
            'connected_at' => 'datetime',
            'disconnected_at' => 'datetime',
        ];
    }

    public function clipper(): BelongsTo
    {
        return $this->belongsTo(Clipper::class);
    }

    /** @param  Builder<self>  $query */
    public function scopeConnected(Builder $query): void
    {
        $query->whereNull('disconnected_at');
    }
}
