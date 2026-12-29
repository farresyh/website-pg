<?php

namespace App\Services\Accounting;

use App\Models\BudgetEnvelopePosting;
use App\Models\SupplierTransfer;
use Closure;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * ADR-083 2026-12-29 addendum, decisions 5 and 6: one real payment is one
 * record. Used by `BudgetEnvelopeService` and `SupplierFundingService`, inside
 * their transaction and after the lock that serialises their writes.
 */
final class PaymentRecordGuard
{
    /** A written reason must say something, as for missing proof. */
    public const MIN_REASON_LENGTH = AccountingEvidenceService::MIN_NOTE_LENGTH;

    /** A form's key in the shared column; the prefix keeps it apart from the keys the system writes itself. */
    public static function formKey(?string $uuid): ?string
    {
        return $uuid === null ? null : 'form:'.strtolower($uuid);
    }

    /**
     * The record this key already wrote, or null for a new key. The retry's own
     * copy of the file is dropped. A key that comes back with other details is refused.
     *
     * @template T of BudgetEnvelopePosting|SupplierTransfer
     *
     * @param  class-string<T>  $model
     * @param  Closure(T): bool  $same
     * @return ?T
     */
    public static function replay(string $model, ?string $key, ?string $storedPath, Closure $same, string $label): ?Model
    {
        $existing = $key === null ? null : $model::query()->where('idempotency_key', $key)->first();
        if ($existing === null) {
            return null;
        }
        if (! $same($existing)) {
            throw ValidationException::withMessages(['idempotency_key' => ["This form was already saved as {$label} #{$existing->id}, with other details. Check that record, then record any new payment again."]]);
        }
        if ($storedPath !== null) {
            rescue(fn () => Storage::disk(config('filesystems.accounting_disk'))->delete($storedPath), report: false);
        }

        return $existing;
    }

    /**
     * Refuses a record that looks like an earlier one until the admin writes why
     * both are real. Returns the reason to keep, null when nothing looked alike.
     *
     * @param  Builder  $alike  the live records with the same day, amount and party
     * @param  Builder  $sameReference  the live records whose reference may match
     */
    public static function reasonFor(Builder $alike, Builder $sameReference, ?string $referenceNo, ?string $reason, string $label): ?string
    {
        $reference = mb_strtolower(trim((string) $referenceNo));
        // Two bank references that differ are two payments; a missing one proves nothing.
        $candidate = $alike->when($reference !== '', fn (Builder $q) => $q->whereRaw("(COALESCE(TRIM(reference_no), '') = '' OR LOWER(TRIM(reference_no)) = ?)", [$reference]))->orderBy('id')->first()
            ?? ($reference === '' ? null : $sameReference->whereRaw('LOWER(TRIM(reference_no)) = ?', [$reference])->orderBy('id')->first());
        if ($candidate === null) {
            return null;
        }

        $reason = trim((string) $reason);
        if (mb_strlen($reason) < self::MIN_REASON_LENGTH) {
            throw ValidationException::withMessages(['duplicate_reason' => ["This looks like {$label} #{$candidate->id}, already recorded. If both payments are real, write why (at least ".self::MIN_REASON_LENGTH.' characters).']]);
        }

        return $reason;
    }
}
