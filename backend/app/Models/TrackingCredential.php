<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-151 decision 14: an owned brand's server-side tracking secrets. Never
 * returned in plain text by any endpoint (the /middleware page shows only
 * whether each is set and its last four characters).
 */
class TrackingCredential extends Model
{
    protected $fillable = ['affiliate_id', 'ga4_api_secret', 'meta_capi_token', 'tiktok_events_token', 'hashed_contact_from'];

    protected $hidden = ['ga4_api_secret', 'meta_capi_token', 'tiktok_events_token'];

    protected $casts = [
        'ga4_api_secret' => 'encrypted',
        'meta_capi_token' => 'encrypted',
        'tiktok_events_token' => 'encrypted',
        'hashed_contact_from' => 'datetime',
    ];

    public function affiliate(): BelongsTo
    {
        return $this->belongsTo(Affiliate::class);
    }
}
