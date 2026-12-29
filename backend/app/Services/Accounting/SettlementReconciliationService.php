<?php

namespace App\Services\Accounting;

use App\Models\FxQuote;
use App\Models\MembershipCheckoutAttempt;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\PaymentSettlement;
use App\Models\SettledTransaction;
use App\Models\WalletTopupAttempt;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Currency\Presentment;
use App\Services\Membership\MembershipCheckoutAttemptStatus;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\Chip\ChipGateway;
use App\Services\Payment\PaymentGatewayFactory;
use App\Services\Report\ReportService;
use App\Services\Reseller\WalletTopupAttemptStatus;
use App\Support\Keyset;
use App\Support\MalaysiaTime;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Exception\OpenSpoutException;
use RuntimeException;

/**
 * ADR-110 PR-B, fills ADR-083 decision 7 (revised by this ADR's own
 * same-day "automatic reconciliation" addendum — see `docs/adr.md`):
 * ingests one CHIP settlement `.xlsx`, matches every transaction row to
 * whichever of the three CHIP-charging flows this platform has
 * (retail/affiliate order, self-serve membership subscription,
 * self-serve reseller wallet top-up), and computes `status`
 * automatically from a per-transaction GROSS comparison between this
 * platform's own records and CHIP's file — never a founder-typed bank
 * figure. `matched_*` sums ONLY the transactions this specific
 * settlement actually matched, never a calendar-window query (the
 * original bug this addendum fixes — comparing "everything paid in the
 * window" against "only what's actually settled" always looked wrong
 * whenever anything near the window's tail end hadn't settled yet).
 *
 * ADR-022 2026-12-04 addendum, decision 24: the `.xlsx` upload is CHIP's
 * settlement source; matching and "paid, not settled" are per gateway, so
 * another gateway's payment is never read as CHIP's.
 */
final class SettlementReconciliationService
{
    /** Transactions read or written in one statement: a busy month's file is tens of thousands of rows, and MySQL takes 65,535 values. */
    private const BATCH = 1000;

    /** Unsettled payments a screen or an email names at once; the count is always of all of them. */
    public const LISTED = 100;

    public function __construct(private readonly SettlementFileParser $parser) {}

    /**
     * §16 item 120 (ADR-083 2026-10-18 addendum): the original `.xlsx` is
     * kept on the accounting disk under `accounting/chip-settlements/YYYY/MM/`
     * (by `date_to`, the payout's bank month) with its SHA-256, and only
     * when the whole ingest commits. A file with no transaction not
     * already reconciled (the same file again, or a re-export of a
     * period already uploaded) is refused instead of leaving an empty
     * settlement row; a partly overlapping file still goes in.
     */
    public function ingest(UploadedFile $file, ?int $adminUserId): SettlementIngestResult
    {
        $parsed = $this->parse($file);

        try {
            $outcome = AccountingFileStore::storeThen(
                $file,
                config('filesystems.accounting_disk'),
                'accounting/chip-settlements',
                $parsed->dateTo->toDateString(),
                fn (?string $path) => $this->record(ChipGateway::KEY, $parsed, [
                    'original_filename' => $file->getClientOriginalName(),
                    'file_path' => $path,
                    'file_sha256' => hash_file('sha256', $file->getRealPath()),
                ], $adminUserId),
            );
        } catch (UniqueConstraintViolationException) {
            // The same file uploaded twice at once: the second loses the file_sha256 race.
            $this->refuseNothingNew(ChipGateway::KEY, $this->transactionIds($parsed));
        }

        $waiting = $this->paidButNotSettled($parsed->dateFrom, $parsed->dateTo, ChipGateway::KEY);

        return new SettlementIngestResult(
            settlement: $outcome['settlement']->fresh(),
            newlyMatchedCount: $outcome['newly_matched'],
            newlyUnmatchedCount: $outcome['newly_unmatched'],
            alreadyReconciledSkippedCount: $outcome['already_reconciled_skipped'],
            unmatchedTransactionIds: $outcome['unmatched_transaction_ids'],
            paidButNotSettled: $waiting['rows'],
            paidButNotSettledTotal: $waiting['total'],
        );
    }

