<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * ADR-118 R9/V9: one order's use of a promo code — reserved before the
 * payment link is shown, committed on delivery, restored (in whole or in
 * part) when the payment fails or the order is compensated.
 */
class PromoCodeRedemption extends Model
{
    public const STATUS_RESERVED = 'reserved';

    public const STATUS_COMMITTED = 'committed';

    public const STATUS_RESTORED = 'restored';

    protected $fillable = ['promo_code_id', 'order_id', 'amount_sen', 'restored_sen', 'status', 'restored_at', 'over_cap'];

    protected $casts = [
        'promo_code_id' => 'integer',
        'order_id' => 'integer',
        'amount_sen' => 'integer',
        'restored_sen' => 'integer',
        'restored_at' => 'datetime',
        'over_cap' => 'boolean',
    ];

    public function promoCode(): BelongsTo
    {
        return $this->belongsTo(PromoCode::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** V21: the customer kept something from the code: delivered, whole or in part. */
    public function scopeKept(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('status', self::STATUS_COMMITTED)
            ->orWhere(fn (Builder $partial) => $partial
                ->where('status', self::STATUS_RESTORED)
                ->whereColumn('restored_sen', '<', 'amount_sen')));
    }

    /**
     * Per code, in one grouped query: what its redemptions still hold, and how
     * much of that is `reserved`, so not yet in the ledger (ADR-158 decision 12).
     *
     * @param  iterable<int>  $codeIds
     * @return Collection<int, array{used: int, reserved: int}> every asked code has a row
     */
    public static function usageOf(iterable $codeIds): Collection
    {
        $ids = collect($codeIds)->unique()->values();
        $rows = self::query()
            ->whereIn('promo_code_id', $ids)
            ->groupBy('promo_code_id')
            ->selectRaw('promo_code_id, SUM(amount_sen - restored_sen) as used, SUM(CASE WHEN status = ? THEN amount_sen - restored_sen ELSE 0 END) as reserved', [self::STATUS_RESERVED])
            ->get()
            ->keyBy('promo_code_id');

        return $ids->mapWithKeys(fn (int $id) => [$id => [
            'used' => (int) $rows->get($id)?->getAttribute('used'),
            'reserved' => (int) $rows->get($id)?->getAttribute('reserved'),
        ]]);
    }

    /** What this redemption still holds against its code's budget. */
    public function heldSen(): int
    {
        return $this->amount_sen - $this->restored_sen;
    }
}
