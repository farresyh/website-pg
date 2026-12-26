<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\CsKnowledge\MarkCsAnswerRequest;
use App\Models\CsBotDraft;
use App\Models\CsKnowledgeEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * ADR-136 2026-12-26 addendum, PR 3, super_admin only: what the assistant
 * decided for each question and what the customer got, with the founder's
 * "wrong answer" mark. The marks are what the knowledge review starts from,
 * and what says a topic should be switched off.
 */
class CsAnswersController extends Controller
{
    private const SUMMARY_DAYS = 30;

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'category' => ['nullable', Rule::in(CsKnowledgeEntry::CATEGORIES)],
            'show' => ['nullable', Rule::in(['answered', 'handed_over', 'wrong'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $page = CsBotDraft::query()
            ->with(['affiliate:id,business_name', 'notification:id,status'])
            ->when($request->query('category'), fn ($q, $c) => $q->where('category', $c))
            ->when($request->query('show'), fn ($q, $show) => match ($show) {
                'answered' => $q->whereNotNull('customer_notification_id')->whereNull('cs_handover_id'),
                'handed_over' => $q->whereNotNull('cs_handover_id'),
                default => $q->whereNotNull('marked_wrong_at'),
            })
            ->latest('id')
            ->paginate(25);

        return response()->json([
            'data' => collect($page->items())->map(fn (CsBotDraft $d) => $d->only([
                'id', 'question', 'order_numbers', 'asked_at', 'action', 'reply', 'handover_reason', 'category', 'entry_ids', 'violations', 'error', 'marked_wrong_at',
            ]) + ['brand' => $d->affiliate?->business_name, 'outcome' => $d->outcome()]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'topics' => $this->topics(),
        ]);
    }

    public function mark(MarkCsAnswerRequest $request, CsBotDraft $draft): JsonResponse
    {
        $wrong = $request->boolean('wrong');
        $draft->update(['marked_wrong_at' => $wrong ? now() : null, 'marked_wrong_by' => $wrong ? $request->user()->id : null]);

        return response()->json($draft->only(['id', 'marked_wrong_at']));
    }

    /** @return Collection<int, array{category: string, answered: int, handed_over: int, wrong: int}> the last 30 days, every topic */
    private function topics(): Collection
    {
        $rows = CsBotDraft::query()
            ->where('created_at', '>=', now()->subDays(self::SUMMARY_DAYS))
            ->selectRaw('category, sum(case when customer_notification_id is not null and cs_handover_id is null then 1 else 0 end) as answered, count(cs_handover_id) as handed_over, count(marked_wrong_at) as wrong')
            ->groupBy('category')
            ->toBase()->get()->keyBy('category');

        return collect(CsKnowledgeEntry::CATEGORIES)->map(fn (string $c) => [
            'category' => $c,
            'answered' => (int) ($rows[$c]->answered ?? 0),
            'handed_over' => (int) ($rows[$c]->handed_over ?? 0),
            'wrong' => (int) ($rows[$c]->wrong ?? 0),
        ]);
    }
}
