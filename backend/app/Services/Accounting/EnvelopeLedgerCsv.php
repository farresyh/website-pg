<?php

namespace App\Services\Accounting;

use App\Models\BudgetEnvelopeEntry;
use App\Models\BudgetEnvelopePosting;
use App\Support\Csv;
use App\Support\MalaysiaTime;

/**
 * The Envelope Ledger as CSV, one row per envelope line: the admin download
 * and the month-end pack write it here (ADR-083 2026-11-25 addendum). Dates
 * are Kuala Lumpur days (`from`/`to` inclusive, either may be null).
 */
final class EnvelopeLedgerCsv
{
    public static function make(?string $from, ?string $to): string
    {
        $entries = BudgetEnvelopeEntry::query()
            ->whereHas('posting', fn ($q) => $q
                ->when($from, fn ($q) => $q->whereDate('transaction_date', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('transaction_date', '<=', $to)))
            // The reversal is loaded without a date scope, so "Voided" stays
            // right even when the void falls outside the exported range.
            ->with(['budgetEnvelope', 'posting.createdBy', 'posting.reversal:id,reverses_posting_id'])
            ->orderBy('budget_envelope_posting_id')
            ->orderBy('id')
            ->get();

        return Csv::toString(
            ['Posting', 'Transaction Date', 'Recorded At (Kuala Lumpur)', 'Type', 'Envelope', 'Amount (RM)', 'Description', 'Counterparty', 'Fund Type', 'Expense Category', 'Reference', 'Recorded By', 'Has Receipt', 'Status', 'Second Payment Reason'],
            $entries->map(function (BudgetEnvelopeEntry $entry) {
                $posting = $entry->posting;

                return [
                    $posting->id,
                    $posting->transaction_date->toDateString(),
                    $posting->created_at->copy()->setTimezone(MalaysiaTime::TIMEZONE)->format('Y-m-d H:i'),
                    $posting->type->label(),
                    $entry->budgetEnvelope->name,
                    Csv::rm($entry->amount_sen),
                    $posting->description,
                    $posting->counterparty?->label() ?? '',
                    $posting->fund_type?->label() ?? '',
                    $posting->expense_category?->label() ?? '',
                    $posting->reference_no ?? '',
                    $posting->createdBy?->name ?? '',
                    $posting->receipt_path !== null ? 'Yes' : 'No',
                    self::status($posting),
                    $posting->duplicate_reason ?? '',
                ];
            }),
        );
    }

    private static function status(BudgetEnvelopePosting $posting): string
    {
        return match (true) {
            $posting->reverses_posting_id !== null => 'Void reversal',
            $posting->reversal !== null => 'Voided',
            default => 'Active',
        };
    }
}
