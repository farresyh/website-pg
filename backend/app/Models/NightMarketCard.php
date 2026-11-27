<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-141 decision 7: a stored Night Market card, dealt to one verified
 * email on one brand for one week. It stores its cut (permille of the
 * package's markup), never a price (decision 12). Status moves
 * available → reserved (an order is paying for it) → bought (delivered);
 * reserved → available again on a failed payment or a full delivery
 * failure (decision 16); replaced by a reroll (decision 6).
 */
class NightMarketCard extends Model
{
    public const STATUS_AVAILABLE = 'available';

    public const STATUS_RESERVED = 'reserved';

    public const STATUS_BOUGHT = 'bought';

    public const STATUS_REPLACED = 'replaced';

    protected $fillable = [
        'affiliate_id',
        'email',
        'week_key',
        'game_id',
        'package_id',
        'cut_permille',
        'is_upsize',
        'kind',
        'status',
        'order_id',
        'revealed_at',
        'reserved_at',
        'bought_at',
    ];

    protected $casts = [
        'week_key' => 'date:Y-m-d',
        'cut_permille' => 'integer',
        'is_upsize' => 'boolean',
        'revealed_at' => 'datetime',
        'reserved_at' => 'datetime',
        'bought_at' => 'datetime',
    ];

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
