<?php

namespace App\Services\Reseller;

use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\PlatformSettings;
use App\Models\Reseller;
use App\Models\ResellerRebateMilestone;
use App\Models\WalletTopupAttempt;
use App\Models\WalletTopupReceipt;
use App\Services\Accounting\AccountingFileStore;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\PartnerApplication\SelfServeActivation;
use App\Services\Payment\AttemptPaymentOutcome;
use App\Services\Payment\Charge;
use App\Services\Reseller\Bot\ResellerBotWalletTopupNotifier;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use LogicException;

/**
 * ADR-073: the ONE seam for every `Reseller` (wallet) money read/write —
 * mirrors `AffiliateEarningsService`'s own role for `Affiliate`.
 * `ledger_entries` has no `reseller_id` column; every read here filters
 * `owner_type`/`owner_id` explicitly against the `Reseller` passed in.
 *
 * PR-C shipped `manualCredit()` (decision 3b — admin-mediated top-up).
 * PR-G adds `completeTopup()` (decision 3a — the self-serve CHIP path's
 * own webhook-driven credit, `PaymentWebhookController`'s third fallback
 * branch) — both write the same `wallet_topup` ledger type, so reporting
 * never has a gap regardless of path. `wallet_debit` (PR-D) and
 * `wallet_refund` (PR-D's retry-then-refund terminal action) are the
 * other two decision-2 entry types — neither is written from this
 * service.
 */
