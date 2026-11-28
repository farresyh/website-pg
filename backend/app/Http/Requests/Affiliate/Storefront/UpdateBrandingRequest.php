<?php

namespace App\Http\Requests\Affiliate\Storefront;

use App\Support\StorefrontThemes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ADR-060 PR-6: the affiliate's self-serve store-identity fields —
 * mirrors the admin `Settings\UpdateBrandingRequest` shape (ADR-028),
 * minus the footer/legal fields, which stay admin-central.
 */
class UpdateBrandingRequest extends FormRequest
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
            'store_name' => ['required', 'string', 'max:255'],
            // ADR-150: a theme the brand may pick (Digital Architect is owned
            // brands only), from the list generated from the storefront's themes.
            'theme' => ['nullable', 'string', Rule::in(StorefrontThemes::affiliateSelectable())],
            // Decision 10 (expand, then contract): an older portal still sends
            // the preset + mode pair. Removed with the old columns.
            'theme_preset' => ['nullable', 'string', Rule::in(StorefrontThemes::legacyAffiliatePresets())],
            'theme_mode' => ['nullable', 'string', 'in:light,dark'],
            'description' => ['nullable', 'string', 'max:2000'],
            'support_email' => ['nullable', 'email', 'max:255'],
            'support_phone' => ['nullable', 'string', 'max:32'],
            'telegram_contact_link' => ['nullable', 'string', 'max:2048'],
            'social_links' => ['nullable', 'array'],
            'social_links.facebook' => ['nullable', 'string', 'max:2048'],
            'social_links.instagram' => ['nullable', 'string', 'max:2048'],
            'social_links.tiktok' => ['nullable', 'string', 'max:2048'],
            'social_links.youtube' => ['nullable', 'string', 'max:2048'],
            'social_links.whatsapp' => ['nullable', 'string', 'max:2048'],
        ];
    }
}
