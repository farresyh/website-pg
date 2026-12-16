<?php

namespace App\Http\Requests\Seo;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-154 PR 7b-3 addendum: a foreign region's four SEO text fields, Malaysia's rules. */
class UpdateSeoRegionTextRequest extends FormRequest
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
        return UpdateSeoSettingsRequest::textRules();
    }
}
