<?php

namespace App\Http\Requests\Clip;

use App\Services\Clip\ClipTermsService;
use Illuminate\Foundation\Http\FormRequest;

/** ADR-148 decision 24: a campaign's clip terms. Opening rules (KOL OK, budget, campaign running) are in ClipTermsService. */
class UpdateClipTermsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:120'],
            'kol_name' => ['required', 'string', 'max:80'],
            'cover_image_url' => ['nullable', 'url:https', 'max:500'],
            'brief' => ['required', 'string', 'max:5000'],
            'must_include' => ['nullable', 'string', 'max:2000'],
            'source_links' => ['present', 'array', 'max:10'],
            'source_links.*' => ['url:http,https', 'max:500'],
            // A hashtag is one word: letters (any script), digits and underscores.
            // ADR-148 G5: up to three required hashtags, every one in the caption.
            'hashtags' => ['required', 'array', 'min:1', 'max:3'],
            'hashtags.*' => ['required', 'string', 'max:50', 'regex:/^#[\p{L}\p{N}_]+$/u', 'distinct:ignore_case'],
            'platforms' => ['required', 'array', 'min:1'],
            'platforms.*' => ['distinct', 'in:'.implode(',', ClipTermsService::PLATFORMS)],
            'budget_sen' => ['required', 'integer', 'min:0', 'max:100000000'],
            'rate_per_1k_sen' => ['required', 'integer', 'min:'.ClipTermsService::MIN_RATE_SEN, 'max:'.ClipTermsService::MAX_RATE_SEN],
            // 2026-12-24 addendum M1, M2: 0 means no limit.
            'min_views' => ['required', 'integer', 'min:0', 'max:10000000'],
            'max_per_clip_sen' => ['required', 'integer', 'min:0', 'max:100000000'],
            'is_open' => ['required', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'hashtags.*.regex' => 'Each hashtag starts with #, letters, numbers and _ only.',
            'hashtags.*.distinct' => 'Each hashtag only once.',
            'rate_per_1k_sen.min' => 'The rate is RM1 to RM5 per 1,000 views.',
            'rate_per_1k_sen.max' => 'The rate is RM1 to RM5 per 1,000 views.',
        ];
    }
}
