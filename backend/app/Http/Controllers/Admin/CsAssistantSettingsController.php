<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\CsKnowledge\UpdateCsAssistantSettingsRequest;
use App\Models\CsAssistantSettings;
use App\Models\PlatformSettings;
use App\Services\CsAssistant\CsSpend;
use App\Services\Llm\ChatModels;
use App\Services\WhatsApp\WhatsAppGroupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** ADR-136 decision 33, super_admin only: the assistant's settings and what Live needs. */
class CsAssistantSettingsController extends Controller
{
    public function show(ChatModels $models, CsSpend $spend): JsonResponse
    {
        $settings = CsAssistantSettings::current();

        return response()->json([
            'data' => $settings->only([
                'mode', 'answer_model', 'reassure_minutes', 'handover_minutes', 'manual_handover_minutes',
                'burst_wait_seconds', 'takeover_hours',
                'staff_opens_at', 'staff_closes_at', 'handover_remind_minutes', 'handover_give_up_hours', 'handover_text_open', 'handover_text_closed', 'picture_text', 'daily_cost_cap_sen', 'cost_cap_tripped_at', 'failing_since', 'updated_at',
            ]) + ['categories_off' => $settings->categories_off ?? []],
            'models' => array_keys((array) config('services.cs_assistant.models')),
            'missing_keys' => $models->missingKeys([$settings->answer_model]),
            'spent_today_sen' => $spend->todaySen(),
        ]);
    }

    public function update(UpdateCsAssistantSettingsRequest $request, ChatModels $models, CsSpend $spend, WhatsAppGroupService $groups): JsonResponse
    {
        $data = $request->validated();

        DB::transaction(function () use ($request, $data, $groups, $models) {
            $settings = CsAssistantSettings::query()->lockForUpdate()->firstOrFail();

            if ($data['mode'] === CsAssistantSettings::MODE_LIVE && ! $settings->live()) {
                $this->assertMayGoLive($data, $groups, $models);
            }

            // Switching on (again) clears a tripped cap; the cap still applies to today's spend.
            if ($settings->mode === CsAssistantSettings::MODE_OFF && $data['mode'] !== CsAssistantSettings::MODE_OFF) {
                $data['cost_cap_tripped_at'] = null;
            }

            $settings->update($data + ['updated_by' => $request->user()->id]);
        });

        return $this->show($models, $spend);
    }

    /**
     * 2026-12-26 addendum, decision 9: Live needs somewhere to hand over to,
     * a model to ask and WhatsApp to send with. Without one of them customers
     * would meet silence.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertMayGoLive(array $data, WhatsAppGroupService $groups, ChatModels $models): void
    {
        $missing = match (true) {
            $groups->activeCsStaffGroup() === null => 'Link the CS Staff WhatsApp group (Handovers tab) before going Live.',
            ! $models->configured([$data['answer_model']]) => 'Not set on this server: '.implode(', ', $models->missingKeys([$data['answer_model']])).'.',
            ! PlatformSettings::current()->whatsapp_notifications_enabled => 'WhatsApp notifications are switched off in Settings, so no answer would be sent.',
            default => null,
        };

        if ($missing !== null) {
            throw ValidationException::withMessages(['mode' => [$missing]]);
        }
    }
}
