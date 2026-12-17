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
     * Whether a payout `status` as the gateway words it means the money has
     * left for the bank (HitPay `paid`, Curlec `processed`). Every reader of a
     * stored payout's status asks this, never a literal.
     */
    public function isPaidStatus(string $status): bool;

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
     * pages as evidence.
     *
     * ADR-154 decision 15, the contract for every gateway: each row's amount,
     * fee and net are the MYR the gateway settles, and its `charged` is what
     * the payer paid, in that currency. A charge the gateway cannot give its
     * MYR settlement for is never guessed: throw `UnrecordablePayoutException`
     * (also for a negative line or a payout with no charge). An API failure
     * throws `RuntimeException`, so the sync fails and retries. A payout that
     * settles in another currency is refused by `GatewayPayoutSyncService`.
     */
    public function charges(string $externalId, Carbon $bookDate): PayoutCharges;
}
