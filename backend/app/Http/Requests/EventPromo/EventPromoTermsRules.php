<?php

namespace App\Http\Requests\EventPromo;

use App\Http\Requests\Campaign\PromoCodeTermsRules;
use Illuminate\Support\Arr;

/**
 * ADR-158 decision 3: the terms an event promo adds to, or tightens on, a
 * promo code's. No `is_active`: an event promo is ended, never paused.
 */
final class EventPromoTermsRules
{
    /** @return array<string, mixed> */
    public static function rules(bool $required): array
    {
        $req = $required ? 'required' : 'sometimes';

        return [
            ...Arr::except(PromoCodeTermsRules::rules($required), ['is_active']),
            'name' => [$req, 'string', 'max:120'],
            'min_order_sen' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000000'],
            // The order of the two is EventPromoService's: an edit may send only one.
            'starts_at' => [$req, 'date'],
            'ends_at' => [$req, 'date'],
        ];
    }
}
