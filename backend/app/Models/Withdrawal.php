<?php

namespace App\Models;

use App\Services\Withdrawal\WithdrawalStatus;
use Illuminate\Database\Eloquent\Model;

class Withdrawal extends Model
{
    protected $fillable = [
        'owner_type',
        'owner_id',
        'payout_period',
        'amount',
        'bank_name',
        'bank_account_no',
        'bank_account_holder',
        'status',
        'admin_note',
        'requested_by',
        'affiliate_user_id',
        'approved_by',
        'processed_at',
        'transferred_on',
        'bank_reference',
        'proof_path',
    ];

    protected $casts = [
        'amount' => 'integer',
        'status' => WithdrawalStatus::class,
        'processed_at' => 'datetime',
        'transferred_on' => 'date:Y-m-d',
    ];
}