    /**
     * ADR-022 2026-12-05 review: the one settlement core every source feeds
     * (CHIP's `.xlsx` upload today, the HitPay payout sync next). It owns the
     * duplicate check, the closed-month refusal, matching, the inserts and
     * the status, all in one transaction, so a refusal leaves nothing behind.
     * `$evidence` is the source's own record of where the figures came from
     * (`original_filename`, `file_path`, `file_sha256`).
     *
     * The HitPay payout sync also passes the payout's `currency`, its
     * `arrival_date` and the founder's `bank_credited_on` (ADR-022 2026-12-10
     * addendum, decisions 3 and 9).
     *
     * @param  array{original_filename: string, file_path?: ?string, file_sha256?: ?string, currency?: string, arrival_date?: ?string, bank_credited_on?: ?string}  $evidence
     * @return array{settlement: PaymentSettlement, newly_matched: int, newly_unmatched: int, already_reconciled_skipped: int, unmatched_transaction_ids: list<string>}
     */
    public function record(string $gateway, ParsedSettlementFile $parsed, array $evidence, ?int $adminUserId): array
    {
        $transactionIds = $this->transactionIds($parsed);

        if ($transactionIds === []) {
            throw ValidationException::withMessages(['file' => ['This settlement file has no transactions.']]);
        }

        return DB::transaction(function () use ($gateway, $parsed, $evidence, $adminUserId, $transactionIds) {
            /** @var array<string, int> $alreadyReconciled  transaction id => 1 */
            $alreadyReconciled = [];
            foreach (array_chunk($transactionIds, self::BATCH) as $ids) {
                $alreadyReconciled += SettledTransaction::query()->where('gateway', $gateway)->whereIn('transaction_id', $ids)->toBase()->pluck('transaction_id')->mapWithKeys(fn (string $id) => [$id => 1])->all();
            }

            if (count($alreadyReconciled) === count(array_unique($transactionIds))) {
                $this->refuseNothingNew($gateway, $transactionIds);
            }

            $newTransactions = array_filter(
                $parsed->transactions,
                fn (ParsedSettlementTransaction $t) => ! isset($alreadyReconciled[$t->transactionId]),
            );

            $this->refuseClosedMonths($newTransactions);

            return $this->insert($gateway, $parsed, $newTransactions, $evidence, $adminUserId, count($alreadyReconciled));
        });
    }

    /** @return list<string> */
    private function transactionIds(ParsedSettlementFile $parsed): array
    {
        return array_map(fn (ParsedSettlementTransaction $t) => $t->transactionId, $parsed->transactions);
    }

    /**
     * ADR-083 2026-11-25 addendum, decision 8: a transaction settled in a
     * closed month would change that month's CHIP-in-transit figure after
     * its close, so the whole file is refused until the month is reopened.
     * A closed month's transaction already reconciled is skipped, not new,
     * so an overlapping export still goes in.
     *
     * @param  array<int, ParsedSettlementTransaction>  $newTransactions
     */
    private function refuseClosedMonths(array $newTransactions): void
    {
        $closedDays = AccountingPeriod::closedDays(array_map(fn (ParsedSettlementTransaction $t) => $t->settledOn->toDateString(), $newTransactions));

        if ($closedDays !== []) {
            throw ValidationException::withMessages(['file' => [
                'This file has transactions settled on '.implode(', ', $closedDays).', in a month that is already closed. Reopen that month first, then upload the file again.',
            ]]);
        }
    }

