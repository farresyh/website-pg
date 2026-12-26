<?php

namespace App\Http\Requests\CsKnowledge;

use App\Models\CsAssistantSettings;
use App\Models\CsKnowledgeEntry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** ADR-136 decisions 7, 11, 22, 25 and 27: the assistant's panel settings. */
class UpdateCsAssistantSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $models = array_keys((array) config('services.cs_assistant.models'));

        return [
            'mode' => ['required', Rule::in(CsAssistantSettings::MODES)],
            // 2026-12-26 addendum, 1: every category answers unless it is switched off here.
            'categories_off' => ['present', 'array'],
            'categories_off.*' => ['distinct', Rule::in(CsKnowledgeEntry::CATEGORIES)],
            'answer_model' => ['required', Rule::in($models)],
            // Decision 33: the judge is never the model it grades.
            'judge_model' => ['required', Rule::in($models), 'different:answer_model'],
            'reassure_minutes' => ['required', 'integer', 'min:1', 'max:600'],
            'handover_minutes' => ['required', 'integer', 'min:1', 'max:1440', 'gt:reassure_minutes'],
            'manual_handover_minutes' => ['required', 'integer', 'min:1', 'max:10080'],
            'burst_wait_seconds' => ['required', 'integer', 'min:5', 'max:600'],
            // ADR-136 2026-11-30 addendum (4): how long after staff's last message the assistant stays out of a chat.
            'takeover_hours' => ['required', 'integer', 'min:1', 'max:168'],
            // ADR-136 2026-12-26 addendum (8, 10): staff hours (Malaysia time, may cross midnight) and the handover.
            'staff_opens_at' => ['required', 'date_format:H:i'],
            'staff_closes_at' => ['required', 'date_format:H:i', 'different:staff_opens_at'],
            'handover_remind_minutes' => ['required', 'integer', 'min:5', 'max:720'],
            'handover_give_up_hours' => ['required', 'integer', 'min:1', 'max:168'],
            'handover_text_open' => ['required', 'string', 'max:500'],
            'handover_text_closed' => ['required', 'string', 'max:500'],
            'picture_text' => ['required', 'string', 'max:500'],
            'daily_cost_cap_sen' => ['required', 'integer', 'min:100', 'max:100000'],
            'live_min_drafts' => ['required', 'integer', 'min:1', 'max:1000'],
            'live_min_accuracy_pct' => ['required', 'integer', 'min:50', 'max:100'],
            // ADR-136 2026-11-23 addendum: how far back a should-have-handed-over still blocks Live.
            'live_handover_window_days' => ['required', 'integer', 'min:1', 'max:365'],
        ];
    }
}
