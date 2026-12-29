<?php

namespace App\Services\Accounting;

use App\Models\AccountingEvidence;
use App\Models\AccountingPeriodClose;
use App\Models\BudgetEnvelopePosting;
use App\Models\CashAccount;
use App\Models\LedgerEntry;
use App\Models\SupplierTransfer;
use App\Models\VoucherCashRefund;
use App\Models\WalletTopupReceipt;
use App\Models\Withdrawal;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Withdrawal\WithdrawalStatus;
use App\Support\MalaysiaTime;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * ADR-083 2026-11-25 addendum, decisions 5 and 6. The one place that knows
 * which records moved real money, what proof each carries, and how late
 * proof or a written reason is added.
 *
 * A record has proof when its own file exists on its disk, or an evidence
 * row holds a file that exists, or an evidence row holds a written reason.
 * Existence is checked, not just the column: two September receipts once
 * pointed at files that were not in the bucket. A file found once is
 * remembered, because the app never replaces or deletes a stored file;
 * a missing one is asked for on every read. The close and the pack ask
 * R2 every time (`fresh`), and forget a file they can't find (ADR-083
 * 2026-11-25 Monthly Summary speed addendum, decision 1).
 */
final class AccountingEvidenceService
{
    /** A written reason must say something; "n/a" is not a reason. */
    public const MIN_NOTE_LENGTH = 10;

    /**
     * The month's real-money records with no usable proof: `proofsFor()`
     * with a problem. The close gate and the month-end pack read the same rows.
     *
     * @return list<array{subject_type: string, subject_label: string, subject_id: int, date: string, amount_sen: int, description: string, problem: 'no_proof'|'file_missing'}>
     */
    public function gapsFor(int $year, int $month, bool $fresh = false): array
    {
        return array_values(array_map(
            fn (array $p) => array_intersect_key($p, array_flip(['subject_type', 'subject_label', 'subject_id', 'date', 'amount_sen', 'description', 'problem'])),
            array_filter($this->proofsFor($year, $month, $fresh), fn (array $p) => $p['problem'] !== null),
        ));
    }

    /**
     * Every real-money record of the month with all of its proof: its own
     * file and any evidence (files and written reasons), each file marked
     * as found or not. `problem` is null when the record is proved.
     *
     * @return list<array{subject_type: string, subject_label: string, subject_id: int, date: string, amount_sen: int, description: string, problem: ?string, files: list<array{disk: string, path: string, name: string, exists: bool}>, notes: list<string>}>
     */
    public function proofsFor(int $year, int $month, bool $fresh = false): array
    {
        $records = collect(EvidenceSubject::cases())->flatMap(fn (EvidenceSubject $subject) => $this->records($subject, $year, $month));
        $evidence = AccountingEvidence::query()
            ->whereIn('subject_type', $records->pluck('subject_type')->unique()->map->value->all())
            ->orderBy('id')
            ->get()
            ->groupBy(fn (AccountingEvidence $e) => $e->subject_type->value.':'.$e->subject_id);
        $disk = config('filesystems.accounting_disk');

        return $records
            ->map(function (array $r) use ($evidence, $disk, $fresh) {
                $rows = $evidence->get($r['subject_type']->value.':'.$r['id'], collect());
                // Stored files have random names; the pack names a record's own file by what it is.
                $files = collect($r['file'] === null ? [] : [['disk' => $r['file']['disk'], 'path' => $r['file']['path'], 'name' => 'receipt.'.pathinfo($r['file']['path'], PATHINFO_EXTENSION)]])
                    ->concat($rows->whereNotNull('path')->map(fn (AccountingEvidence $e) => ['disk' => $disk, 'path' => $e->path, 'name' => "added-{$e->id}-".($e->original_name ?? basename($e->path))]))
                    ->map(fn (array $f) => [...$f, 'exists' => $this->fileExists($f['disk'], $f['path'], $fresh)])
                    ->values()->all();
                $notes = $rows->whereNotNull('note')->pluck('note')->values()->all();
                $proved = $notes !== [] || collect($files)->contains('exists', true);

                return [
                    'subject_type' => $r['subject_type']->value,
                    'subject_label' => $r['subject_type']->label(),
                    'subject_id' => $r['id'],
                    'date' => $r['date'],
                    'amount_sen' => $r['amount_sen'],
                    'description' => $r['description'],
                    'problem' => $proved ? null : ($files === [] ? 'no_proof' : 'file_missing'),
                    'files' => $files,
                    'notes' => $notes,
                ];
            })
            ->sortBy([['date', 'asc'], ['subject_type', 'asc'], ['subject_id', 'asc']])
            ->values()
            ->all();
    }

