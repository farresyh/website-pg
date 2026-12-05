<?php

namespace App\Models;

use App\Services\Accounting\SettlementMatchType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-110 PR-B addendum — one row per CHIP transaction actually
 * matched/recorded during a settlement `.xlsx` ingest. `transaction_id`
 * is the dedup key that makes a re-uploaded or date-overlapping file
 * safe — see the migration's own doc comment. ADR-022 2026-12-04
 * addendum, decision 24: every gateway's settled payments live here, keyed
 * `(gateway, transaction_id)`; `payment_ref` is our match key.
 */
class SettledTransaction extends Model
{
    // ADR-022 2026-12-05 review, decision 2: the class is neutral, the table keeps its name (a rename would break the release Forge still serves mid-deploy).
    protected $table = 'chip_settled_transactions';

    protected $fillable = [
        'gateway',
        'transaction_id',
        'payment_ref',
        'matched_type',
        'matched_id',
        'local_gross_sen',
        'local_fee_sen',
        'amount_sen',
        'fee_sen',
        'reported_fee_sen',
        'net_amount_sen',
        'acquirer',
        'settled_on',
        'payment_settlement_id',
    ];

    protected $casts = [
        'matched_type' => SettlementMatchType::class,
        'local_gross_sen' => 'integer',
        'local_fee_sen' => 'integer',
        'amount_sen' => 'integer',
        'fee_sen' => 'integer',
        'reported_fee_sen' => 'integer',
        'net_amount_sen' => 'integer',
        'settled_on' => 'date:Y-m-d',
    ];

    /**
     * ADR-110 PR-B addendum (automatic reconciliation) — the one check
     * that drives a settlement's `status`. `local_gross_sen` is null
     * for an unmatched row, which is never a "mismatch" in this sense
     * (it's a separate, already-surfaced exception category — an
     * unmatched transaction, not a disagreement between two records
     * that both exist).
     */
    public function hasGrossMismatch(): bool
    {
        return $this->local_gross_sen !== null && $this->local_gross_sen !== $this->amount_sen;
    }

    /**
     * Explicit resolution, never `morphTo()` (see this model's own
     * migration doc comment) — null when this transaction was settled
     * but never matched to a local record.
     */
    public function matchedRecord(): Order|MembershipCheckoutAttempt|WalletTopupAttempt|null
    {
        if ($this->matched_type === null || $this->matched_id === null) {
            return null;
        }

        return match ($this->matched_type) {
            SettlementMatchType::Order => Order::query()->find($this->matched_id),
            SettlementMatchType::MembershipCheckoutAttempt => MembershipCheckoutAttempt::query()->find($this->matched_id),
            SettlementMatchType::WalletTopupAttempt => WalletTopupAttempt::query()->find($this->matched_id),
        };
    }

    public function paymentSettlement(): BelongsTo
    {
        return $this->belongsTo(PaymentSettlement::class);
    }
}
