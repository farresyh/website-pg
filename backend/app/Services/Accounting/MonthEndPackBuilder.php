<?php

namespace App\Services\Accounting;

use App\Models\AccountingPeriodClose;
use App\Models\Affiliate;
use App\Models\CampaignMonthStatement;
use App\Models\CashAccount;
use App\Models\PaymentSettlement;
use App\Models\PlatformSettings;
use App\Models\Supplier;
use App\Models\SupplierBalanceSnapshot;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierTransfer;
use App\Services\Affiliate\AffiliateStatementService;
use App\Services\Campaign\CampaignStatementPdf;
use App\Services\Payment\PaymentGatewayFactory;
use App\Support\Csv;
use App\Support\MalaysiaTime;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\LazyCollection;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * ADR-083 2026-11-25 addendum, decisions 2–4 and 10–12: everything about one
 * closed month's money in one ZIP for the outside accountant. Figures come
 * from the close itself (its frozen profit lines, equation and position
 * rows); everything else is read from dated rows that a closed month can't
 * move (ADR-127 invariant 2).
 *
 * Decision 4: the frozen figures are recomputed and compared. On the first
 * version of a close taken with frozen rows, any difference is a bug, so the
 * build fails and alerts. On a later version (proof added after the close)
 * or a close taken before rows were frozen (September, October 2026), the
 * differences are printed with the reason instead.
 */
final class MonthEndPackBuilder
{
    public function __construct(
        private readonly MonthlyAccountingSummaryService $summary,
        private readonly CashPositionService $position,
        private readonly AccountingEvidenceService $evidence,
        private readonly BudgetEnvelopeService $envelopes,
        private readonly SettlementReconciliationReport $chip,
        private readonly PaymentGatewayFactory $gateways,
        private readonly TransactionRegisterService $register,
        private readonly SupplierBalanceSnapshotService $supplierBalances,
        private readonly AffiliateStatementService $affiliateStatements,
        private readonly AccountantStatements $accountant,
        private readonly ChartOfAccounts $chart,
    ) {}

    /** @var list<string> files the ZIP reads when it closes */
    private array $temporary = [];

    /** @var array<string, true> names taken in the ZIP, lower case: Windows and macOS would unpack two that differ only in case into one */
    private array $names = [];

