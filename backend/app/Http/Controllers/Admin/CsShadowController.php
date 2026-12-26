<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\CsKnowledge\GradeCsBotDraftRequest;
use App\Http\Requests\CsKnowledge\UpdateCsAssistantSettingsRequest;
use App\Models\CsAssistantSettings;
use App\Models\CsBotDraft;
use App\Models\CsKnowledgeEntry;
use App\Models\PlatformSettings;
use App\Services\CsAssistant\CsLiveGate;
use App\Services\CsAssistant\Shadow\CsSpend;
use App\Services\Llm\ChatModels;
use App\Services\WhatsApp\WhatsAppGroupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * ADR-136 PR 3b, super_admin only: the assistant's settings (decision 33),
 * the Shadow drafts beside staff's replies with their grades (decision 18),
 * and per-category accuracy with decision 27's "ready for Live" mark.
 */
class CsShadowController extends Controller
{
    public function settings(ChatModels $models, CsSpend $spend): JsonResponse
    {
        $settings = CsAssistantSettings::current();

        return response()->json([
            'data' => $settings->only([
                'mode', 'answer_model', 'judge_model', 'reassure_minutes', 'handover_minutes', 'manual_handover_minutes',
                'burst_wait_seconds', 'takeover_hours',
                'staff_opens_at', 'staff_closes_at', 'handover_remind_minutes', 'handover_give_up_hours', 'handover_text_open', 'handover_text_closed', 'picture_text', 'daily_cost_cap_sen', 'live_min_drafts', 'live_min_accuracy_pct', 'live_handover_window_days', 'cost_cap_tripped_at', 'updated_at',
            ]) + ['categories_off' => $settings->categories_off ?? []],
            'models' => array_keys((array) config('services.cs_assistant.models')),
            'missing_keys' => $models->missingKeys([$settings->answer_model, $settings->judge_model]),
            'spent_today_sen' => $spend->todaySen(),
        ]);
    }

    public function updateSettings(UpdateCsAssistantSettingsRequest $request, ChatModels $models, CsSpend $spend, WhatsAppGroupService $groups): JsonResponse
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

        return $this->settings($models, $spend);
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

    public function drafts(Request $request): JsonResponse
    {
        $request->validate([
            'category' => ['nullable', Rule::in(CsKnowledgeEntry::CATEGORIES)],
            'grade' => ['nullable', Rule::in([...CsBotDraft::GRADES, 'ungraded', 'no_staff_answer'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $page = CsBotDraft::query()
            ->with(['affiliate:id,business_name'])
            ->when($request->query('category'), fn ($q, $c) => $q->where('category', $c))
            ->when($request->query('grade'), fn ($q, $g) => match ($g) {
                'ungraded' => $q->whereNull('judged_at'),
                'no_staff_answer' => $q->whereNotNull('judged_at')->whereNull('grade')->whereNull('admin_grade'),
                default => $q->where(fn ($q) => $q->where('admin_grade', $g)->orWhere(fn ($q) => $q->whereNull('admin_grade')->where('grade', $g))),
            })
            ->latest('id')
            ->paginate(25);

        return response()->json([
            'data' => collect($page->items())->map(fn (CsBotDraft $d) => $d->only([
                'id', 'question', 'order_numbers', 'asked_at', 'model', 'action', 'reply', 'handover_reason', 'category', 'entry_ids',
                'violations', 'error', 'staff_answer', 'grade', 'grade_note', 'judged_at', 'admin_grade',
            ]) + ['brand' => $d->affiliate?->business_name, 'final_grade' => $d->finalGrade()]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function grade(GradeCsBotDraftRequest $request, CsBotDraft $draft): JsonResponse
    {
        $draft->update(['admin_grade' => $request->validated('grade'), 'graded_by' => $request->user()->id]);

        return response()->json(['id' => $draft->id, 'admin_grade' => $draft->admin_grade, 'final_grade' => $draft->finalGrade()]);
    }

    /** Decision 27: per category, how many graded drafts and how many right; ready only marks, never switches. */
    public function accuracy(CsLiveGate $gate): JsonResponse
    {
        return response()->json(['data' => $gate->report()]);
    }
}