    private function fileExists(string $disk, string $path, bool $fresh): bool
    {
        $key = "accounting-file-found:{$disk}:{$path}";
        if (! $fresh && Cache::get($key) === true) {
            return true;
        }

        $exists = Storage::disk($disk)->exists($path);
        $exists ? Cache::forever($key, true) : Cache::forget($key);

        return $exists;
    }

    /**
     * Adds a proof file or a written reason. Allowed on a closed month: it
     * moves no money and changes no figure, only what the month can show.
     */
    public function add(EvidenceSubject $subject, int $subjectId, ?UploadedFile $file, ?string $note, int $adminUserId): AccountingEvidence
    {
        $note = $note === null ? null : trim($note);
        if ($file === null && mb_strlen((string) $note) < self::MIN_NOTE_LENGTH) {
            throw ValidationException::withMessages(['note' => ['Attach the proof, or write why there is none (at least '.self::MIN_NOTE_LENGTH.' characters).']]);
        }

        $record = $this->records($subject, null, null, $subjectId)->first()
            ?? throw ValidationException::withMessages(['subject_id' => ['This record did not move real money, so it needs no proof.']]);

        $evidence = AccountingFileStore::storeThen($file, config('filesystems.accounting_disk'), 'accounting/evidence', $record['date'],
            fn (?string $path) => AccountingEvidence::query()->create([
                'subject_type' => $subject,
                'subject_id' => $subjectId,
                'path' => $path,
                'original_name' => $file?->getClientOriginalName(),
                'note' => $note === '' ? null : $note,
                'created_by' => $adminUserId,
            ]));

        // Decision 6: proof added to a closed month makes its pack the next version. Resolved here,
        // not injected: the pack builder reads this service, so injecting would be a cycle.
        app(MonthEndPackService::class)->requestForDate($record['date'], "Proof added for {$subject->label()} #{$subjectId}");

        return $evidence;
    }

