<?php

namespace App\Http\Requests\Checkout;

use App\Http\Requests\Joki\JokiSelectionRules;
use App\Rules\ChargeablePaymentChannel;
use App\Rules\PossiblePhone;
use App\Services\Payment\PaymentSurface;
use App\Support\StorefrontRegion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Structural validation for CheckoutController::previewTotal() — the
 * read-only Package Price/Transaction Fee/Voucher Discount/Total
 * breakdown the storefront fetches before payment (bug fix,
 * 2026-08-30, see CheckoutService::previewTotal()'s own doc comment).
 * Deliberately a much smaller field set than CreateCheckoutRequest:
 * no player_id/idempotency_key/channel_properties — this never creates
 * an Order. `customer_email` is only required alongside `voucher_code`,
 * matching VoucherPreviewController's own requirement (voucher
 * ownership is matched by email/phone) — a plain package/channel
 * preview (no voucher yet) needs neither.
 */
class PreviewCheckoutTotalRequest extends FormRequest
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
            // ADR-022 2026-12-11 PayLater addendum, decision 9: optional, so the picker can grey methods before one is chosen.
            'channel_code' => [
                'nullable',
                'string',
                'max:64',
                new ChargeablePaymentChannel(PaymentSurface::Storefront, app(StorefrontRegion::class)->currency()),
            ],
            'voucher_code' => ['nullable', 'string', 'max:32'],
            'customer_email' => ['nullable', 'required_with:voucher_code,promo_code', 'email', 'max:255'],
            'customer_phone' => ['nullable', 'required_with:promo_code', 'string', 'max:32'],
            // A preview runs while the number is still being typed: an unreadable one matches nothing.
            'customer_phone_country' => PossiblePhone::country(),
            // ADR-118 V7: the promo's new-customer rule needs the player account
            // too, so the RM saved shown here is the one checkout gives.
            'promo_code' => ['nullable', 'string', 'max:32'],
            'player_id' => ['nullable', 'required_with:promo_code', 'string', 'max:255'],
            // ADR-141 decision 15: only the card's id; its price is computed server-side.
            'night_market_card_id' => ['nullable', 'integer', 'min:1'],
            'server_id' => ['nullable', 'string', 'max:255'],
            ...JokiSelectionRules::rules(),
        ];
    }
}
