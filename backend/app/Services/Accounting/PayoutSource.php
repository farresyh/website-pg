<?php

namespace App\Services\Accounting;

use Illuminate\Support\Carbon;

/**
 * ADR-022 2026-12-10 addendum: a gateway whose settlements come from its own
 * payouts API (settlement source "sync"). Gateway facts (endpoints, paging,
 * field names, amounts) live in the implementation; what is recorded, when
 * and on which date lives in `GatewayPayoutSyncService`.
 */
interface PayoutSource
{
    /** False when no credentials are set (tests, e2e): the gateway is then not synced. */
    public function isConfigured(): bool;

    /**
     * Every payout created on or after `$since`. Throws on any API failure.
     *
     * @return list<ReportedPayout>
     */
    public function payouts(Carbon $since): array;

    /**
     * Below this balance the gateway holds money by design and pays nothing
     * out (HitPay: RM5), so the late-settlement alert waits. 0 when the
     * gateway has no minimum (ADR-022 2026-12-11 Curlec addendum, decision 18).
     */
    public function payoutMinimumSen(): int;

    /** What the gateway holds for us and has not paid out (available and pending), in sen; null when it can't be read. */
    public function balanceSen(): ?int;

    /**
     * The payout's charges as settlement rows dated `$bookDate`, with the raw
     * pages as evidence. Throws `UnrecordablePayoutException` for a payout
     * that must not be recorded (a negative or foreign-currency line, no charge).
     */
    public function charges(string $externalId, Carbon $bookDate): PayoutCharges;
}
