<?php

namespace Database\Seeders\FinancialScenario;

use App\Services\Accounting\ParsedSettlementTransaction;
use App\Services\Accounting\PayoutCharges;
use App\Services\Accounting\PayoutSource;
use App\Services\Accounting\ReportedPayout;
use App\Services\Payment\Charge;
use Illuminate\Support\Carbon;

/**
 * HitPay's payouts API as the scenario scripts it (ADR-022 2026-12-10
 * addendum): every payout and its charges in memory, so the real sync,
 * Confirm and month close run on it.
 */
final class ScenarioPayoutSource implements PayoutSource
{
    /** @var array<string, ReportedPayout> */
    private array $payouts = [];

    /** @var array<string, list<array{id: string, ref: string, reference: string, amount_sen: int, fee_sen: int}>> */
    private array $charges = [];

    /** @param  list<array{id: string, ref: string, reference: string, amount_sen: int, fee_sen: int}>  $charges */
    public function add(ReportedPayout $payout, array $charges): void
    {
        $this->payouts[$payout->externalId] = $payout;
        $this->charges[$payout->externalId] = $charges;
    }

    public function markPaid(string $externalId): void
    {
        $p = $this->payouts[$externalId];
        $this->payouts[$externalId] = new ReportedPayout($p->externalId, $p->currency, $p->amountSen, 'paid', true, $p->arrivalDate, $p->createdAt);
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function payouts(Carbon $since): array
    {
        return array_values(array_filter($this->payouts, fn (ReportedPayout $p) => $p->createdAt->gte($since)));
    }

    /** As HitPay's. */
    public function isPaidStatus(string $status): bool
    {
        return $status === 'paid';
    }

    /** As HitPay's (RM5). */
    public function payoutMinimumSen(): int
    {
        return 500;
    }

    public function balanceSen(): ?int
    {
        return 0;
    }

    public function charges(string $externalId, Carbon $bookDate): PayoutCharges
    {
        return new PayoutCharges(array_map(fn (array $c) => new ParsedSettlementTransaction(
            transactionId: $c['id'],
            paymentRef: $c['ref'],
            referenceCode: $c['reference'],
            amountSen: $c['amount_sen'],
            feeSen: $c['fee_sen'],
            netAmountSen: $c['amount_sen'] - $c['fee_sen'],
            acquirer: 'touch_n_go',
            settledOn: $bookDate,
            charged: $c['charged'] ?? Charge::myr($c['amount_sen']),
        ), $this->charges[$externalId]), json_encode(['payout_id' => $externalId, 'charges' => $this->charges[$externalId]]));
    }
}
