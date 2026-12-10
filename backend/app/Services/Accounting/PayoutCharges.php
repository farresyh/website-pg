<?php

namespace App\Services\Accounting;

/** A payout's charges as settlement rows, and the raw API pages they came from (the evidence). */
final class PayoutCharges
{
    /** @param  list<ParsedSettlementTransaction>  $transactions */
    public function __construct(
        public readonly array $transactions,
        public readonly string $rawJson,
    ) {}
}
