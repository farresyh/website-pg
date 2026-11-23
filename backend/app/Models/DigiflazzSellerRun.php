<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** ADR-146: one optimizer run (Phase 1: Dry run only). */
class DigiflazzSellerRun extends Model
{
    public $timestamps = false;

    protected $fillable = ['mode', 'trigger', 'status', 'stop_reason', 'skus_read', 'switches', 'skips', 'price_mismatches', 'estimated_monthly_saving_sen', 'started_at', 'finished_at'];

    protected $attributes = ['skus_read' => 0, 'switches' => 0, 'skips' => 0, 'price_mismatches' => 0];

    protected $casts = [
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'estimated_monthly_saving_sen' => 'integer',
    ];

    public function decisions(): HasMany
    {
        return $this->hasMany(DigiflazzSellerDecision::class, 'run_id');
    }
}
