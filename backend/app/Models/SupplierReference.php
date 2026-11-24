<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-102 2026-11-24 addendum: one reference we sent to a supplier, for an
 * order or a combo leg. The order and leg keep only their latest reference;
 * this keeps every one, so a webhook for a superseded reference still finds
 * its order. Append-only, written only by register(), in the transaction
 * that sets the reference and before the supplier call.
 */
class SupplierReference extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'supplier_id',
        'reference',
        'order_id',
        'order_delivery_leg_id',
        'supplier_product_ref',
    ];

    /** Idempotent: a resubmit (NeedsReview, Pending poll) sends the same reference again. */
    public static function register(int $supplierId, string $reference, int $orderId, ?int $legId, ?string $supplierProductRef): void
    {
        static::query()->insertOrIgnore([
            'supplier_id' => $supplierId,
            'reference' => $reference,
            'order_id' => $orderId,
            'order_delivery_leg_id' => $legId,
            'supplier_product_ref' => $supplierProductRef,
            'created_at' => now(),
        ]);
    }

    public static function lookup(int $supplierId, string $reference): ?self
    {
        return static::query()->where('supplier_id', $supplierId)->where('reference', $reference)->first();
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function leg(): BelongsTo
    {
        return $this->belongsTo(OrderDeliveryLeg::class, 'order_delivery_leg_id');
    }
}
