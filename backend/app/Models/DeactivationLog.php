<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-016 Sync Details modal: one row per package
 * PackageActivation actually switched off (ADR-138), on a sync run or by
 * an admin — the deactivation counterpart to PriceChangeLog, since
 * Deactivation Detection's own "only actual changes get logged"
 * discipline (ADR-015 decision #2) applies here too.
 */
class DeactivationLog extends Model
{
    protected $fillable = [
        'price_sync_run_id',
        'package_id',
        'code',
        'admin_user_id',
        'reason',
    ];

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    public function priceSyncRun(): BelongsTo
    {
        return $this->belongsTo(PriceSyncRun::class);
    }

    /**
     * ADR-046 decision 10 — null for every automatic Price Sync row
     * (price_sync_run_id set instead); set for a manual bulk
     * deactivate action (Supplier Management).
     */
    public function adminUser(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class);
    }
}
