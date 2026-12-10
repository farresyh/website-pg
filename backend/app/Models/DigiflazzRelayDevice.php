<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * ADR-146 2026-12-10 addendum, Q7: one Chrome that relays the optimizer's
 * panel calls. Its token is shown once and stored as a SHA-256 hash.
 */
class DigiflazzRelayDevice extends Model
{
    public const READY = 'ready';

    /** Q15: a device not heard from for this long is offline (it polls every 30 s). */
    public const ONLINE_SECONDS = 120;

    /** S11: last_seen_at is written at most this often. */
    private const SEEN_WRITE_SECONDS = 60;

    protected $fillable = ['name', 'token_hash', 'state', 'extension_version', 'last_seen_at'];

    protected $hidden = ['token_hash'];

    protected $casts = ['last_seen_at' => 'datetime'];

    /** @return array{0: self, 1: string} the device and its token, which is never stored */
    public static function register(string $name): array
    {
        $token = 'sr_'.Str::random(48);

        return [self::query()->create(['name' => $name, 'token_hash' => hash('sha256', $token)]), $token];
    }

    public static function forToken(?string $token): ?self
    {
        return $token === null || $token === '' ? null : self::query()->where('token_hash', hash('sha256', $token))->first();
    }

    /** The online Chrome heard from most recently whose panel tab is ready, if any. */
    public static function readyOne(): ?self
    {
        return self::query()->where('state', self::READY)->where('last_seen_at', '>=', now()->subSeconds(self::ONLINE_SECONDS))->latest('last_seen_at')->first();
    }

    public function isOnline(): bool
    {
        return $this->last_seen_at !== null && $this->last_seen_at->gte(now()->subSeconds(self::ONLINE_SECONDS));
    }

    public function seen(string $state, string $version): void
    {
        if ($this->state !== $state || $this->extension_version !== $version || $this->last_seen_at === null || $this->last_seen_at->lt(now()->subSeconds(self::SEEN_WRITE_SECONDS))) {
            $this->update(['state' => $state, 'extension_version' => $version, 'last_seen_at' => now()]);
        }
    }
}
