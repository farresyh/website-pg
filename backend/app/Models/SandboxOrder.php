<?php

namespace App\Models;

use App\Services\Sandbox\SandboxScenario;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-160 decision 1: the scenario one test order plays. Written with the
 * order, in OrderFactory's transaction.
 */
class SandboxOrder extends Model
{
    protected $fillable = ['order_id', 'scenario'];

    protected $casts = ['scenario' => SandboxScenario::class];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
