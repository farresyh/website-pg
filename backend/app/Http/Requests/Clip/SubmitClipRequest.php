<?php

namespace App\Http\Requests\Clip;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-148 F5: a campaign, a pasted link and the three required ticks. */
class SubmitClipRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'campaign_id' => ['required', 'integer', 'exists:campaigns,id'],
            'link' => ['required', 'string', 'max:500'],
            'declared_disclosure' => ['accepted'],
            'declared_hashtag' => ['accepted'],
            'declared_own_public' => ['accepted'],
        ];
    }
}
