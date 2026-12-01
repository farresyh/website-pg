<?php

namespace App\Http\Requests\Clip;

use App\Support\MalaysiaTime;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;

/** ADR-148 decision 27: the KOL's written OK, a screenshot or PDF of the WhatsApp or email, with its date. */
class StoreClipKolOkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'ok_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Carbon::now(MalaysiaTime::TIMEZONE)->toDateString()],
        ];
    }
}
