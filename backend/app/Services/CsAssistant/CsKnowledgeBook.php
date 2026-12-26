<?php

namespace App\Services\CsAssistant;

use App\Models\Affiliate;
use App\Models\CsKnowledgeEntry;

/**
 * ADR-136 decision 17 and the 2026-11-30 addendum (1, 2, 5): the approved
 * knowledge the assistant may use for one brand, as the model reads it. The
 * answerer writes from it; the judge reads the same text to tell a knowledge
 * gap from a question the assistant should have answered.
 */
final class CsKnowledgeBook
{
    public function __construct(private readonly CsTextCheck $check) {}

    /**
     * An unknown brand (null) reads the entries for every brand, and the
     * primary's partner entries: the reseller programme is the platform's, not
     * one store's (2026-12-26 addendum, 13).
     */
    public function text(?int $brandId): string
    {
        // ponytail: every entry rides in the prompt; past ~150 entries (~20K tokens) add retrieval (decision 17).
        $text = CsKnowledgeEntry::query()
            ->where('status', CsKnowledgeEntry::STATUS_APPROVED)
            ->where(fn ($q) => $q->whereNull('affiliate_id')->when(
                $brandId === null,
                fn ($q) => $q->orWhere(fn ($q) => $q->where('category', 'partner')->where('affiliate_id', Affiliate::primary()->id)),
                fn ($q) => $q->orWhere('affiliate_id', $brandId),
            ))
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', today()))
            ->with('game:id,name')
            ->orderBy('id')
            ->get()
            ->filter(fn (CsKnowledgeEntry $e) => $this->check->entryProblems($e) === [])
            ->map(fn (CsKnowledgeEntry $e) => "[entry {$e->id}] category: {$e->category}".($e->game ? "; game: {$e->game->name}" : '')
                ."\nCustomers ask: ".implode(' | ', $e->questions)
                ."\nApproved answer: {$e->answer}")
            ->implode("\n\n");

        return $text === '' ? '(none yet)' : $text;
    }
}
