<?php

namespace App\Services\Accounting;

use App\Models\AccountingPeriodClose;
use App\Models\GatewayPayout;
use App\Models\PaymentGateway;
use App\Models\PaymentSettlement;
use App\Services\Payment\PaymentGatewayFactory;
use App\Support\MalaysiaTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-022 2026-12-10 addendum: the one way a synced gateway's payouts reach
 * the books. Triggered by the daily task, Sync now and the month close
 * (decisions 4 and 5); every trigger is the same idempotent `sync()`.
 *
 * - A payout is recorded once, through the settlement core, on its book
 *   date, and its dates never move afterwards (decision 1).
 * - Outside decision 3's window the book date is the gateway's
 *   `arrival_date`, recorded once the payout is paid (decision 2).
 * - Inside it, the founder's Confirm records it on the bank statement's
 *   date, paid or not (decision 3).
 */
final class GatewayPayoutSyncService
{
    /**
     * Decision 3's window: a payout created in month M whose `arrival_date` is
     * on or after M's last day minus this many days may be on the other
     * month's bank statement. Widen it if a payout ever lands outside.
     */
    public const BOUNDARY_DAYS = 2;

    /** How far back before the oldest open month the payouts list is read. */
    private const LOOKBACK_DAYS = 10;

    public function __construct(
        private readonly PaymentGatewayFactory $gateways,
        private readonly SettlementReconciliationService $settlements,
    ) {}

    /**
     * Gateways whose settlements come from their own payouts API and that
     * have credentials set.
     *
     * @return list<string>
     */
    public function syncedGateways(): array
    {
        return array_values(array_filter(
            array_column(array_filter($this->gateways->settlementGateways(), fn (array $g) => $g['settlement_source'] === 'sync'), 'key'),
            fn (string $gateway) => $this->gateways->payoutSource($gateway)?->isConfigured() === true,
        ));
    }

    /** Syncs every synced gateway; throws on the first API failure, so a broken sync is never silent (decision 5). */
    public function syncAll(): void
    {
        foreach ($this->syncedGateways() as $gateway) {
            $this->sync($gateway);
        }
    }

    /** @return array{seen: int, recorded: int} */
    public function sync(string $gateway): array
    {
        $source = $this->gateways->payoutSource($gateway) ?? throw new \LogicException("{$gateway} has no payout source.");

        return Cache::lock("gateway-payout-sync:{$gateway}", 600)->block(60, function () use ($gateway, $source) {
            $reported = $source->payouts($this->lookbackFrom());
            foreach ($reported as $payout) {
                GatewayPayout::query()->updateOrCreate(
                    ['gateway' => $gateway, 'external_id' => $payout->externalId],
                    [
                        'currency' => $payout->currency,
                        'amount_sen' => $payout->amountSen,
                        'status' => $payout->status,
                        'arrival_date' => $payout->arrivalDate?->toDateString(),
                        'gateway_created_at' => $payout->createdAt->copy()->utc(),
                    ],
                );
            }

            $recorded = 0;
            $paidIds = array_map(fn (ReportedPayout $p) => $p->externalId, array_filter($reported, fn (ReportedPayout $p) => $p->isPaid));
            $due = GatewayPayout::query()->where('gateway', $gateway)->whereNull('payment_settlement_id')->whereIn('external_id', $paidIds)->get();
            foreach ($due as $payout) {
                if (self::needsBankDate($payout)) {
                    continue;
                }
                if ($this->record($source, $payout, $payout->arrival_date, bankCreditedOn: null, adminUserId: null, throwUnrecordable: false)) {
                    $recorded++;
                }
            }

            $state = PaymentGateway::query()->firstOrNew(['gateway_key' => $gateway]);
            $state->api_config ??= [];
            $state->fill(['last_synced_at' => now(), 'last_sync_balance_sen' => $source->balanceSen()])->save();

            return ['seen' => count($reported), 'recorded' => $recorded];
        });
    }

    /**
     * Decision 3: the founder records a boundary payout on the date it is on
     * the bank statement, whatever its status says.
     */
    public function confirmBankDate(GatewayPayout $payout, Carbon $bankDate, int $adminUserId): void
    {
        if ($payout->payment_settlement_id !== null) {
            throw ValidationException::withMessages(['bank_date' => ['This payout is already recorded.']]);
        }
        if (! self::needsBankDate($payout)) {
            throw ValidationException::withMessages(['bank_date' => ['This payout is recorded by the sync on its arrival date; it needs no bank date.']]);
        }
        $created = $payout->gateway_created_at->copy()->setTimezone(MalaysiaTime::TIMEZONE)->startOfDay();
        $latest = ($payout->arrival_date ?? $created)->copy()->addDays(7);
        if ($bankDate->lt($created) || $bankDate->gt($latest)) {
            throw ValidationException::withMessages(['bank_date' => [sprintf('The bank date must be between %s and %s.', $created->toDateString(), $latest->toDateString())]]);
        }

        $source = $this->gateways->payoutSource($payout->gateway) ?? throw new \LogicException("{$payout->gateway} has no payout source.");
        Cache::lock("gateway-payout-sync:{$payout->gateway}", 600)->block(60, fn () => $this->record($source, $payout, $bankDate, $bankDate, $adminUserId, throwUnrecordable: true));
    }

