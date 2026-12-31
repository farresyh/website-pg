<?php

namespace App\Http\Requests\Middleware;

use App\Rules\PixelId;
use Illuminate\Foundation\Http\FormRequest;

/**
 * ADR-151 decision 14: an owned brand's server-side tracking secrets. A key
 * left out keeps its stored value; a key sent empty clears it. The values
 * are opaque vendor tokens, so only the type and a length cap are checked.
 */
class UpdateTrackingCredentialRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'ga4_api_secret' => ['sometimes', 'nullable', 'string', 'max:512'],
            'meta_capi_token' => ['sometimes', 'nullable', 'string', 'max:1024'],
            'tiktok_events_token' => ['sometimes', 'nullable', 'string', 'max:512'],
            // ADR-151 2026-12-31 addendum, H3: hashed email and phone with the Meta and TikTok purchase.
            'send_hashed_contact' => ['sometimes', 'boolean'],
            // Not a secret: the Clarity project ID (decision 15), on the same owned-brand screen.
            'clarity_project_id' => ['sometimes', 'nullable', new PixelId],
        ];
    }
}
