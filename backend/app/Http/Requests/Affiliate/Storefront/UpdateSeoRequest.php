<?php

namespace App\Http\Requests\Affiliate\Storefront;

use App\Rules\PixelId;
use Illuminate\Foundation\Http\FormRequest;

/**
 * ADR-060 PR-6: pixel IDs are the ONLY SEO field an affiliate controls
 * (meta templates / OG / schema toggles stay admin-central). ADR-151
 * decision 4: validated by the one `PixelId` rule the admin uses too.
 */
class UpdateSeoRequest extends FormRequest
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
            'ga_measurement_id' => ['nullable', new PixelId],
            'fb_pixel_id' => ['nullable', new PixelId],
            'tiktok_pixel_id' => ['nullable', new PixelId],
        ];
    }
}