    /**
     * Decision 3's window, from the payout's own dates: created in month M,
     * arriving on or after M's last day less `BOUNDARY_DAYS`.
     */
    public static function needsBankDate(GatewayPayout $payout): bool
    {
        if ($payout->arrival_date === null) {
            return true;
        }
        $monthEnd = $payout->gateway_created_at->copy()->setTimezone(MalaysiaTime::TIMEZONE)->endOfMonth()->startOfDay();

        return $payout->arrival_date->toDateString() >= $monthEnd->subDays(self::BOUNDARY_DAYS)->toDateString();
    }

    /**
     * ADR-022 2026-12-11 Curlec addendum, decision 19: the "sync" gateways
     * whose settlements nothing can record yet (no payout source bound, or
     * none configured), each with its payments paid before `$toExclusive` and
     * not settled. A month cannot close over them, and the daily check says so.
     *
     * @return array<string, int> gateway => count of those payments, only where there are some
     */
    public function unreadableBefore(Carbon $toExclusive): array
    {
        $readable = $this->syncedGateways();
        $unreadable = [];
        foreach ($this->gateways->settlementGateways() as $g) {
            if ($g['settlement_source'] !== 'sync' || in_array($g['key'], $readable, true)) {
                continue;
            }
            $count = $this->settlements->paidButNotSettledBefore($toExclusive, $g['key'])->count();
            if ($count > 0) {
                $unreadable[$g['key']] = $count;
            }
        }

        return $unreadable;
    }

    /**
     * Decision 4a: payouts created before `$toExclusive` that are not recorded.
     *
     * @return Collection<int, GatewayPayout>
     */
    public function unrecordedBefore(Carbon $toExclusive): Collection
    {
        return GatewayPayout::query()
            ->whereIn('gateway', $this->syncedGateways())
            ->whereNull('payment_settlement_id')
            ->where('gateway_created_at', '<', $toExclusive->copy()->utc())
            ->orderBy('gateway_created_at')
            ->get();
    }

    /**
     * Decision 10's payout lines for the late-settlement email: a payout not
     * paid two working days after its arrival date, one recorded whose status has
     * since left paid (alert only, never reversed), one that can't be recorded.
     *
     * @return list<string>
     */
    public function attentionLines(): array
    {
        $lines = [];
        foreach ($this->unreadableBefore(now()) as $gateway => $count) {
            $lines[] = sprintf('%s: %d paid payment(s) whose settlements cannot be read yet (no settlement sync for this gateway). A month with them cannot close.', MonthEndPackLabels::gatewayName($gateway), $count);
        }
        $today = Carbon::now(MalaysiaTime::TIMEZONE)->toDateString();
        $payouts = GatewayPayout::query()->whereIn('gateway', $this->syncedGateways())->orderBy('gateway_created_at')->get();
        $short = PaymentSettlement::query()->whereIn('id', $payouts->pluck('payment_settlement_id')->filter())->where('adjustment_sen', '<', 0)->whereNull('accepted_at')->get()->keyBy('id');
        foreach ($payouts as $payout) {
            $name = MonthEndPackLabels::gatewayName($payout->gateway).' payout '.$payout->external_id.' (RM'.number_format(($payout->amount_sen ?? 0) / 100, 2).')';
            if ($payout->unrecordable_reason !== null && $payout->payment_settlement_id === null) {
                $lines[] = "{$name} can't be recorded: {$payout->unrecordable_reason}";
            } elseif ($payout->payment_settlement_id !== null && ! $this->isPaid($payout)) {
                $lines[] = "{$name} is recorded but its status is now '{$payout->status}': check whether the bank returned it.";
            } elseif ($payout->payment_settlement_id === null && ! $this->isPaid($payout) && $payout->arrival_date !== null && $payout->arrival_date->copy()->addWeekdays(2)->toDateString() < $today) {
                // Weekdays: banks pay out on working days (2026-12-12). A weekday public holiday can still alert early.
                $lines[] = "{$name} is still '{$payout->status}' two working days after its arrival date {$payout->arrival_date->toDateString()}.";
            } elseif (($settlement = $short->get($payout->payment_settlement_id)) !== null) {
                // ADR-154 2026-12-15 PR 5 addendum, point 6: a payout short of its charges is a refund or deduction at the
                // gateway. No refund is made from a gateway's dashboard: the order may already hold a compensation voucher.
                $lines[] = sprintf('%s paid RM%s less than its charges: a refund or deduction at the gateway? Check the payout\'s charges before compensating any of its orders, then accept the variance.', $name, number_format(-$settlement->adjustment_sen / 100, 2));
            }
        }

        return $lines;
    }

