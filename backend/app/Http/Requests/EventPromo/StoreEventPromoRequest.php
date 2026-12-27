<?php

namespace App\Http\Requests\EventPromo;

use App\Http\Requests\Campaign\StorePromoCodeRequest;
use Illuminate\Validation\Rule;

/** ADR-158 decisions 3 and 15: a KOL code's string and terms, plus the brand, the dates and the agreement (EventPromoService asks for the note). */
class StoreEventPromoRequest extends StorePromoCodeRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'affiliate_id' => ['required', 'integer', Rule::exists('affiliates', 'id')->where('status', 'active')->whereNull('deleted_at')],
            'agreement_note' => ['nullable', 'string', 'max:1000'],
            'code' => parent::rules()['code'],
            ...EventPromoTermsRules::rules(required: true),
        ];
    }
}
