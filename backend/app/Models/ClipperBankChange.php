<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * ADR-148 W3: one change of a clipper's payout bank details (with the legal name, W4).
 * Append-only; written only by ClipperBankDetailsService. Both sides are encrypted JSON.
 */
class ClipperBankChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['clipper_id', 'affiliate_user_id', 'old_details', 'new_details'];

    protected $hidden = ['old_details', 'new_details'];

    protected function casts(): array
    {
        return ['old_details' => 'encrypted:array', 'new_details' => 'encrypted:array'];
    }
}
