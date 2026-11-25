<?php

namespace App\Models;

use App\Services\Accounting\EvidenceSubject;
use Illuminate\Database\Eloquent\Model;

/**
 * ADR-083 2026-11-25 addendum, decision 6: a proof file or a written reason
 * added to a record that moved real money. Written only by
 * `AccountingEvidenceService::add()`; append-only, like the records it
 * stands beside.
 */
class AccountingEvidence extends Model
{
    const UPDATED_AT = null;

    protected $table = 'accounting_evidence';

    protected $fillable = ['subject_type', 'subject_id', 'path', 'original_name', 'note', 'created_by'];

    protected $casts = [
        'subject_type' => EvidenceSubject::class,
        'subject_id' => 'integer',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('AccountingEvidence rows are append-only — add another row instead.'));
        static::deleting(fn () => throw new \LogicException('AccountingEvidence rows are append-only — they cannot be deleted.'));
    }
}
