<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * ADR-154 2026-12-13 quote addendum: the published daily **selling quote**,
 * one of three FX tables kept apart by name. `currency_rates` is the market
 * mid that Price Sync reads; `LandedCostRate` is the cost side (ADR-134).
 * A quote is valid for the window its source sets; with none valid, a
 * region's checkout is closed (decision 4).
 */
class FxQuote extends Model
{
    protected $fillable = ['currency', 'local_per_myr', 'source', 'cross_check_rate', 'buffer_bps', 'valid_from', 'valid_until'];

    protected function casts(): array
    {
        return [
            'local_per_myr' => 'decimal:10',
            'cross_check_rate' => 'decimal:10',
            'buffer_bps' => 'integer',
            'valid_from' => 'immutable_datetime',
            'valid_until' => 'immutable_datetime',
        ];
    }

    /** The quote a price is computed with at $at: the latest one whose window holds it. */
    public static function current(string $currency, CarbonInterface $at): ?self
    {
        $at = $at->toImmutable()->utc();

        return self::query()
            ->where('currency', $currency)
            ->where('valid_from', '<=', $at)
            ->where('valid_until', '>', $at)
            ->orderByDesc('valid_from')
            ->first();
    }
}