    /** Whether a stored payout's status means paid, in its own gateway's words. */
    public function isPaid(GatewayPayout $payout): bool
    {
        return $this->gateways->payoutSource($payout->gateway)?->isPaidStatus($payout->status) ?? false;
    }

    private function record(PayoutSource $source, GatewayPayout $payout, Carbon $bookDate, ?Carbon $bankCreditedOn, ?int $adminUserId, bool $throwUnrecordable): bool
    {
        try {
            if ($payout->currency !== 'MYR') {
                throw new UnrecordablePayoutException("The payout is in {$payout->currency}, not MYR.");
            }
            if ($payout->amount_sen === null) {
                throw new UnrecordablePayoutException('The payout amount is negative or unreadable.');
            }
            $charges = $source->charges($payout->external_id, $bookDate);
        } catch (UnrecordablePayoutException $e) {
            $payout->update(['unrecordable_reason' => $e->getMessage()]);
            if ($throwUnrecordable) {
                throw ValidationException::withMessages(['bank_date' => [$e->getMessage().' It cannot be recorded; ask the gateway.']]);
            }

            return false;
        }

        // The 2026-12-05 correction: our own reference is the fallback when a charge has no request id.
        $transactions = array_map(fn (ParsedSettlementTransaction $t) => $t->paymentRef !== '' ? $t : $t->withPaymentRef(
            $this->settlements->paymentRefForReference($payout->gateway, (string) $t->referenceCode) ?? (string) ($t->referenceCode ?: $t->transactionId),
        ), $charges->transactions);

        $parsed = new ParsedSettlementFile(
            dateFrom: $bookDate,
            dateTo: $bookDate,
            fileGrossSen: array_sum(array_map(fn ($t) => $t->amountSen, $transactions)),
            fileFeeSen: array_sum(array_map(fn ($t) => $t->feeSen, $transactions)),
            fileNetSen: $payout->amount_sen,
            transactions: $transactions,
        );

        try {
            return $this->store($payout, $parsed, $charges, $bankCreditedOn, $adminUserId);
        } catch (PayoutAlreadyRecordedException) {
            return false;
        } catch (ValidationException $e) {
            // A payout dated in a closed month (or any refusal by the core): kept with its reason and alerted, never a failed sync.
            if ($throwUnrecordable) {
                throw $e;
            }
            $payout->update(['unrecordable_reason' => collect($e->errors())->flatten()->first()]);

            return false;
        }
    }

    private function store(GatewayPayout $payout, ParsedSettlementFile $parsed, PayoutCharges $charges, ?Carbon $bankCreditedOn, ?int $adminUserId): bool
    {
        $filename = "{$payout->gateway}-payout-{$payout->external_id}.json";

        return AccountingFileStore::storeContentThen($charges->rawJson, $filename, config('filesystems.accounting_disk'), "accounting/{$payout->gateway}-payouts", $parsed->dateTo, function (string $path) use ($payout, $parsed, $filename, $charges, $bankCreditedOn, $adminUserId) {
            return DB::transaction(function () use ($payout, $parsed, $filename, $path, $charges, $bankCreditedOn, $adminUserId) {
                $locked = GatewayPayout::query()->whereKey($payout->id)->lockForUpdate()->firstOrFail();
                if ($locked->payment_settlement_id !== null) {
                    throw new PayoutAlreadyRecordedException;
                }
                $outcome = $this->settlements->record($payout->gateway, $parsed, [
                    'original_filename' => $filename,
                    'file_path' => $path,
                    'file_sha256' => hash('sha256', $charges->rawJson),
                    'currency' => $payout->currency,
                    'arrival_date' => $payout->arrival_date?->toDateString(),
                    'bank_credited_on' => $bankCreditedOn?->toDateString(),
                ], $adminUserId);
                $locked->update(['payment_settlement_id' => $outcome['settlement']->id, 'unrecordable_reason' => null]);

                return true;
            });
        });
    }

    /** The first day of the oldest open month, less a margin; a payout created before it can't change an open month. */
    private function lookbackFrom(): Carbon
    {
        $latestClose = AccountingPeriodClose::query()->active()->max('period_month');
        $oldestOpen = $latestClose === null
            ? Carbon::now(MalaysiaTime::TIMEZONE)->subYear()->startOfMonth()
            : Carbon::parse((string) $latestClose, MalaysiaTime::TIMEZONE)->addMonthNoOverflow()->startOfMonth();

        return $oldestOpen->subDays(self::LOOKBACK_DAYS);
    }
}
