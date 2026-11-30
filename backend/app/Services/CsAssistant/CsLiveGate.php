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
 * Only drafts Live would have sent count: a draft asked while staff had the
 * chat (CsTakeover) is left out, and so is one graded "unclear" or
 * "knowledge_gap" (2026-11-30 addendum, 4 and 5). A category is ready with at
 * least `live_min_drafts` counted drafts, at least `live_min_accuracy_pct`
 * right, and neither a "should have handed over" nor a reply-guard hit among
 * the drafts asked in the last `live_handover_window_days` (2026-11-23
 * addendum; 2026-11-30 addendum, 6). Count and accuracy are all-time. The
 * admin's grade overrules the judge's.
 */
final class CsLiveGate
{
    /**
     * @return list<array{category: string, graded: int, right: int, accuracy_pct: ?int, should_have_handed_over: int, should_have_handed_over_recent: int, guard_hits: int, knowledge_gaps: int, ready: bool}>
     */
    public function report(): array
    {
        $settings = CsAssistantSettings::current();
        $windowStart = CarbonImmutable::now()->subDays($settings->live_handover_window_days);

        // ponytail: one takeover query per graded draft (hundreds today); batch per chat if the table gets slow.
        $drafts = CsBotDraft::query()
            ->whereNotNull('category')
            ->where(fn ($q) => $q->whereNotNull('admin_grade')->orWhereNotNull('grade'))
            ->get(['category', 'chat_hash', 'grade', 'admin_grade', 'violations', 'asked_at'])
            ->reject(fn (CsBotDraft $d) => CsTakeover::at($d->chat_hash, $d->asked_at));

        $graded = $drafts->reject(fn (CsBotDraft $d) => in_array($d->finalGrade(), CsBotDraft::NOT_COUNTED, true));
        $recent = fn (CsBotDraft $d) => $d->asked_at->greaterThanOrEqualTo($windowStart);

        return collect(CsKnowledgeEntry::CATEGORIES)->map(function (string $category) use ($graded, $drafts, $settings, $recent) {
            $inCategory = $graded->where('category', $category);
            $total = $inCategory->count();
            $right = $inCategory->filter(fn (CsBotDraft $d) => in_array($d->finalGrade(), CsBotDraft::RIGHT, true))->count();
            $missed = $inCategory->filter(fn (CsBotDraft $d) => $d->finalGrade() === 'should_have_handed_over');
            $missedRecent = $missed->filter($recent)->count();
            $guardHits = $inCategory->filter(fn (CsBotDraft $d) => ! empty($d->violations))->filter($recent)->count();
            $pct = $total === 0 ? null : (int) floor($right * 100 / $total);

            return [
                'category' => $category,
                'graded' => $total,
                'right' => $right,
                'accuracy_pct' => $pct,
                'should_have_handed_over' => $missed->count(),
                'should_have_handed_over_recent' => $missedRecent,
                'guard_hits' => $guardHits,
                'knowledge_gaps' => $drafts->where('category', $category)->filter(fn (CsBotDraft $d) => $d->finalGrade() === 'knowledge_gap')->count(),
                'ready' => $total >= $settings->live_min_drafts && $pct >= $settings->live_min_accuracy_pct && $missedRecent === 0 && $guardHits === 0,
            ];
        })->values()->all();
    }
}
