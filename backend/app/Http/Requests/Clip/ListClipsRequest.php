<?php

namespace App\Http\Requests\Clip;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-148 G6: My clips' tab, platform, campaign search and sort. */
class ListClipsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'tab' => ['nullable', 'in:all,counting,in_review,final,unavailable'],
            'platform' => ['nullable', 'in:tiktok,youtube'],
            'q' => ['nullable', 'string', 'max:80'],
            'sort' => ['nullable', 'in:newest,views,earned'],
        ];
    }
}