    /**
     * §16 item 120: attaches the original file to a settlement uploaded
     * before files were kept. Only a file whose dates and file totals are
     * exactly the ones recorded is accepted; nothing else on the row moves.
     */
    public function attachOriginal(PaymentSettlement $settlement, UploadedFile $file): PaymentSettlement
    {
        if ($settlement->file_path !== null) {
            throw ValidationException::withMessages(['file' => ["Settlement #{$settlement->id} already has its original file."]]);
        }

        $parsed = $this->parse($file);

        $matches = $parsed->dateFrom->toDateString() === $settlement->date_from->toDateString()
            && $parsed->dateTo->toDateString() === $settlement->date_to->toDateString()
            && $parsed->fileGrossSen === $settlement->file_gross_sen
            && $parsed->fileFeeSen === $settlement->file_fee_sen
            && $parsed->fileNetSen === $settlement->file_net_sen;

        if (! $matches) {
            throw ValidationException::withMessages(['file' => ["This file's dates or totals don't match settlement #{$settlement->id}, so it isn't its original."]]);
        }

        try {
            return AccountingFileStore::storeThen(
                $file,
                config('filesystems.accounting_disk'),
                'accounting/chip-settlements',
                $settlement->date_to->toDateString(),
                function (?string $path) use ($settlement, $file) {
                    $settlement->update(['file_path' => $path, 'file_sha256' => hash_file('sha256', $file->getRealPath())]);

                    return $settlement->fresh();
                },
            );
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['file' => ['This exact file is already attached to another settlement.']]);
        }
    }

    /**
     * @param  array<int, ParsedSettlementTransaction>  $newTransactions
     * @return array{settlement: PaymentSettlement, newly_matched: int, newly_unmatched: int, already_reconciled_skipped: int, unmatched_transaction_ids: list<string>}
     */
    private function insert(string $gateway, ParsedSettlementFile $parsed, array $newTransactions, array $evidence, ?int $adminUserId, int $alreadyReconciledSkipped): array
    {
        $settlement = PaymentSettlement::query()->create([
            'gateway' => $gateway,
            'currency' => $evidence['currency'] ?? 'MYR',
            'date_from' => $parsed->dateFrom->toDateString(),
            'date_to' => $parsed->dateTo->toDateString(),
            'arrival_date' => $evidence['arrival_date'] ?? null,
            'bank_credited_on' => $evidence['bank_credited_on'] ?? null,
            'matched_gross_sen' => 0,
            'matched_fee_sen' => 0,
            'matched_net_sen' => 0,
            'file_gross_sen' => $parsed->fileGrossSen,
            'file_fee_sen' => $parsed->fileFeeSen,
            'file_net_sen' => $parsed->fileNetSen,
            // ADR-022 2026-12-10 addendum, decision 7: what the source paid beyond (or short of) its gross less its fee.
            'adjustment_sen' => $parsed->fileNetSen - ($parsed->fileGrossSen - $parsed->fileFeeSen),
            'status' => 'pending',
            'original_filename' => $evidence['original_filename'],
            'file_path' => $evidence['file_path'] ?? null,
            'file_sha256' => $evidence['file_sha256'] ?? null,
            'admin_user_id' => $adminUserId,
        ]);

        $newlyMatched = 0;
        $newlyUnmatched = 0;
        $unmatchedTransactionIds = [];
        $matchedGross = 0;
        $matchedFee = 0;
        $hasGrossMismatch = false;
        $driftLines = [];

        foreach (array_chunk($newTransactions, self::BATCH) as $batch) {
            $matches = $this->resolveMatches($gateway, array_map(fn (ParsedSettlementTransaction $t) => $t->paymentRef, $batch));
            $rows = array_map(fn (ParsedSettlementTransaction $t) => $this->settledRow($gateway, $t, $matches[strtolower($t->paymentRef)] ?? null, $settlement), $batch);
            $saved = $this->saveRows($rows);
            $alreadyReconciledSkipped += count($rows) - count($saved);

            foreach ($saved as $row) {
                $match = $matches[strtolower($row->payment_ref)] ?? null;

                if ($match === null) {
                    $newlyUnmatched++;
                    $unmatchedTransactionIds[] = $row->transaction_id;

                    continue;
                }

                $newlyMatched++;
                $matchedGross += $match['gross'];
                $matchedFee += $match['fee'];

                // ADR-154 decision 15: charge against charge, in one place.
                if ($row->hasGrossMismatch()) {
                    $hasGrossMismatch = true;
                }
                if (($drift = $this->conversionDrift($row, $match)) !== null) {
                    $driftLines[] = $drift;
                }
            }
        }

        if ($driftLines !== []) {
            // One alert per settlement, sent only if it commits.
            DB::afterCommit(fn () => app(BackupFailureAlerter::class)->alert(
                MonthEndPackLabels::gatewayName($gateway).' settlement #'.$settlement->id.': conversion beyond the quote\'s buffer',
                implode("\n", $driftLines)."\nThe price covers HitPay's 1% and the buffer; beyond that the FX line carries a real loss or gain. Check the region's buffer in Middleware → Regions.",
                'FX',
            ));
        }

        if ($newlyMatched + $newlyUnmatched === 0) {
            // Everything was reconciled by a concurrent upload: roll this one back.
            $this->refuseNothingNew($gateway, $this->transactionIds($parsed));
        }

        // ADR-022 2026-12-05 review: a source whose own net is not its gross
        // less its fee (a payout fee, say) is never booked silently.
        $fileDoesNotAddUp = $parsed->fileNetSen !== $parsed->fileGrossSen - $parsed->fileFeeSen;

        // An unmatched transaction is just as much a reconciliation
        // failure as a gross mismatch — real money CHIP reports as
        // settled that this platform can't identify at all. Found live:
        // a settlement where every transaction was unmatched (0 gross
        // to compare against) showed a clean "matched" status, which
        // was misleading — the detail screen's own per-row Tag colors
        // (unmatched/mismatch/clean) tell them apart for the founder,
        // `status` itself just needs to say "something needs a look."
        // ADR-022 2026-12-29 addendum, decision 2: the same payment settled again is money that is not ours to keep.
        $settledTwice = $settlement->transactions()->settledTwice()->exists();

        $settlement->update([
            'matched_gross_sen' => $matchedGross,
            'matched_fee_sen' => $matchedFee,
            'matched_net_sen' => $matchedGross - $matchedFee,
            'status' => $settledTwice || $hasGrossMismatch || $newlyUnmatched > 0 || $fileDoesNotAddUp ? 'variance' : 'matched',
        ]);

        return [
            'settlement' => $settlement,
            'newly_matched' => $newlyMatched,
            'newly_unmatched' => $newlyUnmatched,
            'already_reconciled_skipped' => $alreadyReconciledSkipped,
            'unmatched_transaction_ids' => $unmatchedTransactionIds,
        ];
    }

    /** @param  ?array<string, mixed>  $match */
    private function settledRow(string $gateway, ParsedSettlementTransaction $transaction, ?array $match, PaymentSettlement $settlement): SettledTransaction
    {
        return new SettledTransaction([
            'gateway' => $gateway,
            'transaction_id' => $transaction->transactionId,
            'payment_ref' => $transaction->paymentRef,
            'matched_type' => $match['type'] ?? null,
            'matched_id' => $match['id'] ?? null,
            'local_gross_sen' => $match['gross'] ?? null,
            'local_fee_sen' => $match['fee'] ?? null,
            'local_charge_currency' => isset($match['expected']) ? $match['expected']->currency : null,
            'local_charge_minor' => isset($match['expected']) ? $match['expected']->minor : null,
            'amount_sen' => $transaction->amountSen,
            'charge_currency' => $transaction->charged->currency,
            'charge_amount_minor' => $transaction->charged->minor,
            'fee_sen' => $transaction->feeSen,
            'reported_fee_sen' => $match['reported_fee'] ?? null,
            'net_amount_sen' => $transaction->netAmountSen,
            'acquirer' => $transaction->acquirer,
            'settled_on' => $transaction->settledOn->toDateString(),
            'payment_settlement_id' => $settlement->id,
        ]);
    }

    /**
     * Writes a batch in one statement. If another upload reconciled one of
     * them since the check, the batch is written row by row without it.
     *
     * @param  list<SettledTransaction>  $rows
     * @return list<SettledTransaction> the rows written
     */
    private function saveRows(array $rows): array
    {
        $now = now()->toDateTimeString();
        try {
            // A savepoint: what a failed statement wrote is taken back before the rows are tried one by one.
            DB::transaction(fn () => SettledTransaction::query()->insert(array_map(fn (SettledTransaction $r) => $r->getAttributes() + ['created_at' => $now, 'updated_at' => $now], $rows)));

            return $rows;
        } catch (UniqueConstraintViolationException) {
            return array_values(array_filter($rows, function (SettledTransaction $row) {
                try {
                    return $row->save();
                } catch (UniqueConstraintViolationException) {
                    return false;
                }
            }));
        }
    }

    /** A file that isn't a readable CHIP export is the uploader's error (422), never a 500. */
    private function parse(UploadedFile $file): ParsedSettlementFile
    {
        try {
            return $this->parser->parse($file->getRealPath());
        } catch (RuntimeException|OpenSpoutException $e) {
            throw ValidationException::withMessages(['file' => [$e->getMessage()]]);
        }
    }

    /** @param  list<string>  $transactionIds */
    private function refuseNothingNew(string $gateway, array $transactionIds): never
    {
        $settlementIds = collect(array_chunk($transactionIds, self::BATCH))
            ->flatMap(fn (array $ids) => SettledTransaction::query()->where('gateway', $gateway)->whereIn('transaction_id', $ids)->distinct()->pluck('payment_settlement_id'))
            ->unique()->sort()
            ->map(fn (int $id) => "#{$id}")
            ->implode(', ');

        throw ValidationException::withMessages(['file' => [
            "Every transaction in this file is already reconciled (settlement {$settlementIds}). Nothing was recorded.",
        ]]);
    }

    /**
     * ADR-022 2026-12-05 correction 1: a charge without a request id is
     * matched by our own reference, through the record's stored payment ref,
     * so `unsettled()` sees it settled.
     */
    public function paymentRefForReference(string $gateway, string $reference): ?string
    {
        if ($reference === '') {
            return null;
        }

        return Order::query()->where('payment_gateway', $gateway)->where('order_number', $reference)->value('payment_ref')
            ?? MembershipCheckoutAttempt::query()->where('gateway', $gateway)->where('subscription_number', $reference)->whereNotNull('payment_ref')->latest('id')->value('payment_ref')
            ?? WalletTopupAttempt::query()->where('gateway', $gateway)->where('reference', $reference)->value('chip_payment_ref');
    }

    /** Decision 24: a payment matches only a record that started on the same gateway. */
    /**
     * ADR-154 decision 15, the per-charge check (2026-12-13 quote addendum,
     * decision 11): how far the MYR a gateway paid for a foreign order
     * strays from its book, once the gateway's conversion markup is taken
     * out. Within the buffer the quote was priced with, that is the price
     * doing its job; beyond it, a line for the alert. Null for a MYR row,
     * an unmatched row, or an order without a quote.
     *
     * @param  array<string, mixed>|null  $match
     */
    private function conversionDrift(SettledTransaction $row, ?array $match): ?string
    {
        // ADR-154 2026-12-15 PR 5 addendum, point 11: a foreign membership attempt carries its quote too.
        if ($match === null || ($match['fx_quote_id'] ?? null) === null || $row->charge_currency === 'MYR' || (int) $match['gross'] === 0) {
            return null;
        }
        $bufferBps = (int) FxQuote::query()->whereKey($match['fx_quote_id'])->value('buffer_bps');
        // Settlement = mid ÷ 1.01 (Presentment), so paid × 1.01 is the book at the day's rate.
        $drift = $row->amount_sen * (float) Presentment::SETTLEMENT_DIVISOR / $match['gross'] - 1;

        return abs($drift) * 10000 > $bufferBps
            ? sprintf('%s: %s paid RM%s for a book of RM%s (%+.2f%% after the 1%% markup; buffer %.2f%%).', $match['reference'], $row->charged(), number_format($row->amount_sen / 100, 2), number_format($match['gross'] / 100, 2), $drift * 100, $bufferBps / 100)
            : null;
    }

    /**
     * @param  list<string>  $paymentRefs
     * @return array<string, array<string, mixed>> lower-case payment ref (MySQL compares them so) => the record it paid
     */
    private function resolveMatches(string $gateway, array $paymentRefs): array
    {
        $matches = [];
        // An order first, then a membership, then a top-up; the first record of each when two share a ref.
        foreach (Order::query()->where('payment_gateway', $gateway)->whereIn('payment_ref', $paymentRefs)->where('is_test', false)->orderBy('id')->get(['id', 'payment_ref', 'order_number', 'final_amount', 'transaction_fee', 'gateway_fee_sen', 'currency', 'charge_amount_minor', 'fx_quote_id']) as $order) {
            $matches[strtolower($order->payment_ref)] ??= [
                'type' => SettlementMatchType::Order,
                'id' => $order->id,
                'expected' => $order->expectedCharge(),
                'reference' => $order->order_number,
                'fx_quote_id' => $order->fx_quote_id,
                'gross' => $order->final_amount,
                'fee' => $order->transaction_fee,
                'reported_fee' => $order->gateway_fee_sen,
            ];
        }

        foreach (MembershipCheckoutAttempt::query()->where('gateway', $gateway)->whereIn('payment_ref', $paymentRefs)->orderBy('id')->get(['id', 'payment_ref', 'subscription_number', 'total_charged_sen', 'fee_sen', 'gateway_fee_sen', 'currency', 'charge_amount_minor', 'fx_quote_id']) as $attempt) {
            $matches[strtolower($attempt->payment_ref)] ??= [
                'type' => SettlementMatchType::MembershipCheckoutAttempt,
                'id' => $attempt->id,
                'expected' => $attempt->expectedCharge(),
                'reference' => $attempt->subscription_number,
                'fx_quote_id' => $attempt->fx_quote_id,
                'gross' => $attempt->total_charged_sen,
                'fee' => $attempt->total_charged_sen - $attempt->fee_sen,
                'reported_fee' => $attempt->gateway_fee_sen,
            ];
        }

        foreach (WalletTopupAttempt::query()->where('gateway', $gateway)->whereIn('chip_payment_ref', $paymentRefs)->orderBy('id')->get(['id', 'chip_payment_ref', 'total_charged_sen', 'amount_sen', 'gateway_fee_sen']) as $topup) {
            $matches[strtolower($topup->chip_payment_ref)] ??= [
                'type' => SettlementMatchType::WalletTopupAttempt,
                'id' => $topup->id,
                'expected' => $topup->expectedCharge(),
                'gross' => $topup->total_charged_sen,
                'fee' => $topup->total_charged_sen - $topup->amount_sen,
                'reported_fee' => $topup->gateway_fee_sen,
            ];
        }

        return $matches;
    }

    /**
     * ADR-135 decision 12: the other direction of paidButNotSettled(). This
     * settlement's transactions that CHIP paid out but whose record here is
     * not paid (a lost webhook after the attempt ended, say). Worked out on
     * every view, never stored: the settlement's `status` is written once at
     * upload and would stay stale after Re-check with CHIP fixed the record.
     *
     * @return list<int> `chip_settled_transactions.id`
     */
    public function settledButUnpaid(PaymentSettlement $settlement): array
    {
        $unpaid = fn (SettlementMatchType $type, string $table, string $statusColumn) => SettledTransaction::query()
            ->where('payment_settlement_id', $settlement->id)
            ->where('matched_type', $type->value)
            ->join($table, "{$table}.id", '=', 'chip_settled_transactions.matched_id')
            ->where("{$table}.{$statusColumn}", '!=', 'paid')
            ->pluck('chip_settled_transactions.id');

        return $unpaid(SettlementMatchType::Order, 'orders', 'payment_status')
            ->concat($unpaid(SettlementMatchType::MembershipCheckoutAttempt, 'membership_checkout_attempts', 'status'))
            ->concat($unpaid(SettlementMatchType::WalletTopupAttempt, 'wallet_topup_attempts', 'status'))
            ->sort()->values()->all();
    }

    /**
     * ADR-083 decision 7's "our-record-paid-but-not-settled" exception —
     * a CHIP-paid record in this window whose `transaction_id` has never
     * appeared in ANY settlement upload to date, not just this one.
     * Public (not just called from `ingest()`) so the settlement detail
     * screen can recompute it live on every view — a transaction still
     * genuinely awaiting CHIP's own T+1/T+2 settlement resolves itself
     * once a later file covers it, and a founder revisiting an older
     * settlement days later should see the current answer, not a stale
     * one. This is purely informational — it is never folded into
     * `status` (see this ADR's own addendum for why: it describes
     * *other* transactions entirely absent from this file, not a
     * disagreement about one that's actually in it).
     *
     * A page of them and how many there are: a month whose next file is late
     * has one per order.
     *
     * @return array{rows: list<array{reference: string, amount_sen: int, fee_sen: int, paid_on: string}>, total: int, last_page: int}
     */
    public function paidButNotSettled(Carbon $dateFrom, Carbon $dateTo, string $gateway, int $page = 1): array
    {
        // The window's dates are KL calendar dates (CHIP's own settlement
        // day); item 63 — they used to be read as UTC days, cutting at
        // 08:00 KL. Exclusive upper bound, same as Reports.
        [$from, $toExclusive] = app(ReportService::class)->dateRangeFromDates($dateFrom->toDateString(), $dateTo->toDateString());

        $rows = [];
        $total = 0;
        foreach ($this->unsettled($gateway, $from, $toExclusive) as $payment) {
            if (intdiv($total++, self::LISTED) === $page - 1) {
                $rows[] = $payment;
            }
        }

        return ['rows' => $rows, 'total' => $total, 'last_page' => max(1, (int) ceil($total / self::LISTED))];
    }

    /**
     * ADR-022 2026-12-04 addendum, decision 25: per gateway, every payment
     * made more than its "alert if not settled after N days" before the last
     * day that gateway's settlements cover, and in none of them. Measured
     * from the covered day, not today: CHIP's files are uploaded by hand, so
     * today would measure the upload habit. A gateway with no settlement yet
     * has nothing to measure against.
     *
     * @return array<string, LazyCollection<int, array{reference: string, amount_sen: int, fee_sen: int, paid_on: string}>> read each time it is walked
     */
    public function overdueByGateway(): array
    {
        $overdue = [];
        $sources = collect(app(PaymentGatewayFactory::class)->settlementGateways())->pluck('settlement_source', 'key');
        foreach (app(PaymentGatewayFactory::class)->keys() as $gateway) {
            $coveredThrough = $sources[$gateway] === 'sync' ? $this->syncedThrough($gateway) : PaymentSettlement::query()->where('gateway', $gateway)->max('date_to');
            $overdue[$gateway] = $coveredThrough === null ? LazyCollection::empty() : $this->unsettled(
                $gateway,
                null,
                Carbon::parse(substr((string) $coveredThrough, 0, 10), MalaysiaTime::TIMEZONE)->subDays(PaymentGateway::settlementAlertDays($gateway))->utc(),
            );
        }

        return $overdue;
    }

    /**
     * ADR-022 2026-12-10 addendum, decision 10 (the 2026-12-05 review): a
     * synced gateway is measured from its last successful sync, not its last
     * settlement, so the alert doesn't go silent when the sync breaks; and
     * only while what it holds for us is at least its payout minimum (HitPay
     * pays out from RM5), below which money waits by design.
     */
    private function syncedThrough(string $gateway): ?string
    {
        $state = PaymentGateway::query()->where('gateway_key', $gateway)->first(['last_synced_at', 'last_sync_balance_sen']);
        // Curlec addendum, decision 18: the minimum is the source's own; a balance that couldn't be read is unknown, never 0.
        $minimum = app(PaymentGatewayFactory::class)->payoutSource($gateway)?->payoutMinimumSen() ?? 0;
        if ($state?->last_synced_at === null || ($state->last_sync_balance_sen !== null && $state->last_sync_balance_sen < $minimum)) {
            return null;
        }

        return $state->last_synced_at->copy()->setTimezone(MalaysiaTime::TIMEZONE)->toDateString();
    }

    /**
     * ADR-083 2026-10-10 addendum, decision 13 — every payment on `$gateway`
     * made before `$toExclusive` that no settlement had paid out by then (a
     * settlement's `settled_on` is a KL date). The month close's "paid but
     * not settled" asset, one per gateway (ADR-022 2026-12-04 addendum,
     * decision 24).
     *
     * @return LazyCollection<int, array{reference: string, amount_sen: int, fee_sen: int, paid_on: string}> read as it is walked: a month whose files are late has a payment per order
     */
    public function paidButNotSettledBefore(Carbon $toExclusive, string $gateway): LazyCollection
    {
        $klDay = $toExclusive->copy()->setTimezone(MalaysiaTime::TIMEZONE)->toDateString();

        return $this->unsettled($gateway, null, $toExclusive, $klDay);
    }

    /**
     * `fee_sen` is the processing fee the customer paid with the payment,
     * the same figure settlement matching compares CHIP's against
     * (`resolveMatches()`'s `fee`). Until a payment's settlement file lands,
     * the books assume CHIP takes exactly that; the difference is the
     * payment processing gain/loss of the month the file lands in. So the
     * month close nets this, not a flat estimate, and its equation closes.
     *
     * @param  ?string  $settledBefore  count only settlements before this Kuala Lumpur day; null for all of them
     * @return LazyCollection<int, array{reference: string, amount_sen: int, fee_sen: int, paid_on: string}>
     */
    private function unsettled(string $gateway, ?CarbonInterface $from, CarbonInterface $toExclusive, ?string $settledBefore = null): LazyCollection
    {
        // Asked per payment, never as a list of every settled one: that list grows for ever and MySQL takes 65,535 values.
        $notSettled = fn (string $column) => fn ($q) => $q->from('chip_settled_transactions as settled')
            ->whereColumn('settled.payment_ref', $column)
            ->where('settled.gateway', $gateway)
            ->when($settledBefore, fn ($q) => $q->where('settled.settled_on', '<', $settledBefore));

        $orders = Keyset::lazy(Order::query()
            ->where('payment_gateway', $gateway)
            ->where('payment_status', PaymentStatus::Paid->value)
            ->where('is_test', false)
            ->when($from, fn ($q) => $q->where('paid_at', '>=', $from))->where('paid_at', '<', $toExclusive)
            // A voucher-covered order never reached the gateway (no payment_ref).
            ->whereNotNull('payment_ref')
            ->whereNotExists($notSettled('orders.payment_ref'))
            ->select(['id', 'order_number', 'final_amount', 'transaction_fee', 'paid_at']), 'paid_at')
            ->map(fn (Order $o) => ['reference' => $o->order_number, 'amount_sen' => $o->final_amount, 'fee_sen' => (int) $o->transaction_fee, 'paid_on' => self::klDay($o->paid_at)]);

        $memberships = MembershipCheckoutAttempt::query()->with('feeRecord')
            ->where('gateway', $gateway)
            ->where('status', MembershipCheckoutAttemptStatus::Paid->value)
            ->whereHas('feeRecord', fn ($q) => $q->when($from, fn ($q) => $q->where('created_at', '>=', $from))->where('created_at', '<', $toExclusive))
            ->whereNotNull('payment_ref')
            ->whereNotExists($notSettled('membership_checkout_attempts.payment_ref'))
            ->lazyById()
            ->map(fn (MembershipCheckoutAttempt $m) => ['reference' => $m->subscription_number, 'amount_sen' => $m->total_charged_sen, 'fee_sen' => $m->total_charged_sen - $m->fee_sen, 'paid_on' => self::klDay($m->feeRecord->created_at)]);

        $walletTopups = WalletTopupAttempt::query()->with('ledgerCredit')
            ->where('gateway', $gateway)
            ->where('status', WalletTopupAttemptStatus::Paid->value)
            ->whereHas('ledgerCredit', fn ($q) => $q->when($from, fn ($q) => $q->where('created_at', '>=', $from))->where('created_at', '<', $toExclusive))
            ->whereNotNull('chip_payment_ref')
            ->whereNotExists($notSettled('wallet_topup_attempts.chip_payment_ref'))
            ->lazyById()
            ->map(fn (WalletTopupAttempt $w) => ['reference' => $w->reference, 'amount_sen' => $w->total_charged_sen, 'fee_sen' => $w->total_charged_sen - $w->amount_sen, 'paid_on' => self::klDay($w->ledgerCredit->created_at)]);

        return $orders->concat($memberships)->concat($walletTopups)->values();
    }

    private static function klDay(CarbonInterface $at): string
    {
        return $at->copy()->setTimezone(MalaysiaTime::TIMEZONE)->toDateString();
    }
}