    /**
     * The records of one kind that need proof, for one Malaysia month, or one record by id.
     *
     * @return Collection<int, array{subject_type: EvidenceSubject, id: int, date: string, amount_sen: int, description: string, file: ?array{disk: string, path: string}}>
     */
    private function records(EvidenceSubject $subject, ?int $year, ?int $month, ?int $id = null): Collection
    {
        [$from, $to] = $year === null ? [null, null] : MonthlyAccountingSummaryService::monthBounds($year, $month);
        $firstDay = $from?->copy()->setTimezone(MalaysiaTime::TIMEZONE)->toDateString();
        $nextFirstDay = $to?->copy()->setTimezone(MalaysiaTime::TIMEZONE)->toDateString();
        $disk = config('filesystems.accounting_disk');
        $own = fn (?string $path, ?string $onDisk = null) => $path === null ? null : ['disk' => $onDisk ?? $disk, 'path' => $path];
        $klDay = fn ($instant) => Carbon::parse($instant)->setTimezone(MalaysiaTime::TIMEZONE)->toDateString();
        $row = fn (int $rowId, string $date, int $amount, string $description, ?array $file) => [
            'subject_type' => $subject, 'id' => $rowId, 'date' => $date, 'amount_sen' => $amount, 'description' => $description, 'file' => $file,
        ];

        return match ($subject) {
            EvidenceSubject::BankStatement => $this->bankStatements($year, $month, $id)
                ->map(fn (array $s) => $row($s['id'], $s['date'], $s['balance_sen'], "{$s['name']}, balance at the end of {$s['label']}", null)),

            EvidenceSubject::EnvelopePosting => BudgetEnvelopePosting::query()
                ->whereIn('type', EnvelopePostingType::realMoney())
                ->whereNull('reverses_posting_id')
                // ADR-148 S18: a payout's posting carries no proof of its own; the proof is on the withdrawal.
                ->whereNull('withdrawal_id')
                ->whereNotExists(fn ($q) => $q->from('budget_envelope_postings as reversal')->whereColumn('reversal.reverses_posting_id', 'budget_envelope_postings.id'))
                ->when($id, fn ($q) => $q->whereKey($id))
                ->when($firstDay, fn ($q) => $q->where('transaction_date', '>=', $firstDay)->where('transaction_date', '<', $nextFirstDay))
                ->get()
                ->map(fn (BudgetEnvelopePosting $p) => $row($p->id, $p->transaction_date->toDateString(), (int) $p->amount_sen, $p->type->label().': '.$p->description, $own($p->receipt_path))),

            EvidenceSubject::SupplierTransfer => SupplierTransfer::query()
                ->with('supplier:id,name')
                ->whereNull('voided_at')
                ->when($id, fn ($q) => $q->whereKey($id))
                ->when($firstDay, fn ($q) => $q->where('transferred_on', '>=', $firstDay)->where('transferred_on', '<', $nextFirstDay))
                ->get()
                ->map(fn (SupplierTransfer $t) => $row($t->id, $t->transferred_on->toDateString(), (int) $t->amount_myr_sent, 'Transfer to '.($t->supplier?->name ?? 'supplier')." via {$t->source_channel}", $own($t->receipt_path))),

            EvidenceSubject::WalletManualCredit, EvidenceSubject::WalletClosureRefund => $this->walletEntries($subject, $from, $to, $id)
                ->map(fn (LedgerEntry $e) => $row($e->id, $klDay($e->created_at), abs((int) $e->amount), $subject->label()." for reseller #{$e->owner_id}".($e->reason ? " — {$e->reason}" : ''), $this->walletReceipt($e))),

            EvidenceSubject::VoucherCashRefund => VoucherCashRefund::query()
                ->with('voucher:id,code')
                ->when($id, fn ($q) => $q->whereKey($id))
                ->when($from, fn ($q) => $q->where('created_at', '>=', $from)->where('created_at', '<', $to))
                ->get()
                ->map(fn (VoucherCashRefund $r) => $row($r->id, $r->transferred_on->toDateString(), (int) $r->amount_sen, "Voucher {$r->voucher?->code} refunded, bank ref {$r->bank_reference}", $own($r->proof_path))),

            EvidenceSubject::Withdrawal => Withdrawal::query()
                ->where('status', WithdrawalStatus::Completed->value)
                ->whereNotNull('processed_at')
                ->when($id, fn ($q) => $q->whereKey($id))
                ->when($from, fn ($q) => $q->where('processed_at', '>=', $from)->where('processed_at', '<', $to))
                ->get()
                ->map(fn (Withdrawal $w) => $row($w->id, $w->transferred_on?->toDateString() ?? $klDay($w->processed_at), (int) $w->amount, ucfirst($w->owner_type)." payout #{$w->id} to {$w->bank_account_holder}", $own($w->proof_path))),
        };
    }

    /** A cash account and a month in one id, so its evidence sits in the same append-only table: account 7, December 2026 is 7202612. */
    public static function bankStatementId(int $cashAccountId, int $year, int $month): int
    {
        return $cashAccountId * 1_000_000 + $year * 100 + $month;
    }

