<?php

namespace App\Http\Requests\Checkout;

use App\Http\Requests\Joki\JokiSelectionRules;
use App\Http\Requests\Tracking\TrackingContextRules;
use App\Rules\ChargeablePaymentChannel;
use App\Rules\PossiblePhone;
use App\Services\Payment\Chip\FpxBankRedirect;
use App\Services\Payment\PaymentSurface;
use App\Support\StorefrontRegion;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Structural validation only — cross-field/DB-dependent business rules
 * (package belongs to game, the game's validation_rules requirement,
 * active-status gates) live in CheckoutController, matching this
 * codebase's existing split between FormRequest (structural) and
 * controller (business rules needing DB context) — see
 * WithdrawalController::approve()/VoucherController::store() for the
 * same pattern. Guest checkout (ADR-011): no auth, no AdminUser
 * context — anyone can submit this.
 *
 * `payment_method` was dropped 2026-07-25: now that every channel has
 * its own stored `payment_methods` row (fee rate + gateway), the old
 * category-based key was redundant with `channel_code` — validating
 * `channel_code` alone (must exist + be active) is both necessary and
 * sufficient. CheckoutController derives the Order's reporting
 * `payment_method` label from the matched row's `category`.
 *
 * `customer_name` added 2026-07-25: the payment gateway requires a
 * customer full name for at least the FPX channel (discovered live —
 * see PaymentCustomer's own doc comment) — guest checkout never
 * collected a name before this. Still required by CHIP's `client`
 * object (ADR-022).
 *
 * `idempotency_key` added 2026-07-29 (ADR-019's remaining gap, closed):
 * client-generated once per checkout attempt (the storefront's Review
 * Modal — see OrderForm.tsx), unchanged across a resubmit of that same
 * attempt. CheckoutController uses it to detect a retried
 * `POST /api/checkout` (double-click, timeout retry) and avoid creating
 * a second real Order/payment for it. Not DB-validated here
 * (`exists`/`unique`) — CheckoutController's own lookup is what gives
 * it meaning; this FormRequest only enforces shape.
 *
 * `customer_phone` made required 2026-07-30: the first real production
 * order (docs/adr.md's ADR-006 addendum) failed delivery with Gamevion's
 * `{"error_code":"404","error_message":"Phone number required"}` — their
 * order endpoint needs it even though our own checkout previously marked
 * it optional. Required at the FormRequest layer so a missing phone is
 * caught before payment, not after a paid order fails delivery.
 *
 * `voucher_code` added 2026-08-13 (ADR-024): only the code itself is
 * accepted from the client — never a discount amount (ORD-9).
 * CheckoutService resolves it server-side against the voucher's own
 * stored remaining/ownership at pricing time.
 *
 * `channel_properties` inner keys allowlisted 2026-08-21: the only keys
 * the storefront has ever sent are `success_return_url`/
 * `failure_return_url` (OrderForm.tsx), and CheckoutService::requestPayment()
 * overwrites both server-side anyway before they reach the gateway. A bare
 * `POST /api/checkout` caller (bypassing the storefront) had no boundary
 * check stopping it from stuffing arbitrary extra keys into this array,
 * which then flowed straight into the gateway adapter's real payload
 * unfiltered.
 */
class CreateCheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // ADR-151 decision 12: a bad tracking value is dropped, never a 422.
        $this->merge(['tracking' => TrackingContextRules::sanitize($this->input('tracking'))]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // ADR-151 decision 12: optional attribution context (owned brands use it).
            ...TrackingContextRules::rules(),
            'game_id' => ['required', 'integer', 'exists:games,id'],
            'package_id' => ['required', 'integer', 'exists:packages,id'],
            'customer_email' => ['required', 'email', 'max:255'],
            'customer_name' => ['required', 'string', 'max:50'], // CHIP client.full_name — keep names short
            // ADR-116 2026-12-13 addendum: read in the country chosen beside it.
            'customer_phone' => ['required', 'string', 'max:32', new PossiblePhone($this->input('customer_phone_country'))],
            'customer_phone_country' => PossiblePhone::country(),
            // ADR-125 decision 32: nullable — a UID game's "required" is
            // CheckoutInputValidator's; a login game takes `credentials`
            // instead, and its player_id is set by the server.
            'player_id' => ['nullable', 'string', 'max:255'],
            'credentials' => ['nullable', 'array', 'max:8'],
            'credentials.*' => ['nullable', 'string', 'max:255'],
            'credential_consent' => ['nullable', 'boolean'],
            'server_id' => ['nullable', 'string', 'max:255'],
            'channel_code' => [
                'required',
                'string',
                'max:64',
                new ChargeablePaymentChannel(PaymentSurface::Storefront, app(StorefrontRegion::class)->currency()),
            ],
            // ADR-130: the bank picked on our page; only FPX has banks, and a
            // code off the list is refused (CHIP would accept it silently).
            'fpx_bank_code' => FpxBankRedirect::rules(),
            'channel_properties' => [
                'nullable',
                'array',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $allowed = ['success_return_url', 'failure_return_url'];
                    $unknown = array_diff(array_keys($value ?? []), $allowed);

                    if ($unknown !== []) {
                        $fail('The '.$attribute.' field contains unsupported keys: '.implode(', ', $unknown).'.');
                    }
                },
            ],
            'idempotency_key' => ['required', 'string', 'min:8', 'max:100'],
            'voucher_code' => ['nullable', 'string', 'max:32'],
            // ADR-118 V17: only the code string; the discount is computed server-side.
            'promo_code' => ['nullable', 'string', 'max:32'],
            // ADR-141 decision 15: only the card's id; its price is computed server-side.
            'night_market_card_id' => ['nullable', 'integer', 'min:1'],
            // ADR-126: a joki order's ranks and requests; CheckoutController
            // requires it on the joki game and refuses it on any other.
            ...JokiSelectionRules::rules(),
        ];
    }
}
