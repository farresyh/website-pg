<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * ADR-148 W7: an audited change to a withdrawal after it opened: the amount shrunk at approve
 * (S14) or the TT fee edited (decision 39, S16). Append-only; written only by
 * WithdrawalPayoutService.
 */
class WithdrawalChange extends Model
{
    public const UPDATED_AT = null;

    public const AMOUNT = 'amount';

    public const TRANSFER_FEE = 'transfer_fee_sen';

    protected $fillable = ['withdrawal_id', 'field', 'old_value', 'new_value', 'admin_user_id', 'reason'];

    protected $casts = ['old_value' => 'integer', 'new_value' => 'integer'];
}
