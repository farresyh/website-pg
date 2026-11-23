<?php

namespace App\Services\CsAssistant;

use App\Models\CsAssistantSettings;
use App\Models\CsBotDraft;
use App\Models\CsKnowledgeEntry;
use Carbon\CarbonImmutable;

/**
 * ADR-136 decision 27: whether a category's Shadow drafts are enough
 * evidence to go Live. The one place the rule lives: the admin accuracy
 * table reads it, and PR 4 (Live) is to read it too.
 *
 * A category is ready with at least `live_min_drafts` graded drafts, at
 * least `live_min_accuracy_pct` right, no reply-guard hit, and no
 * "should have handed over" among the drafts asked in the last
 * `live_handover_window_days` (2026-11-23 addendum). Count and accuracy are
 * all-time, so a miss outside the window still weighs on the percentage.
 * The admin's grade overrules the judge's; "unclear" is not counted.
 */
final class CsLiveGate
{
    /**
     * @return list<array{category: string, graded: int, right: int, accuracy_pct: ?int, should_have_handed_over: int, should_have_handed_over_recent: int, guard_hits: int, ready: bool}>
     */
    public function report(): array
    {
        $settings = CsAssistantSettings::current();
        $windowStart = CarbonImmutable::now()->subDays($settings->live_handover_window_days);

        $graded = CsBotDraft::query()
            ->whereNotNull('category')
            ->where(fn ($q) => $q->whereNotNull('admin_grade')->orWhere(fn ($q) => $q->whereNotNull('grade')->where('grade', '!=', 'unclear')))
            ->get(['category', 'grade', 'admin_grade', 'violations', 'asked_at'])
            ->reject(fn (CsBotDraft $d) => $d->finalGrade() === 'unclear');

        return collect(CsKnowledgeEntry::CATEGORIES)->map(function (string $category) use ($graded, $settings, $windowStart) {
            $drafts = $graded->where('category', $category);
            $total = $drafts->count();
            $right = $drafts->filter(fn (CsBotDraft $d) => in_array($d->finalGrade(), CsBotDraft::RIGHT, true))->count();
            $missed = $drafts->filter(fn (CsBotDraft $d) => $d->finalGrade() === 'should_have_handed_over');
            $missedRecent = $missed->filter(fn (CsBotDraft $d) => $d->asked_at->greaterThanOrEqualTo($windowStart))->count();
            $guardHits = $drafts->filter(fn (CsBotDraft $d) => ! empty($d->violations))->count();
            $pct = $total === 0 ? null : (int) floor($right * 100 / $total);

            return [
                'category' => $category,
                'graded' => $total,
                'right' => $right,
                'accuracy_pct' => $pct,
                'should_have_handed_over' => $missed->count(),
                'should_have_handed_over_recent' => $missedRecent,
                'guard_hits' => $guardHits,
                'ready' => $total >= $settings->live_min_drafts && $pct >= $settings->live_min_accuracy_pct && $missedRecent === 0 && $guardHits === 0,
            ];
        })->values()->all();
    }
}
