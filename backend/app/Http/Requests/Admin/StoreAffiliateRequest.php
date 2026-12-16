<?php

namespace App\Http\Requests\Admin;

use App\Services\Region\Region;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ADR-058 58b (RES-2): a super_admin registers a new affiliate. Route
 * middleware (admin.role:super_admin) is the gate — authorize() stays
 * true. Creates the Affiliate row, its first affiliate_user (triggers the
 * set-password invite), and optionally assigns an initial wholesale
 * tier. Cross-field rules (max_markup_pct >= markup_pct) are here;
 * "does this tier exist / is it active" is left to the controller +
 * `exists`.
 */
class StoreAffiliateRequest extends FormRequest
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
            'business_name' => ['required', 'string', 'max:255'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'markup_pct' => ['required', 'numeric', 'min:0', 'max:999.99'],
            'max_markup_pct' => ['nullable', 'numeric', 'min:0', 'max:999.99', 'gte:markup_pct'],
            'notes' => ['nullable', 'string', 'max:5000'],
            // ADR-061 decision 8: "our own brand?" — internal brands may
            // enable consumer Membership; third-party affiliates never can
            // (the controller forces membership_enabled off unless is_owned).
            // `is_primary` is not settable here — it is backfilled onto the
            // one pre-Phase-2 row and never reassigned via CRUD.
            'is_owned' => ['sometimes', 'boolean'],
            'membership_enabled' => ['sometimes', 'boolean'],
            'joki_enabled' => ['sometimes', 'boolean'],
            'night_market_enabled' => ['sometimes', 'boolean'],
            // ADR-154 decision 2: foreign regions only; Malaysia is every brand's.
            'regions' => ['sometimes', 'array'],
            'regions.*' => ['string', 'distinct', Rule::in(array_map(fn (Region $r) => $r->value, Region::foreign()))],
            'tier_id' => ['nullable', 'integer', Rule::exists('affiliate_membership_tiers', 'id')->whereNull('deleted_at')],
            'user_name' => ['required', 'string', 'max:255'],
            'user_email' => ['required', 'email', 'max:255', Rule::unique('affiliate_users', 'email')],
        ];
    }
}
