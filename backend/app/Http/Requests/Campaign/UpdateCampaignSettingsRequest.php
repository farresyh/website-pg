<?php

namespace App\Http\Requests\Campaign;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-118 V19: the campaign settings; target CAC and trial length may be empty (then no verdict). */
class UpdateCampaignSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'campaign_min_margin_percent' => ['sometimes', 'numeric', 'min:0', 'max:50'],
            'campaign_qualified_min_sen' => ['sometimes', 'integer', 'min:0', 'max:10000000'],
            'campaign_target_cac_sen' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000000'],
            'campaign_trial_months' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:24'],
            // ADR-148 decision 30 (a), (d): which clips an admin reviews.
            'clip_review_first_n' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'clip_review_sample_percent' => ['sometimes', 'integer', 'min:0', 'max:100'],
            // Decision 30 (b) and consent addendum C5, in sen.
            'clip_review_earnings_sen' => ['sometimes', 'integer', 'min:0', 'max:10000000'],
            'clip_spike_hold_sen' => ['sometimes', 'integer', 'min:100', 'max:10000000'],
        ];
    }
}
