<?php

namespace App\Http\Requests\Settings;

use App\Rules\SharedBrandText;
use Illuminate\Foundation\Http\FormRequest;

/**
 * ADR-028 decision 4/8. `currency` is intentionally not validated
 * against a list of currencies — it's locked to 'MYR' in the admin UI
 * (Phase 2 multi-currency) and this endpoint isn't meant to be the
 * place that changes, so accepting whatever string is sent here is
 * fine; nothing downstream reads it yet.
 */
class UpdatePlatformSettingsRequest extends FormRequest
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
            'maintenance_mode' => ['required', 'boolean'],
            'maintenance_message' => ['nullable', 'string'],
            'vip_spend_threshold_sen' => ['required', 'integer', 'min:0'],
            // ADR-116 decision 10 — `sometimes`, so a client that predates the switch can't reset it.
            'whatsapp_notifications_enabled' => ['sometimes', 'boolean'],
            // ADR-116 second 2026-11-26 addendum, decision 6: the brake on opting in a checkout number someone asked about.
            'opt_in_checkout_on_order_message' => ['sometimes', 'boolean'],
            'membership_whatsapp_reminders_enabled' => ['sometimes', 'boolean'],
            // ADR-116 2026-12-06 addendum, decision 16: the order payment receipt email.
            'payment_receipt_email_enabled' => ['sometimes', 'boolean'],
            'email_plunk_enabled' => ['sometimes', 'boolean'],
            // ADR-055 2026-12-08 addendum (item 150): the buyer promo.
            'buyer_promo_enabled' => ['sometimes', 'boolean'],
            'buyer_promo_whatsapp_enabled' => ['sometimes', 'boolean'],
            'buyer_promo_min_saving_sen' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            // ADR-131 decision 11 — the seller details a Purchase Balance receipt prints.
            'company_legal_name' => ['sometimes', 'nullable', 'string', 'max:191'],
            'company_reg_no' => ['sometimes', 'nullable', 'string', 'max:64'],
            'company_address' => ['sometimes', 'nullable', 'string', 'max:500'],
            // ADR-140 2026-11-22 addendum (2): stated on every brand's storefront.
            'delivery_estimate' => ['sometimes', 'required', 'string', 'max:120', new SharedBrandText],
            'support_hours' => ['sometimes', 'nullable', 'string', 'max:60', new SharedBrandText],
            // ADR-141 decision 34 (2026-11-27 addendum): the storefront's recent-purchases ticker.
            'recent_purchases_ticker_enabled' => ['sometimes', 'boolean'],
        ];
    }
}
