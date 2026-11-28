<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-146 decision 9: what a run switched (or would), skipped, or found
 * mismatched, per SKU. Written by the optimizer only. `outcome` is set once
 * at the save (Phase 2) and again by the run's read-back.
 */
class DigiflazzSellerDecision extends Model
{
    public $timestamps = false;

    protected $fillable = ['run_id', 'package_id', 'game_id', 'sku', 'action', 'reason', 'from_seller', 'from_price_idr', 'to_seller', 'to_price_idr', 'to_seller_sku_id', 'pricelist_price_idr', 'units_30d', 'estimated_monthly_saving_sen', 'outcome'];

    /** Phase 1, and every decision a Live run doesn't save (a Manual game's, decision 10 of the 2026-11-29 addendum). */
    public const DRY_RUN = 'dry_run';

    /** The panel took the save; the read-back has not confirmed it yet (a run that stopped before it). */
    public const SAVED = 'saved';

    /** The read-back found the code on the chosen seller SKU. */
    public const ACCEPTED = 'accepted';

    /** The panel answered 422 (a seller its pair holds, or invalid data). */
    public const REJECTED = 'rejected';

    /** The fresh seller list before the save no longer offered the chosen seller SKU at or under its price. */
    public const STALE = 'stale';

    /** The panel took the save but the read-back found another seller on the code. */
    public const NOT_APPLIED = 'not_applied';

    /** Not saved: the run used its time budget (S2); the next run decides again. */
    public const DEFERRED = 'deferred';

    protected $casts = ['estimated_monthly_saving_sen' => 'integer'];

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }
}
