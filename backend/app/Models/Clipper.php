<?php

namespace App\Models;

use App\Services\Auth\AccountOwnerType;
use App\Services\Clipper\ClipperStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * ADR-148 (PekanClip): a clipper's profile. Its login is an `affiliate_users` row with
 * `owner_type = clipper` (decision 17). Status, email verification and
 * the test mark (Y10) are written only by ClipperAccountService.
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

    /** W3: bank details are written only by ClipperBankDetailsService (not fillable) and never serialised. */
    public const BANK_FIELDS = ['legal_name', 'bank_name', 'bank_account_no', 'bank_account_holder', 'bank_country', 'swift_bic'];

    protected $hidden = ['date_of_birth', 'phone', 'phone_normalized', 'legal_name', 'bank_name', 'bank_account_no', 'bank_account_holder', 'bank_country', 'swift_bic'];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
            'status' => ClipperStatus::class,
            'is_test' => 'boolean',
            'status_changed_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'cross_border_consent_at' => 'datetime',
            // T10: the `Supplier`/`ResellerWebhook` pattern; `bank_country` stays plain for the payout plan.
            'legal_name' => 'encrypted',
            'bank_name' => 'encrypted',
            'bank_account_no' => 'encrypted',
            'bank_account_holder' => 'encrypted',
            'swift_bic' => 'encrypted',
        ];
    }

    public function login(): HasOne
    {
        return $this->hasOne(AffiliateUser::class, 'owner_id')->where('owner_type', AccountOwnerType::Clipper->value);
    }

    public function clips(): HasMany
    {
        return $this->hasMany(Clip::class);
    }

    /** W3: what a payout needs; SWIFT only for a bank outside Malaysia (W2). */
    public function hasBankDetails(): bool
    {
        if (in_array(null, [$this->legal_name, $this->bank_name, $this->bank_account_no, $this->bank_account_holder, $this->bank_country], true)) {
            return false;
        }

        return $this->bank_country === 'MY' || $this->swift_bic !== null;
    }

    public function isActive(): bool
    {
        return $this->status === ClipperStatus::Active;
    }
}
