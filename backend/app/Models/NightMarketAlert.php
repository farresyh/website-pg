<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-141 decision 26: one opt-in to hear when Night Market opens on a
 * brand, by email (asked on the Night Market page, verified email) or by
 * WhatsApp (the customer sent "NIGHT MARKET ON" to the CS number, so we
 * never message a number that did not write first, ADR-116 decision 5).
 * STOP on WhatsApp ends it; the email's unsubscribe link ends the email one.
 */
class NightMarketAlert extends Model
{
    public const CHANNEL_EMAIL = 'email';

    public const CHANNEL_WHATSAPP = 'whatsapp';

    public const SOURCE_PAGE = 'page';

    public const SOURCE_MESSAGE = 'message';

    protected $fillable = ['affiliate_id', 'channel', 'address', 'source', 'opted_in_at', 'opted_out_at', 'last_sent_week'];

    protected $casts = [
        'opted_in_at' => 'datetime',
        'opted_out_at' => 'datetime',
    ];

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('opted_out_at');
    }

    public function affiliate(): BelongsTo
    {
        return $this->belongsTo(Affiliate::class);
    }
}
