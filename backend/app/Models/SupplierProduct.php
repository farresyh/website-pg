<?php

namespace App\Models;

use App\Services\Supplier\SupplierCutoff;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A raw, uncurated product listing mirrored from a supplier's own
 * catalog (MID-1) — never customer-facing on its own. See the
 * `supplier_products` migration for why this is a separate table from
 * `Package`.
 */
class SupplierProduct extends Model
{
    protected $fillable = [
        'supplier_id',
        'external_ref',
        'name',
        'category_raw',
        'group_label',
        'type',
        'price_sen',
        'raw_price',
        'raw_currency',
        'status_raw',
        'cutoff_start',
        'cutoff_end',
        'cutoff_start_min',
        'cutoff_end_min',
        'consecutive_active_syncs',
        'last_synced_at',
    ];

    protected $casts = [
        'price_sen' => 'integer',
        'raw_price' => 'decimal:2',
        'cutoff_start_min' => 'integer',
        'cutoff_end_min' => 'integer',
        'consecutive_active_syncs' => 'integer',
        'last_synced_at' => 'datetime',
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** ADR-147 decision 1: null when the seller sells 24 hours. */
    public function cutoff(): ?SupplierCutoff
    {
        return SupplierCutoff::fromMinutes($this->cutoff_start_min, $this->cutoff_end_min);
    }

    /** ADR-067 2026-11-07 addendum: an item has a game only through its group. */
    public function groupLink(): ?SupplierGroupLink
    {
        return SupplierGroupLink::for($this->supplier_id, $this->group_label);
    }
}
