<?php

namespace App\Http\Requests\Voucher;

use App\Models\Affiliate;
use App\Models\Campaign;
use App\Rules\PossiblePhone;
use App\Support\MalaysiaTime;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * VCH-3 Path A — standalone voucher creation from the Vouchers page.
 * Threshold/role check (VCH-6) happens in the controller, not here.
 */
class CreateVoucherRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'customer_email' => ['required', 'email'],
            // ADR-116 decision 4: optional. When set, the code is sent to
            // this number on WhatsApp, and the voucher is also redeemable
            // by it (VoucherService::assertUsable()).
            'customer_phone' => ['nullable', 'string', 'max:32', new PossiblePhone($this->input('customer_phone_country'))],
            'customer_phone_country' => PossiblePhone::country(),
            // ADR-060 PR-4d, decision 5: a promo voucher is scoped to one
            // storefront brand and redeemable only there. Required — the
            // CreateVoucherModal picker defaults it to the primary brand.
            // ADR-158 decision 16: on an affiliate's brand its balance pays, and
            // VoucherService asks for the agreement note and refuses a campaign.
            'affiliate_id' => ['required', 'integer', Rule::exists(Affiliate::class, 'id')->where('status', 'active')->whereNull('deleted_at')],
            'agreement_note' => ['nullable', 'string', 'max:1000'],
            // Ceiling added 2026-08-14 (fresh audit) — a Super Admin fat-
            // fingering an extra digit had no floor/ceiling sanity check
            // the way markup_percent already got one; RM 10,000 comfortably
            // exceeds any real single-order compensation amount.
            'amount' => ['required', 'integer', 'min:1', 'max:1000000'],
            'reason' => ['required', 'string', 'max:1000'],
            // ADR-024 2026-10-13 addendum: a date, valid through that Malaysia
            // day (VoucherService); today in Malaysia is the earliest.
            // ADR-153 decision 3: required, so its unspent part always comes back.
            'expires_at' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.now(MalaysiaTime::TIMEZONE)->toDateString()],
            // ADR-035: client-generated once per CreateVoucherModal open
            // (CreateVoucherModal.tsx), unchanged across a resubmit of
            // that same attempt — mirrors CreateCheckoutRequest's own
            // idempotency_key exactly. Required: without it there is
            // nothing for VoucherController::store() to key a duplicate-
            // submission guard on. Not DB-validated here (`unique`) —
            // the controller's own lookup + the DB unique constraint on
            // vouchers.idempotency_key are what give it meaning.
            'idempotency_key' => ['required', 'string', 'min:8', 'max:100'],
            // ADR-153 decision 12: the KOL campaign it was given for, on the same brand.
            'campaign_id' => ['nullable', 'integer', Rule::exists(Campaign::class, 'id')->where('affiliate_id', $this->integer('affiliate_id'))->where('kind', Campaign::KIND_KOL)],
        ];
    }
}
