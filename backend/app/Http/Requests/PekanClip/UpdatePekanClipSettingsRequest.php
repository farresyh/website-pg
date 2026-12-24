<?php

namespace App\Http\Requests\PekanClip;

use App\Models\BudgetEnvelope;
use App\Models\PlatformSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * ADR-148 W6, W10: the PekanClip panel's settings (review, payout, sign-ups). Every field is
 * optional; the cross-field rule (TT fee below the foreign minimum, S16) is checked against the
 * stored value of whichever side is not sent.
 */
class UpdatePekanClipSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'clipper_signups_open' => ['sometimes', 'boolean'],
            // Y10: YouTube for every clipper, not only test ones.
            'clip_youtube_open' => ['sometimes', 'boolean'],
            // Decision 30 (a), (d): which clips an admin reviews.
            'clip_review_first_n' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'clip_review_sample_percent' => ['sometimes', 'integer', 'min:0', 'max:100'],
            // Decision 30 (b) and consent addendum C5, in sen.
            'clip_review_earnings_sen' => ['sometimes', 'integer', 'min:0', 'max:10000000'],
            'clip_spike_hold_sen' => ['sometimes', 'integer', 'min:100', 'max:10000000'],
            // C6: a spike at this like rate or more is credited, in basis points (300 = 3.00%).
            'clip_spike_like_pass_bp' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            // Decision 38, W2: the payout minimums and the TT fee, in sen.
            'clip_payout_min_my_sen' => ['sometimes', 'integer', 'min:100', 'max:10000000'],
            'clip_payout_min_foreign_sen' => ['sometimes', 'integer', 'min:100', 'max:10000000'],
            'clip_tt_fee_sen' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            // W6: the envelope that pays clippers; an active one.
            'clip_payout_envelope_id' => ['sometimes', 'nullable', 'integer', Rule::exists(BudgetEnvelope::class, 'id')->where('is_active', true)],
        ];
    }

    /** @return array<int, \Closure> */
    public function after(): array
    {
        return [function (Validator $validator) {
            $stored = PlatformSettings::current();
            $fee = (int) ($this->input('clip_tt_fee_sen') ?? $stored->clip_tt_fee_sen);
            $min = (int) ($this->input('clip_payout_min_foreign_sen') ?? $stored->clip_payout_min_foreign_sen);
            if ($fee >= $min) {
                $validator->errors()->add('clip_tt_fee_sen', 'The TT fee must be below the foreign minimum payout, or a payout could send nothing.');
            }
        }];
    }
}
