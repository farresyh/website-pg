<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-074 decision 1: a `Reseller` (wallet) account's Reseller API
 * credential. `key_hash` is the only stored form of the key — see
 * `ResellerApiKeyService` (the sole writer/resolver) for the
 * generate-once-show-once contract.
 */
class ResellerApiKey extends Model
{
    protected $fillable = [
        'reseller_id',
        'is_test',
        'name',
        'key_hash',
        'allowed_ips',
        'last_used_at',
        'last_used_ip',
        'revoked_at',
    ];

    protected $attributes = ['is_test' => false];

    protected $casts = [
        'is_test' => 'boolean',
        'allowed_ips' => 'array',
        'last_used_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function reseller(): BelongsTo
    {
        return $this->belongsTo(Reseller::class);
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }
}
