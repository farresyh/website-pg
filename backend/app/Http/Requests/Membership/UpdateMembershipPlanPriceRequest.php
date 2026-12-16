<?php

namespace App\Http\Requests\Membership;

use Illuminate\Foundation\Http\FormRequest;

/**
 * ADR-154 decision 20 and its 2026-12-15 PR 5 addendum, points 9–10: a
 * plan's fee and quota in a foreign currency, typed by the founder. The
 * currency is the route's (SGD or PHP; Malaysia's stays on the plan's own
 * form). Amounts are in the currency's minor units.
 */
class UpdateMembershipPlanPriceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'fee_minor' => ['required', 'integer', 'min:1', 'max:10000000'],
            'quota_minor' => ['required', 'integer', 'min:0', 'max:100000000'],
        ];
    }
}
