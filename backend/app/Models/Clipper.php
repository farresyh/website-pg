<?php

namespace App\Models;

use App\Services\Auth\AccountOwnerType;
use App\Services\Clipper\ClipperStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * ADR-148 (PekanClip): a clipper's profile. Its login is an `affiliate_users` row with
 * `owner_type = clipper` (decision 17). Status and email verification are written only by
 * ClipperAccountService.
 */
class Clipper extends Model
{
    protected $fillable = [
        'display_name',
        'country',
        'language',
        'phone',
        'phone_normalized',
        'date_of_birth',
        'cross_border_consent_at',
    ];

    protected $hidden = ['date_of_birth', 'phone', 'phone_normalized'];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
            'status' => ClipperStatus::class,
            'status_changed_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'cross_border_consent_at' => 'datetime',
        ];
    }

    public function login(): HasOne
    {
        return $this->hasOne(AffiliateUser::class, 'owner_id')->where('owner_type', AccountOwnerType::Clipper->value);
    }

    public function isActive(): bool
    {
        return $this->status === ClipperStatus::Active;
    }
}