final class ResellerWalletService
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly ResellerBotWalletTopupNotifier $botNotifier,
        private readonly SelfServeActivation $selfServe,
    ) {}

    public function balance(Reseller $reseller): int
    {
        return $this->ledger->balance(LedgerOwnerType::ResellerWallet, $reseller->id);
    }

    /**
     * ADR-131 decision 4: what this reseller may add right now. The cap is
     * the reseller's own override or the platform default; headroom is how
     * much more the balance can take (never negative, a balance can sit
     * above a cap that was lowered later).
     *
     * @return array{min_topup_sen: int, max_topup_sen: int, balance_cap_sen: int, headroom_sen: int}
     */
    public function limits(Reseller $reseller): array
    {
        $settings = PlatformSettings::current();
        $cap = (int) ($reseller->balance_cap_sen ?? $settings->balance_cap_default_sen);

        return [
            'min_topup_sen' => ResellerWalletTopupService::MIN_AMOUNT_SEN,
            'max_topup_sen' => (int) $settings->topup_max_sen,
            'balance_cap_sen' => $cap,
            'headroom_sen' => max(0, $cap - $this->balance($reseller)),
        ];
    }

    /**
     * ADR-131 decision 5: the ONE limits check, used by the CHIP top-up start
     * and the admin manual credit. `LedgerService::credit()` takes no lock,
     * so this takes the reseller's own `ledger_accounts` mutex (the row
     * `initiate()` and `debit()` already lock) before it reads the balance;
     * the caller must be inside the transaction that then writes, or two
     * concurrent credits could both pass. `completeTopup` and the order
     * `wallet_refund` never call this: that money is already received or
     * already owed, and is not refused (decision 6).
     *
     * @throws WalletTopupOverMaximumException
     * @throws WalletBalanceCapExceededException
     */
    public function assertWithinLimits(Reseller $reseller, int $amountSen): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('assertWithinLimits() must run inside the transaction that writes the credit.');
        }

        LedgerAccount::query()
            ->where('owner_type', LedgerOwnerType::ResellerWallet->value)
            ->where('owner_id', $reseller->id)
            ->lockForUpdate()
            ->firstOrFail();

        $limits = $this->limits($reseller);

        if ($amountSen > $limits['max_topup_sen']) {
            throw new WalletTopupOverMaximumException($limits['max_topup_sen']);
        }

        if ($amountSen > $limits['headroom_sen']) {
            throw new WalletBalanceCapExceededException($limits['balance_cap_sen'], $limits['headroom_sen']);
        }
    }

    /**
     * The reseller's own wallet ledger history, newest first — same
     * shape as `AffiliateEarningsService::ledgerEntries()`.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function ledgerEntries(Reseller $reseller, int $perPage = 20): LengthAwarePaginator
    {
        $page = LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::ResellerWallet->value)
            ->where('owner_id', $reseller->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        // Batch-load receipt filenames for this page's rows rather than
        // one query per row — only entries with a receipt attached
        // (reference_type = 'wallet_topup_receipt') need one.
        $receiptIds = $page->getCollection()
            ->where('reference_type', 'wallet_topup_receipt')
            ->pluck('reference_id')
            ->filter()
            ->all();
        $receiptNames = $receiptIds === []
            ? []
            : WalletTopupReceipt::query()->whereIn('id', $receiptIds)->pluck('original_name', 'id');

        // Same batch-load shape for order-linked entries (wallet_debit /
        // wallet_refund, both stamped reference_type = 'order' with
        // reference_id = orders.id — ResellerOrderPlacementService /
        // Admin\OrderController's refund path) — the portal shows the
        // customer-facing order_number, never the internal id.
        $orderIds = $page->getCollection()
            ->where('reference_type', 'order')
            ->pluck('reference_id')
            ->filter()
            ->all();
        $orderNumbers = $orderIds === []
            ? []
            : Order::query()->whereIn('id', $orderIds)->pluck('order_number', 'id');

        // ADR-131 decision 9: a CHIP top-up's receipt number is built from its attempt reference.
        $attemptIds = $page->getCollection()
            ->where('reference_type', 'wallet_topup_attempt')
            ->pluck('reference_id')
            ->filter()
            ->all();
        $attemptReferences = $attemptIds === []
            ? []
            : WalletTopupAttempt::query()->whereIn('id', $attemptIds)->pluck('reference', 'id');

        // ADR-139 decision 43: a rebate line reads "Rebate, RM5,000 step (Nov 2026)". The detail is
        // read from its milestone row: the credit carries no reason, which keeps it under the
        // dedupe_key backstop (a reason would exempt it).
        $milestoneIds = $page->getCollection()->where('reference_type', 'rebate_milestone')->pluck('reference_id')->filter()->all();
        $milestones = $milestoneIds === [] ? collect() : ResellerRebateMilestone::query()->with('ladder')->whereIn('id', $milestoneIds)->get()->keyBy('id');

        return $page->through(fn (LedgerEntry $entry): array => [
            'id' => $entry->id,
            'type' => $entry->type,
            'amount' => $entry->amount,
            'reference_type' => $entry->reference_type,
            'reference_id' => $entry->reference_id,
            'receipt_name' => $entry->reference_type === 'wallet_topup_receipt'
                ? ($receiptNames[$entry->reference_id] ?? null)
                : null,
            'receipt_number' => ResellerWalletReceiptService::numberFor(
                $entry,
                $entry->reference_type === 'wallet_topup_attempt' ? ($attemptReferences[$entry->reference_id] ?? null) : null,
            ),
            'order_number' => $entry->reference_type === 'order'
                ? ($orderNumbers[$entry->reference_id] ?? null)
                : null,
            'rebate' => ($m = $entry->reference_type === 'rebate_milestone' ? $milestones->get($entry->reference_id) : null) === null ? null : [
                'period' => $m->period->format('Y-m'),
                'kind' => $m->kind,
                'step' => $m->step,
                'threshold_sen' => $m->kind === ResellerRebateMilestone::KIND_STEP ? (int) ($m->ladder?->steps[$m->step - 1]['threshold_sen'] ?? 0) : null,
            ],
            'reason' => $entry->reason,
            'created_at' => $entry->created_at?->toIso8601String(),
        ]);
    }

    /**
     * ADR-073 decision 3(b): admin manual-credit. Stores the optional
     * receipt file first (if any), then the receipt row and the ledger
     * credit in one transaction. `AccountingFileStore` deletes the file
     * again if that write fails, including the idempotent replay below.
     *
     * 2026-09-29 audit (Wave 5 Low): `$idempotencyKey` is minted once per
     * open credit form — a double-click or client retry returns the first
     * entry instead of crediting twice. The unique index on
     * `ledger_entries.idempotency_key` is the real guard; the lookup is
     * only the fast path.
     */
    public function manualCredit(
        Reseller $reseller,
        int $amountSen,
        ?string $note,
        ?UploadedFile $receipt,
        int $adminUserId,
        string $idempotencyKey,
    ): LedgerEntry {
        $existing = LedgerEntry::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existing !== null) {
            return $existing;
        }

        try {
            return $this->writeManualCredit($reseller, $amountSen, $note, $receipt, $adminUserId, $idempotencyKey);
        } catch (UniqueConstraintViolationException) {
            return LedgerEntry::query()->where('idempotency_key', $idempotencyKey)->firstOrFail();
        }
    }

    private function writeManualCredit(
        Reseller $reseller,
        int $amountSen,
        ?string $note,
        ?UploadedFile $receipt,
        int $adminUserId,
        string $idempotencyKey,
    ): LedgerEntry {
        $disk = config('filesystems.wallet_receipts_disk');

        return AccountingFileStore::storeThen($receipt, $disk, 'wallet-topup-receipts', now(), fn (?string $path) => DB::transaction(function () use ($reseller, $amountSen, $note, $receipt, $adminUserId, $idempotencyKey, $disk, $path) {
            // ADR-131 decision 2: a manual credit is a top-up like any other.
            $this->assertWithinLimits($reseller, $amountSen);

            $receiptRow = $path === null ? null : WalletTopupReceipt::query()->create([
                'disk' => $disk,
                'path' => $path,
                'original_name' => $receipt->getClientOriginalName(),
                'mime_type' => $receipt->getMimeType(),
                'size_bytes' => $receipt->getSize(),
                'uploaded_by' => $adminUserId,
            ]);

            return $this->ledger->credit(
                LedgerOwnerType::ResellerWallet,
                $reseller->id,
                $amountSen,
                WalletEntryType::Topup->value,
                referenceType: $receiptRow !== null ? 'wallet_topup_receipt' : null,
                referenceId: $receiptRow?->id,
                createdBy: $adminUserId,
                reason: $note,
                idempotencyKey: $idempotencyKey,
            );
        }));
    }

    /** Streams the receipt file back — super_admin only, enforced at the route. */
    public function download(WalletTopupReceipt $receipt)
    {
        return Storage::disk($receipt->disk)->download($receipt->path, $receipt->original_name);
    }

    /**
     * ADR-073 decision 3(a) / PR-G planning addendum decision 11: a
     * paid `WalletTopupAttempt` credits the wallet exactly once — the
     * `wallet_topup` ledger entry references the attempt itself
     * (`reference_type = 'wallet_topup_attempt'`), and repeating this
     * call for an already-`paid` attempt is a clean no-op, same posture
     * `MembershipSubscriptionService::completePaidAttempt()` and the
     * Order webhook branch already take against a duplicate CHIP
     * delivery.
     *
     * 2026-09-28 audit finding M-2: the "already paid?" check used to
     * read the caller's own (possibly stale) copy of $attempt with no
     * lock, so the CHIP webhook and
     * ReconcilePendingWalletTopupsCommand's 15-minute backstop could
     * both observe `pending` and both credit — a real double credit,
     * proven by ResellerWalletTopupCompleteConcurrencyTest. The cheap
     * pre-check below is now just an optimisation (skip opening a
     * transaction for the common already-processed case); the actual
     * guard is the re-read under lockForUpdate() inside the transaction.
     */
    /**
     * ADR-135 decision 11: the one place a gateway's "paid" answer about a
     * top-up is applied. The CHIP webhook, the reconcile sweep and Re-check
     * with CHIP all call this; the amount check lives here, not in callers.
     * A late payment on a failed or expired attempt is still credited.
     */
    public function applyPaid(WalletTopupAttempt $attempt, ?Charge $charge, ?int $gatewayFeeSen): AttemptPaymentOutcome
    {
        if ($attempt->status === WalletTopupAttemptStatus::Paid) {
            return AttemptPaymentOutcome::AlreadyProcessed;
        }

        // Defense-in-depth: chip_payment_ref already binds the answer to one
        // fixed-amount purchase; a mismatch (a missing amount included) never credits.
        if (! $attempt->expectedCharge()->equals($charge)) {
            Log::error('Wallet top-up paid answer rejected: amount mismatch', [
                'wallet_topup_reference' => $attempt->reference,
                'expected' => (string) $attempt->expectedCharge(),
                'received' => $charge === null ? null : (string) $charge,
            ]);

            return AttemptPaymentOutcome::AmountMismatch;
        }

        if (! $this->completeTopup($attempt, $gatewayFeeSen)) {
            return AttemptPaymentOutcome::AlreadyProcessed;
        }

        return Reseller::onlyTrashed()->whereKey($attempt->reseller_id)->exists()
            ? AttemptPaymentOutcome::AppliedToClosedAccount
            : AttemptPaymentOutcome::Applied;
    }

    /**
     * ADR-135 decision 8b: the one place a pending top-up ends unpaid, the
     * counterpart of completeTopup(). Every writer (the gateway-call failure,
     * failPendingIfFinal, cancel, the webhook, reconcile) comes here. The
     * conditional move out of `pending` loses safely to a Paid that committed
     * first; only the winner tells a `.topupbaki` group.
     */
    public function markEnded(WalletTopupAttempt $attempt, WalletTopupEndCause $cause): bool
    {
        if (! $attempt->leavePending($cause->status(), ['end_cause' => $cause->value])) {
            return false;
        }

        Log::info('Wallet top-up ended unpaid', ['wallet_topup_reference' => $attempt->reference, 'cause' => $cause->value]);

        $this->botNotifier->notifyEnded($attempt, $cause);

        return true;
    }

    /**
     * @param  int|null  $gatewayFeeSen  the fee CHIP reported (ADR-127 F2)
     * @return bool whether this call credited (false: already paid)
     */
    public function completeTopup(WalletTopupAttempt $attempt, ?int $gatewayFeeSen = null): bool
    {
        if ($attempt->status === WalletTopupAttemptStatus::Paid) {
            return false;
        }

        $credited = DB::transaction(function () use ($attempt, $gatewayFeeSen) {
            $locked = WalletTopupAttempt::query()->lockForUpdate()->findOrFail($attempt->id);

            if ($locked->status === WalletTopupAttemptStatus::Paid) {
                return false;
            }

            // ADR-133 2026-12-23 addendum: a self-serve first top-up takes its application's lock
            // before the credit, so two first payments of one account queue on that one row
            // (SelfServeFirstTopupConcurrencyTest found the deadlock when it came after).
            if ($locked->first_tier_id !== null) {
                $this->selfServe->lockApplication($locked);
            }

            $this->ledger->credit(
                LedgerOwnerType::ResellerWallet,
                $locked->reseller_id,
                $locked->amount_sen,
                WalletEntryType::Topup->value,
                referenceType: 'wallet_topup_attempt',
                referenceId: $locked->id,
            );

            $locked->update(['status' => WalletTopupAttemptStatus::Paid->value, 'gateway_fee_sen' => $gatewayFeeSen]);

            // ADR-133 2026-12-23 addendum: a self-serve first top-up opens its account, in this
            // transaction, so the credit and the tier it paid for commit together.
            if ($locked->first_tier_id !== null) {
                $this->selfServe->onFirstTopupPaid($locked);
            }

            return true;
        });

        if (! $credited) {
            return false;
        }

        $attempt->refresh();

        // ADR-131 decision 6: paid money is never refused, but a payment that reaches a closed
        // account is stranded money someone must send back, so it is loud.
        if (Reseller::onlyTrashed()->whereKey($attempt->reseller_id)->exists()) {
            Log::critical('A paid Add Balance payment was credited to a closed reseller account. Refund it to the payer.', [
                'reseller_id' => $attempt->reseller_id,
                'wallet_topup_attempt_id' => $attempt->id,
                'amount_sen' => $attempt->amount_sen,
            ]);
        }

        // ADR-076 PR-H decision 2 — a paid top-up fires no event, so the
        // "top-up berjaya" WhatsApp reply is sent from here, the one seam
        // both completion paths (CHIP webhook + reconcile backstop)
        // share. A no-op unless this attempt was started via `.topupbaki`
        // (a `reseller_bot_wallet_topups` row exists); `notified_at`
        // guards a webhook redelivery.
        $this->botNotifier->notifyPaid($attempt);

        return true;
    }
}