    /**
     * The cash accounts whose statement for this month is attached as a file
     * that exists. A written reason alone does not count.
     *
     * @param  list<int>  $cashAccountIds
     * @return list<int>
     */
    public function accountsWithStatementFile(array $cashAccountIds, int $year, int $month, bool $fresh = false): array
    {
        $account = [];
        foreach ($cashAccountIds as $id) {
            $account[self::bankStatementId($id, $year, $month)] = $id;
        }

        return AccountingEvidence::query()
            ->where('subject_type', EvidenceSubject::BankStatement)->whereIn('subject_id', array_keys($account))->whereNotNull('path')
            ->get(['subject_id', 'path'])
            ->filter(fn (AccountingEvidence $e) => $this->fileExists(config('filesystems.accounting_disk'), $e->path, $fresh))
            ->map(fn (AccountingEvidence $e) => $account[$e->subject_id])
            ->unique()->values()->all();
    }

    /**
     * ADR-083 2026-12-29 addendum, decision 8: one statement per cash account per
     * ended month. An open month asks for the accounts its close will ask a
     * balance for; a closed one for the accounts it closed with.
     *
     * @return Collection<int, array{id: int, name: string, balance_sen: int, date: string, label: string}>
     */
    private function bankStatements(?int $year, ?int $month, ?int $id): Collection
    {
        if ($id !== null) {
            [$year, $month] = [intdiv($id % 1_000_000, 100), $id % 100];
        }
        if ($month < 1 || $month > 12) {
            return collect();
        }

        $first = Carbon::create($year, $month, 1);
        $ended = $first->copy()->addMonthNoOverflow()->toDateString() <= now(MalaysiaTime::TIMEZONE)->toDateString();
        if (! $ended || $first->toDateString() < MonthCloseService::FIRST_PERIOD) {
            return collect();
        }

        $close = AccountingPeriodClose::query()->active()->whereDate('period_month', $first->toDateString())->first();
        $accounts = $close?->cash_balances ?? CashAccount::query()->where('is_active', true)->orderBy('id')->get()
            ->map(fn (CashAccount $a) => ['cash_account_id' => $a->id, 'name' => $a->name, 'balance_sen' => 0])->all();

        return collect($accounts)
            ->map(fn (array $a) => [
                'id' => self::bankStatementId((int) $a['cash_account_id'], $year, $month),
                'name' => $a['name'],
                'balance_sen' => (int) $a['balance_sen'],
                'date' => $first->copy()->endOfMonth()->toDateString(),
                'label' => $first->format('F Y'),
            ])
            ->when($id !== null, fn (Collection $c) => $c->where('id', $id))
            ->values();
    }

    /** @return Collection<int, LedgerEntry> */
    private function walletEntries(EvidenceSubject $subject, ?Carbon $from, ?Carbon $to, ?int $id): Collection
    {
        return LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::ResellerWallet->value)
            ->when($subject === EvidenceSubject::WalletManualCredit,
                // The same selection as the Register's manual-credit rows: a top-up with no CHIP attempt behind it.
                fn ($q) => $q->where('type', 'wallet_topup')->where(fn ($q) => $q->whereNull('reference_type')->orWhere('reference_type', '!=', 'wallet_topup_attempt')),
                fn ($q) => $q->where('type', 'wallet_closure_refund'))
            ->when($id, fn ($q) => $q->whereKey($id))
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from)->where('created_at', '<', $to))
            ->get();
    }

    /** @return ?array{disk: string, path: string} */
    private function walletReceipt(LedgerEntry $entry): ?array
    {
        if ($entry->reference_type !== 'wallet_topup_receipt') {
            return null;
        }
        $receipt = WalletTopupReceipt::query()->find($entry->reference_id);

        return $receipt === null ? null : ['disk' => $receipt->disk, 'path' => $receipt->path];
    }
}
