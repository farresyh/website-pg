<?php

namespace App\Services\Accounting;

use App\Models\SupplierLedgerEntry;
use App\Models\SupplierTransfer;
use App\Support\Keyset;
use App\Support\MalaysiaTime;
use Illuminate\Support\Carbon;

/**
 * ADR-083 2026-10-25 addendum (§16 item 132): a prepaid supplier's
 * deposits as a moving (perpetual) weighted average, IAS 2 / MPERS 13. The
 * pool holds the units left and their ringgit cost in sen: a deposit adds
 * its net units and its `amount_myr_sent + fee_myr` (ADR-134 decision 3),
 * and any other row takes `round(units × average)` at the average set by
 * the last deposit or adjustment (ADR-134 decision 2), so Σ costs taken +
 * the pool = Σ ringgit sent, to the sen, and a drawdown costs exactly what
 * `LandedCostRate` charged its order at delivery.
 *
 * Replayed on every read, never stored, so a transfer recorded late,
 * corrected or voided in an open month re-costs only open months
 * (`AccountingPeriod::assertOpen` keeps closed ones still).
 */
final class MovingAveragePool
{
    /** The pool opens at the start of this KL day; before it, the cumulative average (`weightedAverageRate()`) stands. */
    public const OPENS_ON = '2026-10-01';

    /** The opening is valued at this day's cumulative average, as September's close valued the balance. */
    public const OPENING_DAY = '2026-09-30';

    /**
     * @param  list<array{0: string, 1: int, 2: ?float}>  $averages  each average and the row that set it (its instant and ledger entry id, 0 for a deposit), oldest first
     * @param  ?float  $average  sen per unit set by the last deposit or adjustment; null before any (ADR-134 decision 2)
     */
    private function __construct(
        private readonly array $averages,
        public readonly float $units,
        public readonly int $sen,
        public readonly ?float $average,
    ) {}

    /** One unit count at an average, the same rounding for the pool and for an order's landed cost. */
    public static function costAt(float $units, float $average): int
    {
        return (int) round($units * $average);
    }

    public static function opensAt(): Carbon
    {
        return Carbon::parse(self::OPENS_ON, MalaysiaTime::TIMEZONE)->utc();
    }

    /** @param  ?Carbon  $until  replay only what happened before this instant (a month end); null for everything */
    public static function replay(int $supplierId, FundedCostOfSales $rates, ?Carbon $until = null): self
    {
        $opens = self::opensAt()->toDateTimeString();
        $until = $until?->copy()->utc();
        $dayStart = fn (SupplierTransfer $t) => Carbon::parse($t->transferred_on->toDateString(), MalaysiaTime::TIMEZONE)->utc();

        $transfers = SupplierTransfer::query()->where('supplier_id', $supplierId)->get();
        $voided = $transfers->whereNotNull('voided_at')->pluck('id')->all();

        // A voided transfer and every row that references it are out: its TOPUP, its void and any adjustment (prod's two 15-Sep voids are adjustments).
        $entries = fn () => SupplierLedgerEntry::query()->toBase()
            ->where('supplier_id', $supplierId)
            ->whereNot(fn ($q) => $q->where('reference_type', 'supplier_transfer')->whereIn('reference_id', $voided))
            ->when($until, fn ($q) => $q->where('created_at', '<', $until))
            ->select(['id', 'amount', 'created_at']);

        // What can set the average: few, so held. A deposit counts from the start of its day, ahead of that day's rows.
        $setters = [
            // From the opening a deposit carries its transfer fee: it is unit cost (ADR-134 decision 3). Before it, only the opening's units count.
            ...$transfers->whereNull('voided_at')->map(fn (SupplierTransfer $t) => [$dayStart($t)->toDateTimeString(), 0, $t->id, (float) $t->netForeignReceived(), (int) $t->amount_myr_sent + (int) $t->fee_myr])->all(),
            ...$entries()->whereNotIn('type', [SupplierLedgerEntryType::Topup->value, SupplierLedgerEntryType::OrderDrawdown->value])->get()->map(fn (object $r) => [$r->created_at, 1, (int) $r->id, (float) $r->amount, null])->all(),
        ];
        if ($until !== null) {
            $setters = array_filter($setters, fn (array $e) => $e[0] < $until->toDateTimeString());
        }
        usort($setters, fn (array $a, array $b) => array_slice($a, 0, 3) <=> array_slice($b, 0, 3));

        $rate = $rates->weightedAverageRate($supplierId, self::OPENING_DAY);
        $average = $rate === null ? null : $rate * 100;   // sen per unit
        $units = 0.0;
        $sen = 0;
        $opened = false;
        $averages = [];
        // The opening's units are worth its rate; whatever happened before it is already in them.
        $open = function () use (&$opened, &$units, &$sen, $rate) {
            $opened = true;
            $sen = $rate === null ? 0 : (int) round($units * $rate * 100);
        };

        // Drawdowns grow by one per order for ever, so they are read a batch at a time between the setters.
        $drawdowns = Keyset::lazy($entries()->where('type', SupplierLedgerEntryType::OrderDrawdown->value), 'created_at', size: 5000)->getIterator();
        $next = 0;
        while ($next < count($setters) || $drawdowns->valid()) {
            $setter = $setters[$next] ?? null;
            $row = $drawdowns->valid() ? $drawdowns->current() : null;
            $isSetter = $setter !== null && ($row === null || array_slice($setter, 0, 3) < [$row->created_at, 1, (int) $row->id]);
            if ($isSetter) {
                [$at, $kind, $id, $amount, $deposit] = $setter;
                $next++;
            } else {
                [$at, $kind, $id, $amount, $deposit] = [$row->created_at, 1, (int) $row->id, (float) $row->amount, null];
                $drawdowns->next();
            }

            if ($at < $opens) {
                $units += $amount;

                continue;
            }
            if (! $opened) {
                $open();
            }

            // Every row but a deposit takes units at the last set average, so an empty or negative pool needs no special case (decision 6).
            $sen += $kind === 0 ? $deposit : ($average === null ? 0 : self::costAt($amount, $average));
            $units += $amount;

            // Only a deposit or an adjustment sets the average; a drawdown's rounding stays in the pool until the next one (ADR-134 decision 2).
            if ($isSetter && $units > 0) {
                $average = $sen / $units;
                $averages[] = [$at, $kind === 0 ? 0 : $id, $average];
            }
        }
        if (! $opened) {
            $open();
        }

        return new self([['', 0, $rate === null ? null : $rate * 100], ...$averages], $units, $sen, $average);
    }

    /** What one ledger row of this supplier took or gave from the opening on, signed sen; null when no average could value it. */
    public function costOf(SupplierLedgerEntry $row): ?int
    {
        $createdAt = (string) $row->getRawOriginal('created_at');
        $id = (int) $row->id;
        // The last average set before the row, by the order replay() reads in; the first entry is the opening's.
        $low = 0;
        for ($high = count($this->averages) - 1; $low < $high;) {
            $middle = intdiv($low + $high + 1, 2);
            [$at, $setBy] = $this->averages[$middle];
            [$low, $high] = ($at < $createdAt || ($at === $createdAt && $setBy < $id)) ? [$middle, $high] : [$low, $middle - 1];
        }
        $average = $this->averages[$low][2];

        return $average === null ? null : self::costAt((float) $row->amount, $average);
    }
}
