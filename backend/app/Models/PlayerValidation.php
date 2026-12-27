<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlayerValidation extends Model
{
    protected $fillable = [
        'game_id',
        'player_id',
        'server_id',
        'status',
        'country_code',
        'nickname',
        'provider',
        'validated_at',
    ];

    protected $casts = [
        'validated_at' => 'datetime',
    ];

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    /** Whether this exact ID (and server) passed this game's check inside the checkout window. */
    public static function passedRecently(Game $game, string $playerId, ?string $serverId): bool
    {
        return static::query()
            ->where('game_id', $game->id)
            ->where('player_id', $playerId)
            ->where('server_id', $serverId)
            ->where('status', 'valid')
            ->where('validated_at', '>=', now()->subMinutes((int) config('services.player_validation.checkout_window_minutes', 30)))
            ->exists();
    }
}
