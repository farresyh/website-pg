<?php

namespace App\Services\Accounting;

use Illuminate\Support\Carbon;

/** One payout as its gateway reports it (ADR-022 2026-12-10 addendum). */
final class ReportedPayout
{
    public function __construct(
        public readonly string $externalId,
        public readonly string $currency,
        public readonly ?int $amountSen,
        public readonly string $status,
        public readonly bool $isPaid,
        public readonly ?Carbon $arrivalDate,
        public readonly Carbon $createdAt,
    ) {}
}
