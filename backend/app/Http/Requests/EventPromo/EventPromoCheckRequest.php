<?php

namespace App\Http\Requests\EventPromo;

use App\Http\Requests\Campaign\CampaignMarginCheckRequest;

/** ADR-158 decision 11: the form's preview, a KOL code's plus the brand and the minimum order. */
class EventPromoCheckRequest extends CampaignMarginCheckRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'affiliate_id' => ['required', 'integer', 'exists:affiliates,id'],
            'min_order_sen' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