    /** @return string the path of a temporary ZIP the caller stores and deletes */
    public function build(AccountingPeriodClose $close, int $version): string
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'month-end-pack-');
        try {
            $this->assemble($zipPath, $close, $version);

            return $zipPath;
        } catch (Throwable $e) {
            unlink($zipPath);
            throw $e;
        } finally {
            array_map(unlink(...), $this->temporary);
            $this->temporary = $this->names = [];
        }
    }

    private function assemble(string $zipPath, AccountingPeriodClose $close, int $version): void
    {
        $year = (int) $close->period_month->format('Y');
        $month = (int) $close->period_month->format('n');
        $label = $close->period_month->format('F Y');
        $prefix = $close->period_month->format('Y-m');
        $retro = $close->position_lines === null;

        $live = $this->position->lines($year, $month);
        $lines = $close->position_lines ?? $live['lines'];
        $statements = $this->affiliateStatements->affiliatesWithActivity($prefix)
            ->map(fn (Affiliate $a) => $this->affiliateStatements->figures($a, $prefix) + ['affiliate_id' => $a->id]);
        $profitLines = $this->summary->forPeriod($year, $month);
        $differences = [
            ...$this->differences($close, $profitLines, $live['position']),
            ...$this->clipRollForward($year, $month, $profitLines),
            ...self::statementDifferences($statements->all(), $lines['affiliate_earnings_sen'] ?? []),
        ];
        if ($differences !== [] && $version === 1 && ! $retro) {
            throw new RuntimeException("{$label}: the recomputed figures differ from the close just taken (".implode('; ', array_column($differences, 'what')).'). Nothing was built.');
        }

        $proofs = $this->evidence->proofsFor($year, $month, fresh: true);
        $directors = $this->envelopes->directorAccounts($year, $month);
        $suppliers = $this->supplierRows($year, $month);
        [$from, $toExclusive] = MonthlyAccountingSummaryService::monthBounds($year, $month);

        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not open a temporary ZIP file.');
        }

        $index = [];
        // Everything goes in from disk: the ZIP holds what it is given in memory until it closes.
        $addFile = function (string $name, string $path, string $what) use ($zip, &$index): string {
            $name = $this->freeName($name);
            $zip->addFile($path, $name);
            $index[] = [$name, $what];

            return $name;
        };
        $add = function (string $name, string $bytes, string $what) use ($addFile): string {
            file_put_contents($path = $this->temporaryFile(), $bytes);

            return $addFile($name, $path, $what);
        };
        $addStored = function (string $disk, string $path, string $name, string $what) use ($addFile): string {
            $from = Storage::disk($disk)->readStream($path) ?? throw new RuntimeException("Could not read {$path}.");
            file_put_contents($copy = $this->temporaryFile(), $from);
            fclose($from);

            return $addFile($name, $copy, $what);
        };

        // ADR-083 2026-12-09 addendum, decision 1: the accountant's books, all drawn from the closes' journals.
        $books = $this->accountant->for($close);
        $settings = PlatformSettings::current();
        $company = trim((string) $settings->company_legal_name) !== '' ? trim((string) $settings->company_legal_name).(filled($settings->company_reg_no) ? ', '.trim((string) $settings->company_reg_no) : '') : 'PekanGame';
        // Decision 35: fixed policy text, with facts read from the system.
        $add("00-for-the-accountant/00-README-{$prefix}.pdf", Pdf::loadView('accounting.accountant-readme', [
            'label' => $label, 'company' => $company, 'version' => $version, 'builtAt' => now(MalaysiaTime::TIMEZONE),
            'retro' => $books['retro'], 'warnings' => $books['warnings'],
            'firstYearEnd' => $settings->first_financial_year_end, 'yearStart' => $books['year_start'],
            'accounts' => $this->chart->accounts(),
            'cashAccounts' => CashAccount::query()->orderBy('id')->get(['name', 'is_active'])->toArray(),
            'gateways' => array_map(MonthEndPackLabels::gatewayName(...), $this->gateways->keys()),
            'suppliers' => Supplier::query()->where('is_active', true)->orderBy('name')->get(['name', 'currency'])->toArray(),
        ])->output(), 'Start here: what this folder holds, the accounting policies, the accounts and the questions for the accountant');
        $journalDate = $close->period_month->copy()->endOfMonth()->format('d/m/Y');
        $journalNo = 'JV-'.$prefix;
        $add("00-for-the-accountant/journal-{$prefix}.csv", Csv::toString(
            ['Date', 'Journal', 'Account code', 'Account', 'Reference', 'Description', 'Debit (RM)', 'Credit (RM)'],
            [
                ...array_map(fn (array $r) => [$journalDate, $journalNo, $r['code'], $r['account'], $r['ref'] ?? '', $r['memo'], Csv::rm($r['debit_sen']), Csv::rm($r['credit_sen'])], $books['journal']),
                ['', '', '', 'Total', '', '', Csv::rm(array_sum(array_column($books['journal'], 'debit_sen'))), Csv::rm(array_sum(array_column($books['journal'], 'credit_sen')))],
            ],
        ), 'The month\'s summary journal: one line per account (per supplier, KOL or gateway inside one), debits equal credits'.($books['retro'] ? ' (built after the close)' : ' (frozen at the close)'));
        $add("00-for-the-accountant/trial-balance-{$prefix}.csv", Csv::toString(
            ['Account code', 'Account', 'Type', 'Debit (RM)', 'Credit (RM)'],
            [
                ...array_map(fn (array $r) => [$r['code'], $r['account'], $r['type'], Csv::rm($r['debit_sen']), Csv::rm($r['credit_sen'])], $books['trial_balance']),
                ['', 'Total', '', Csv::rm(array_sum(array_column($books['trial_balance'], 'debit_sen'))), Csv::rm(array_sum(array_column($books['trial_balance'], 'credit_sen')))],
            ],
        ), "Every account's balance at the month end; profit and loss accounts for the year to date from {$books['year_start']}");
        foreach (['profit_and_loss' => 'profit-and-loss', 'balance_sheet' => 'balance-sheet', 'cash_flow' => 'cash-flow'] as $kind => $file) {
            $add("00-for-the-accountant/{$file}-{$prefix}.pdf", Pdf::loadView('accounting.accountant-statement', ['kind' => $kind, 's' => $books, 'company' => $company])->output(),
                ['profit_and_loss' => 'Profit and loss: this month, last month and the year to date', 'balance_sheet' => 'Balance sheet at this month end and last month end', 'cash_flow' => 'Cash flow statement (direct method): this month, last month and the year to date'][$kind]);
        }

        $add("01-summary-{$prefix}.pdf", Pdf::loadView('accounting.month-end-pack', [
            'label' => $label, 'close' => $close, 'version' => $version, 'retro' => $retro,
            'closedAt' => $close->created_at->copy()->setTimezone(MalaysiaTime::TIMEZONE),
            'builtAt' => now(MalaysiaTime::TIMEZONE),
            'profit' => MonthEndPackLabels::ordered($close->profit_lines, MonthEndPackLabels::PROFIT),
            'equation' => [
                'assets' => MonthEndPackLabels::ordered($close->equation['assets'] ?? [], MonthEndPackLabels::POSITION),
                'claims' => MonthEndPackLabels::ordered($close->equation['claims'] ?? [], MonthEndPackLabels::POSITION),
            ],
            'directors' => $directors,
            'suppliers' => $suppliers, 'differences' => $differences, 'lineTotals' => $this->lineTotals($lines),
            'proofCount' => count($proofs), 'proofGaps' => count(array_filter($proofs, fn ($p) => $p['problem'] !== null)),
        ])->output(), 'Monthly Summary, close snapshot, cash equation, director accounts, supplier balances, differences');
        $register = $this->temporaryFile();
        $out = fopen($register, 'w');
        TransactionRegisterCsv::write($out, $this->register->rows($from, $toExclusive));
        fclose($out);
        $addFile("02-transaction-register-{$prefix}.csv", $register, 'Every money movement of the month (Kuala Lumpur dates), with a subtotal per type');
        $add("03-envelope-ledger-{$prefix}.csv", EnvelopeLedgerCsv::make($close->period_month->toDateString(), $close->period_month->copy()->endOfMonth()->toDateString()), 'Envelope postings dated in the month, one row per envelope line');

        foreach (MonthEndPackLabels::ordered($lines, MonthEndPackLabels::POSITION) as $key => $rows) {
            $addFile("04-month-end-balances/{$key}.csv", $this->lineCsv($rows), 'Rows behind: '.MonthEndPackLabels::position($key).($retro ? ' (rebuilt when the pack was made)' : ' (frozen at the close)'));
        }
        foreach ($this->summary->detailLines($year, $month) as $key => $rows) {
            $addFile("05-profit-line-details/{$key}.csv", $this->lineCsv($rows), 'Rows behind: '.MonthEndPackLabels::profit($key));
        }

        // ADR-022 2026-12-04 addendum, decision 24: one folder per gateway (CHIP's keeps its name, 06-chip).
        $payouts = [];
        foreach ($this->gateways->keys() as $gateway) {
            $report = $this->chip->forMonth($year, $month, $gateway);
            $name = MonthEndPackLabels::gatewayName($gateway);
            $payouts[$name] = $report['payouts'];
            $addFile("06-{$gateway}/transactions-settled-{$prefix}.csv", $this->temporary[] = Csv::toFile(
                ['Transaction', 'Settled on', 'Settlement', 'Matched to', 'Reference', 'Gross (RM)', "{$name} fee (RM)", 'Our fee (RM)', 'Net (RM)', 'Gross mismatch'],
                $report['transactions']->map(fn (array $t) => [$t['transaction_id'], $t['settled_on'], $t['settlement_id'], $t['matched_type'], $t['matched_reference'] ?? '', Csv::rm($t['gross_sen']), Csv::rm($t['chip_fee_sen']), Csv::rm($t['our_fee_sen']), Csv::rm($t['net_sen']), $t['gross_mismatch'] ? 'YES' : '']),
            ), "{$name} transactions settled in the month, from the reconciled rows");
            $add("06-{$gateway}/payouts-{$prefix}.csv", Csv::toString(
                ['Settlement', 'Period', 'Gateway arrival date', 'Bank date confirmed', 'Transactions', 'Gross (RM)', 'Fee (RM)', 'Adjustment (RM)', 'Net paid out (RM)', 'Status', 'Accept note', 'Bank amount recorded (RM)'],
                array_map(fn (array $p) => [$p['settlement_id'], $p['period'] ?? '', $p['arrival_date'] ?? '', $p['bank_credited_on'] ?? '', $p['transactions'], Csv::rm($p['gross_sen']), Csv::rm($p['fee_sen']), Csv::rm($p['adjustment_sen']), Csv::rm($p['net_sen']), $p['status'] ?? '', $p['accept_note'] ?? '', Csv::rm($p['bank_amount_recorded_sen'])], $report['payouts']),
            ), "One line per {$name} payout: tick each against the bank statement");
            foreach (PaymentSettlement::query()->whereIn('id', array_column($report['payouts'], 'settlement_id'))->whereNotNull('file_path')->get() as $settlement) {
                $addStored(config('filesystems.accounting_disk'), $settlement->file_path, "06-{$gateway}/original-files/settlement-{$settlement->id}-".($settlement->original_filename ?? basename($settlement->file_path)), "{$name} settlement file as uploaded");
            }
        }

        $add("00-for-the-accountant/bank-reconciliation-{$prefix}.pdf", Pdf::loadView('accounting.accountant-statement', ['kind' => 'bank_reconciliation', 's' => $books, 'company' => $company, 'payouts' => $payouts])->output(), 'Bank reconciliation: the bank balances against the cash the system expects, and the gateway payouts to tick');
        $add("07-supplier-balances-{$prefix}.csv", Csv::toString(
            ['Supplier', 'Currency', 'Supplier says', 'Our ledger', 'Difference', 'Taken at (Kuala Lumpur)', 'Source', 'Orders in flight', 'Note'],
            array_map(fn (array $s) => [$s['supplier'], $s['currency'], $s['reported'] ?? 'not recorded', $s['ledger'], $s['difference'] ?? '', $s['taken_at'] ?? '', $s['source'], implode(' ', $s['in_flight']), $s['note'] ?? ''], $suppliers),
        ), "Each API supplier's own balance at the month end beside our ledger, in the supplier's currency");
        $add("08-director-accounts-{$prefix}.csv", Csv::toString(
            ['Director', 'Opening (RM)', 'Loans in (RM)', 'Paid on behalf of the company (RM)', 'Repaid (RM)', 'Closing: company owes (RM)', 'Share capital (RM)', 'Distributions (RM)'],
            array_map(fn (array $d) => [$d['director'], Csv::rm($d['opening_sen']), Csv::rm($d['loans_in_sen']), Csv::rm($d['paid_on_behalf_sen']), Csv::rm($d['repaid_sen']), Csv::rm($d['closing_sen']), Csv::rm($d['share_capital_sen']), Csv::rm($d['distributions_sen'])], $directors),
        ), "Each director's account with the company");

        foreach (CampaignMonthStatement::query()->where('accounting_period_close_id', $close->id)->whereNull('voided_at')->with('campaign')->lazyById(1) as $statement) {
            $pdf = CampaignStatementPdf::render($statement);
            $add("09-kol-sales-statements/{$pdf['filename']}", $pdf['bytes'], "KOL Sales Statement, {$statement->campaign->name} (campaign #{$statement->campaign_id}), frozen at the close");
        }
        foreach ($statements as $figures) {
            $pdf = AffiliateStatementService::render($figures);
            $add("11-affiliate-commission-statements/{$pdf['filename']}", $pdf['bytes'], "Affiliate Commission Statement, {$figures['affiliate']} ({$figures['number']}); its closing balance is the affiliate's month-end earnings line");
        }

        $proofIndex = [];
        foreach ($proofs as $proof) {
            $folder = "10-proofs/{$proof['date']}_{$proof['subject_type']}-{$proof['subject_id']}";
            foreach ($proof['files'] as $file) {
                $name = "{$folder}/".preg_replace('/[^A-Za-z0-9._-]+/', '_', $file['name']);
                if ($file['exists']) {
                    $name = $addStored($file['disk'], $file['path'], $name, "Proof for {$proof['subject_label']} #{$proof['subject_id']}");
                }
                $proofIndex[] = [$proof['date'], $proof['subject_label'], $proof['subject_id'], Csv::rm($proof['amount_sen']), $proof['description'], $file['exists'] ? $name : 'FILE MISSING: '.$file['path'], ''];
            }
            foreach ($proof['notes'] as $note) {
                $proofIndex[] = [$proof['date'], $proof['subject_label'], $proof['subject_id'], Csv::rm($proof['amount_sen']), $proof['description'], '', $note];
            }
            if ($proof['files'] === [] && $proof['notes'] === []) {
                $proofIndex[] = [$proof['date'], $proof['subject_label'], $proof['subject_id'], Csv::rm($proof['amount_sen']), $proof['description'], 'NO PROOF', ''];
            }
        }
        $add('10-proofs/index.csv', Csv::toString(['Date', 'Record', 'Id', 'Amount (RM)', 'Description', 'File in this pack', 'Written reason'], $proofIndex), 'Every money movement that needs proof, and where its proof is');

        // ADR-083 2026-12-30 addendum: only what the month lacks, read from the same proofs as the index above.
        $add('CHECKLIST.txt', view('accounting.month-end-pack-checklist', [
            'label' => $label,
            'missing' => array_filter($proofs, fn (array $p) => $p['problem'] !== null),
            'explained' => array_filter($proofs, fn (array $p) => $p['problem'] === null && ! in_array(true, array_column($p['files'], 'exists'), true)),
            'gateways' => array_keys(array_filter($payouts)),
        ])->render(), 'Documents from outside the system still to attach');
        $zip->addFromString('INDEX.csv', Csv::toString(['File', 'What it is'], $index));

        if (! $zip->close()) {
            throw new RuntimeException('Could not finish the ZIP file.');
        }
    }

    /**
     * Decision 4: each frozen figure against its recomputed value. A key a
     * close predates (added to the summary later) is not a difference.
     *
     * @return list<array{what: string, frozen: int, recomputed: int}>
     */
    private function differences(AccountingPeriodClose $close, array $profitLines, array $position): array
    {
        $out = [];
        foreach ($close->profit_lines as $key => $frozen) {
            if (array_key_exists($key, $profitLines) && (int) $profitLines[$key] !== (int) $frozen) {
                $out[] = ['what' => MonthEndPackLabels::profit($key), 'frozen' => (int) $frozen, 'recomputed' => (int) $profitLines[$key]];
            }
        }
        foreach (['assets', 'claims'] as $side) {
            foreach ($close->equation[$side] ?? [] as $key => $frozen) {
                if ((int) ($position[$side][$key] ?? 0) !== (int) $frozen) {
                    $out[] = ['what' => MonthEndPackLabels::position($key), 'frozen' => (int) $frozen, 'recomputed' => (int) ($position[$side][$key] ?? 0)];
                }
            }
        }

        return $out;
    }

    /**
     * ADR-148 S20: what is owed to clippers rolls forward exactly,
     * `payable_end = payable_start + accrued − paid`. It fails only when a completed clipper
     * payout has no Envelope posting of the same amount in the same month, or a clipper ledger
     * row is not a clip credit, reversal or payout: the drifts worth stopping a close for.
     *
     * @param  array<string, int>  $profitLines
     * @return list<array{what: string, frozen: int, recomputed: int}>
     */
    private function clipRollForward(int $year, int $month, array $profitLines): array
    {
        [$from] = MonthlyAccountingSummaryService::monthBounds($year, $month);
        $start = AccountingLine::sum($this->summary->clipPayableLines($from));
        $expected = $start + $profitLines['clip_fees_accrued_sen'] - $profitLines['clip_fees_paid_sen'];

        return $expected === $profitLines['clip_fees_payable_sen'] ? [] : [[
            'what' => 'PekanClip payable roll-forward (opening + accrued − paid)', 'frozen' => $expected, 'recomputed' => $profitLines['clip_fees_payable_sen'],
        ]];
    }

    /**
     * ADR-152 decision 7: each Commission Statement's closing balance against
     * that affiliate's month-end earnings line (absent = 0).
     *
     * @param  list<array<string, mixed>>  $statements
     * @param  list<array{reference: ?string, amount_sen: int}>  $earningsLines
     * @return list<array{what: string, frozen: int, recomputed: int}>
     */
    private static function statementDifferences(array $statements, array $earningsLines): array
    {
        $frozen = array_column($earningsLines, 'amount_sen', 'reference');
        $out = [];
        foreach ($statements as $s) {
            $line = (int) ($frozen['affiliate:'.$s['affiliate_id']] ?? 0);
            if ($line !== $s['closing_sen']) {
                $out[] = ['what' => "Commission Statement closing balance, {$s['affiliate']}", 'frozen' => $line, 'recomputed' => $s['closing_sen']];
            }
        }

        return $out;
    }

    /** @return array<string, int> each listing's total, printed beside the equation so the two can be ticked */
    private function lineTotals(array $lines): array
    {
        return array_map(fn (array $rows) => AccountingLine::sum($rows), $lines);
    }

    /** @param  iterable<array{label: string, reference: ?string, amount_sen: int, detail: array<string, mixed>}>  $rows */
    private function lineCsv(iterable $rows): string
    {
        return $this->temporary[] = Csv::toFile(['Item', 'Reference', 'Amount (RM)', 'Detail'], LazyCollection::make(fn () => yield from $rows)->map(
            fn (array $r) => [$r['label'], $r['reference'] ?? '', Csv::rm($r['amount_sen']), $r['detail'] === [] ? '' : json_encode($r['detail'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
        ));
    }

    /**
     * Decision 9: the month-end snapshot of each API supplier with a ledger;
     * for a month before snapshots existed, the balance the supplier reported
     * on the month's last delivered order.
     *
     * @return list<array{supplier: string, currency: ?string, reported: ?string, ledger: string, difference: ?string, taken_at: ?string, source: string, in_flight: list<string>, note: ?string}>
     */
    private function supplierRows(int $year, int $month): array
    {
        $period = Carbon::create($year, $month, 1)->toDateString();
        [, $toExclusive] = MonthlyAccountingSummaryService::monthBounds($year, $month);
        $suppliers = Supplier::query()->apiBacked()->whereIn('id', SupplierLedgerEntry::query()->select('supplier_id'))->orderBy('id')->get();

        return $suppliers->map(function (Supplier $supplier) use ($period, $toExclusive) {
            $snapshot = SupplierBalanceSnapshot::query()->where('supplier_id', $supplier->id)->whereDate('period_month', $period)->first();
            if ($snapshot !== null) {
                return self::supplierRow($supplier, $snapshot->reported_balance, $snapshot->ledger_balance, $snapshot->taken_at->copy()->setTimezone(MalaysiaTime::TIMEZONE)->format('Y-m-d H:i'),
                    $snapshot->source === SupplierBalanceSnapshot::SOURCE_API ? 'balance call at the month end' : "supplier's balance on the month's last order", $snapshot->in_flight, $snapshot->note,
                    self::recordedAfterSnapshot($supplier, $snapshot, $toExclusive));
            }

            $last = $this->supplierBalances->lastOrderBalance($supplier, $toExclusive);

            return $last === null
                ? self::supplierRow($supplier, null, null, null, 'not recorded', [], 'No snapshot for this month and no delivered order with a reported balance.')
                : self::supplierRow($supplier, $last['reported'], $last['ledger'], null, "supplier's balance on the month's last order", [], "Rebuilt from {$last['order_number']}: the month predates the month-end snapshot.");
        })->values()->all();
    }

    /** @param  list<string>  $reconciling */
    private static function supplierRow(Supplier $supplier, ?string $reported, ?string $ledger, ?string $takenAt, string $source, array $inFlight, ?string $note, array $reconciling = []): array
    {
        return [
            'supplier' => $supplier->name, 'currency' => $supplier->currency, 'reported' => $reported, 'ledger' => $ledger ?? '',
            'difference' => $reported === null || $ledger === null ? null : bcsub($reported, $ledger, 4),
            'taken_at' => $takenAt, 'source' => $source, 'in_flight' => $inFlight, 'note' => $note, 'reconciling' => $reconciling,
        ];
    }

    /**
     * ADR-083 2026-12-04 addendum, decision 6: a top-up dated in the month but
     * recorded after the snapshot is in the close's supplier prepaid line (it
     * counts a top-up by `transferred_on`) and not in the snapshot's ledger,
     * which is our ledger at that instant. Listed so the two figures reconcile.
     *
     * @return list<string>
     */
    private static function recordedAfterSnapshot(Supplier $supplier, SupplierBalanceSnapshot $snapshot, Carbon $toExclusive): array
    {
        $lastDay = $toExclusive->copy()->setTimezone(MalaysiaTime::TIMEZONE)->subDay()->toDateString();

        return SupplierTransfer::query()->where('supplier_id', $supplier->id)->whereNull('voided_at')
            ->where('transferred_on', '<=', $lastDay)->where('created_at', '>', $snapshot->taken_at)
            ->orderBy('id')->get()
            ->map(fn (SupplierTransfer $t) => sprintf('Top-up #%d dated %s, recorded %s: %s %s, in the close\'s supplier prepaid but not in this ledger figure.',
                $t->id, $t->transferred_on->format('Y-m-d'),
                $t->created_at->copy()->setTimezone(MalaysiaTime::TIMEZONE)->format('Y-m-d H:i'), $supplier->currency, number_format((float) $t->netForeignReceived(), 2)))
            ->all();
    }

    private function temporaryFile(): string
    {
        return $this->temporary[] = tempnam(sys_get_temp_dir(), 'pack-');
    }

    /** Two KOLs, affiliates or proofs can share a file name; the second gets "-2", never the first one's place. */
    private function freeName(string $name): string
    {
        ['dirname' => $folder, 'filename' => $base] = $parts = pathinfo($name);
        $extension = isset($parts['extension']) ? '.'.$parts['extension'] : '';
        for ($n = 2, $free = $name; isset($this->names[mb_strtolower($free)]); $n++) {
            $free = ($folder === '.' ? '' : "{$folder}/")."{$base}-{$n}{$extension}";
        }
        $this->names[mb_strtolower($free)] = true;

        return $free;
    }
}
