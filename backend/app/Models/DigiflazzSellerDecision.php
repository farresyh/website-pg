<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** ADR-146 decision 9: what a run switched (or would), skipped, or found mismatched, per SKU. Append-only. */
class DigiflazzSellerDecision extends Model
{
    public $timestamps = false;

    protected $fillable = ['run_id', 'package_id', 'game_id', 'sku', 'action', 'reason', 'from_seller', 'from_price_idr', 'to_seller', 'to_price_idr', 'pricelist_price_idr', 'units_30d', 'estimated_monthly_saving_sen', 'outcome'];

    protected $casts = ['estimated_monthly_saving_sen' => 'integer'];

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }
}
