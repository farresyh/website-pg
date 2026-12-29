<?php

namespace App\Models;

use App\Services\Accounting\SettlementMatchType;
use App\Services\Payment\Charge;
use App\Support\MalaysiaTime;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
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

    /**
     * ADR-154 decision 15: per row, what the gateway paid in MYR for a foreign
     * charge less the MYR the books held for it. 0 for a MYR charge and for an
     * unmatched row (no book: all of it is processing). The one formula: the
     * Monthly Summary's FX line, the Reports FX card and the admin order
     * detail read it; the `llm_report_orders` view keeps a frozen copy that
     * `LlmReportViewParityTest` holds to it.
     */
    // Both columns are BIGINT UNSIGNED: MySQL refuses a negative difference (an FX loss) unless cast first (found 2026-12-18).
    public const FX_DIFFERENCE_SQL = "CASE WHEN charge_currency <> 'MYR' AND local_gross_sen IS NOT NULL THEN CAST(amount_sen AS SIGNED) - CAST(local_gross_sen AS SIGNED) ELSE 0 END";

    protected $fillable = [
        'gateway',
        'transaction_id',
        'payment_ref',
        'matched_type',
        'matched_id',
        'local_gross_sen',
        'local_fee_sen',
        'local_charge_currency',
        'local_charge_minor',
        'amount_sen',
        'charge_currency',
        'charge_amount_minor',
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
        'local_charge_minor' => 'integer',
        'amount_sen' => 'integer',
        'charge_amount_minor' => 'integer',
        'fee_sen' => 'integer',
        'reported_fee_sen' => 'integer',
        'net_amount_sen' => 'integer',
        'settled_on' => 'date:Y-m-d',
    ];

    /** Gross mismatch, for the admin screens (ADR-154 decision 15): they never compare amounts themselves. */
    protected $appends = ['gross_mismatch'];

    /**
     * What the payer was charged, in its own currency (ADR-154 decision 15).
     * `amount_sen` is what the gateway paid us for it in MYR; for a MYR
     * charge the two are the same.
     */
    public function charged(): Charge
    {
        return new Charge($this->charge_currency ?? 'MYR', $this->charge_amount_minor ?? $this->amount_sen);
    }

    /** The matched record's expected charge when this row was written; null for an unmatched row. */
    public function expectedCharge(): ?Charge
    {
        return $this->local_charge_currency === null ? null : new Charge($this->local_charge_currency, (int) $this->local_charge_minor);
    }

    /**
     * ADR-110 PR-B addendum (automatic reconciliation): the one check that
     * drives a settlement's `status`, read by the ingest, the accountant's
     * report and the admin screens. Charge against charge, never MYR
     * against MYR: a foreign row's MYR differs from its book by the
     * conversion, which is the FX line, not a mismatch (ADR-154 decision 15).
     * An unmatched row is never a mismatch; it is its own exception.
     */
    public function hasGrossMismatch(): bool
    {
        $expected = $this->expectedCharge();

        return $expected !== null && ! $expected->equals($this->charged());
    }

    public function getGrossMismatchAttribute(): bool
    {
        return $this->hasGrossMismatch();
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

    /**
     * ADR-022 2026-12-29 addendum, decision 2: rows whose order, membership or
     * top-up has another settled row, in this settlement or an earlier one.
     */
    public function scopeSettledTwice(Builder $query): Builder
    {
        return $query->whereNotNull('chip_settled_transactions.matched_id')->whereExists(fn ($q) => $q->from('chip_settled_transactions as other')
            ->whereColumn('other.matched_type', 'chip_settled_transactions.matched_type')
            ->whereColumn('other.matched_id', 'chip_settled_transactions.matched_id')
            ->whereColumn('other.id', '!=', 'chip_settled_transactions.id'));
    }

    /**
     * ADR-022 2026-12-10 addendum, decision 13: a row belongs to the range its
     * `settled_on` (the bank statement's KL date) falls in, so the books and
     * every report date a settled difference the same way.
     */
    public function scopeSettledIn(Builder $query, CarbonInterface $from, CarbonInterface $toExclusive): Builder
    {
        return $query
            ->where('settled_on', '>=', $from->copy()->setTimezone(MalaysiaTime::TIMEZONE)->toDateString())
            ->where('settled_on', '<', $toExclusive->copy()->setTimezone(MalaysiaTime::TIMEZONE)->toDateString());
    }

    /**
     * What the gateway paid in MYR for each of these orders and its FX
     * difference (ADR-154 decision 28), for the admin order detail and the
     * orders export. Summed, in case an order ever has more than one row.
     * An order with no settled row is absent.
     *
     * @param  list<int>  $orderIds
     * @return array<int, array{settled_sen: int, fx_sen: int}>
     */
    public static function forOrders(array $orderIds): array
    {
        return self::query()
            ->where('matched_type', SettlementMatchType::Order->value)
            ->whereIn('matched_id', $orderIds)
            ->groupBy('matched_id')
            ->selectRaw('matched_id, SUM(amount_sen) as settled_sen, SUM('.self::FX_DIFFERENCE_SQL.') as fx_sen')
            ->get()
            ->mapWithKeys(fn ($r) => [(int) $r->matched_id => ['settled_sen' => (int) $r->settled_sen, 'fx_sen' => (int) $r->fx_sen]])
            ->all();
    }

    public function paymentSettlement(): BelongsTo
    {
        return $this->belongsTo(PaymentSettlement::class);
    }
}
