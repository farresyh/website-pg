<?php

namespace App\Http\Requests\Voucher;

use App\Http\Requests\Joki\JokiSelectionRules;
use App\Rules\PossiblePhone;
use Illuminate\Foundation\Http\FormRequest;

/**
 * ADR-024 decision #1's "Apply" button — structural validation only.
 * Never accepts a discount amount, only the code + the caller's own
 * identity; VoucherPreviewController resolves everything else
 * (package price, ownership match) server-side.
 */
class PreviewVoucherRequest extends FormRequest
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
            'game_id' => ['required', 'integer', 'exists:games,id'],
            'package_id' => ['required', 'integer', 'exists:packages,id'],
            'voucher_code' => ['required', 'string', 'max:32'],
            'customer_email' => ['required', 'email', 'max:255'],
            'customer_phone' => ['nullable', 'required_with:promo_code', 'string', 'max:32'],
            // A preview runs while the number is still being typed: an unreadable one matches nothing.
            'customer_phone_country' => PossiblePhone::country(),
            // ADR-118 V7: a promo lowers the price the voucher is capped at.
            'promo_code' => ['nullable', 'string', 'max:32'],
            'player_id' => ['nullable', 'required_with:promo_code', 'string', 'max:255'],
            'server_id' => ['nullable', 'string', 'max:255'],
            // ADR-126: the climb, priced like checkout for the joki game.
            ...JokiSelectionRules::rules(),
        ];
    }
}
