<?php

namespace App\Services\Voucher;

use App\Models\Affiliate;
use App\Models\Order;
use App\Models\Voucher;
use App\Models\VoucherCashRefund;
use App\Models\VoucherMerge;
use App\Models\VoucherRedemption;
use App\Services\Accounting\AccountingFileStore;
use App\Services\Accounting\AccountingPeriod;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Payment\Charge;
use App\Support\CustomerPhone;
use App\Support\MalaysiaTime;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * ADR-024. issue() books an admin-issued voucher's full cost once, at
 * creation (a `voucher_issued` debit; a compensation voucher books none,
 * 2026-10-12 addendum) — preview()/redeem()/commit()/
 * restore() never write a `ledger_entries` row themselves; they only
 * move bookkeeping about which part of that already-booked liability
 * is currently spent.
 *
 * ADR-060 PR-4d, decision 5: every voucher carries an `affiliate_id`
 * (the storefront brand it was issued on) and is redeemable only on
 * that brand — issue() records it, preview()/redeem() take the
 * `Host`-resolved brand and reject a foreign-brand code, merge()
 * refuses to combine across brands. An owned brand's voucher is paid by the
 * platform; one on an affiliate's brand by that affiliate (ADR-158 decision
 * 16). `VoucherCosts` holds both, and returns the unspent part to the payer.
 */
final class VoucherService
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly VoucherCosts $costs,
    ) {}

    /**
     * The Voucher row and its ledger debit are two separate writes —
     * without a transaction, a crash/connection-drop between them
     * leaves a Voucher with no matching ledger entry, quietly breaking
     * ADR-002's "ledger is the sole source of truth" guarantee for this
     * one path. Found during the 2026-07-25 codebase audit; moved here
     * from VoucherController (which held this money-write inline)
     * during the 2026-08-24 audit, matching every other money path in
     * this class.
     */
    public function issue(
        string $customerEmail,
        int $amount,
        string $reason,
        ?string $expiresAt,
        int $createdBy,
        ?int $approvedBy,
        int $affiliateId,
        ?int $orderId = null,
        ?CustomerPhone $customerPhone = null,
        ?string $idempotencyKey = null,
        ?int $campaignId = null,
        // ADR-154 2026-12-15 PR 5 addendum, point 1: a foreign order's compensation in its own units; `$amount` is its MYR book.
        ?Charge $charge = null,
        // ADR-158 decision 16: how the affiliate agreed, when its balance pays.
        ?string $agreementNote = null,
    ): Voucher {
        $foreign = $charge !== null && $charge->currency !== 'MYR';
        // Point 5: an admin-issued voucher stays MYR.
        if ($foreign && $orderId === null) {
            throw new LogicException('Only a foreign order\'s compensation is issued in another currency.');
        }

        $payerId = $orderId === null ? $this->affiliatePayer($affiliateId, $expiresAt, $agreementNote, $campaignId) : null;

        return DB::transaction(function () use ($customerEmail, $customerPhone, $amount, $reason, $expiresAt, $createdBy, $approvedBy, $affiliateId, $orderId, $idempotencyKey, $campaignId, $charge, $foreign, $payerId, $agreementNote) {
            if ($payerId !== null) {
                $this->costs->affiliate->lock($payerId);
                // A double submit waited here: the first one's voucher is the answer, not a refusal for the money it took.
                $twin = $idempotencyKey === null ? null : Voucher::query()->where('idempotency_key', $idempotencyKey)->first();
                if ($twin !== null) {
                    return $twin;
                }
                $this->costs->affiliate->assertCanPay($payerId, $amount);
            }

            $voucher = Voucher::query()->create([
                'order_id' => $orderId,
                // ADR-004 2026-11-12 addendum, decision 2: a sandbox order moved no real money.
                'source' => $orderId !== null && Order::query()->whereKey($orderId)->where('is_test', false)->exists()
                    ? Voucher::SOURCE_CUSTOMER_CASH
                    : Voucher::SOURCE_GIFT,
                'affiliate_id' => $affiliateId,
                'charged_affiliate_id' => $payerId,
                'code' => $this->generateCode(),
                'idempotency_key' => $idempotencyKey,
                'customer_email' => $customerEmail,
                'customer_phone' => $customerPhone?->raw,
                'customer_phone_msisdn' => $customerPhone?->msisdn,
                'amount' => $amount,
                'remaining' => $amount,
                'currency' => $foreign ? $charge->currency : 'MYR',
                'charge_amount_minor' => $foreign ? $charge->minor : null,
                'charge_remaining_minor' => $foreign ? $charge->minor : null,
                'status' => 'active',
                'expires_at' => self::endOfMalaysiaDay($expiresAt),
                'reason' => $reason,
                'agreement_note' => $payerId === null ? null : $agreementNote,
                'created_by' => $createdBy,
                'approved_by' => $approvedBy,
                'campaign_id' => $campaignId,
            ]);

            // ADR-024 2026-10-12 addendum (§16 item 79): only an admin-issued
            // voucher is a platform cost. A compensation voucher (issued for
            // an order, `Voucher::scopeCompensation()`) is the customer's own
            // cash already held, so it never debits the platform ledger.
            if ($payerId !== null) {
                // ADR-158 decision 16: an affiliate's voucher leaves its own balance, and none of our books.
                $this->costs->affiliate->charge($voucher, $createdBy);
            } elseif ($orderId === null) {
                $this->ledger->credit(LedgerOwnerType::Platform, null, -$amount, 'voucher_issued', 'voucher', $voucher->id, $createdBy);
                // ADR-153 decision 4: a marketing voucher's face comes out of its envelope at once.
                $this->costs->marketing->charge($voucher, $createdBy);
            }

            return $voucher;
        });
    }

    /**
     * ADR-158 decisions 16 and 18: the affiliate whose balance pays for an
     * admin-issued voucher on this brand, or null on our own. Outside the
     * issue's transaction: its first read must be the balance lock.
     */
    private function affiliatePayer(int $affiliateId, ?string $expiresAt, ?string $agreementNote, ?int $campaignId): ?int
    {
        if (! Affiliate::query()->findOrFail($affiliateId)->paysForDiscounts()) {
            return null;
        }

        $refusals = array_filter([
            'expires_at' => $expiresAt === null ? 'A voucher the affiliate pays for needs an expiry date, so its unspent part always goes back.' : null,
            'agreement_note' => blank($agreementNote) ? 'Write how the affiliate agreed: its balance pays for this voucher.' : null,
            'campaign_id' => $campaignId !== null ? 'A voucher the affiliate pays for can\'t be part of a KOL campaign.' : null,
        ]);
        if ($refusals !== []) {
            throw ValidationException::withMessages($refusals);
        }

        // A balance can come from credits alone, with no account row to lock.
        $this->ledger->openAccount(LedgerOwnerType::Affiliate, $affiliateId);

        return $affiliateId;
    }

    /**
     * ADR-036 — admin-triggered, opt-in consolidation of two or more
     * active vouchers belonging to the same customer into one new
     * code. Mirrors restore()'s no-ledger-write shape deliberately:
     * the combined cost already sits correctly in the ledger via the
     * admin-issued sources' own `voucher_issued` debits (decision 5)
     * — issue() is never called here, so no double-booking, and no
     * reversal either since nothing is being un-booked.
     *
     * Sources are locked, verified active and same-customer, then
     * voided (`remaining = 0`, `status = 'merged'`) — never deleted,
     * matching this codebase's never-delete-audit-rows convention. The
     * new voucher's `order_id` stays null: a merge has no single
     * source order to attribute to.
     */
    /**
     * ADR-024 2026-10-13 addendum (§16 item 88): a typed expiry date means
     * "valid through the end of that Malaysia day". Stored in UTC
     * explicitly: Eloquent writes a Carbon's own wall-clock time, so a
     * Kuala Lumpur instance saved as-is would read back 8 hours late.
     */
    private static function endOfMalaysiaDay(?string $date): ?Carbon
    {
        return $date === null ? null : Carbon::createFromFormat('!Y-m-d', $date, MalaysiaTime::TIMEZONE)->setTime(23, 59, 59)->utc();
    }

    public function merge(array $voucherIds, string $reason, int $mergedBy, ?string $expiresAt): Voucher
    {
        return DB::transaction(function () use ($voucherIds, $reason, $mergedBy, $expiresAt) {
            $vouchers = Voucher::query()->whereIn('id', $voucherIds)->lockForUpdate()->get();

            if ($vouchers->count() !== count(array_unique($voucherIds))) {
                throw new InvalidVoucherException('One or more selected vouchers could not be found.');
            }

            foreach ($vouchers as $voucher) {
                $this->assertNoOpenRedemption($voucher);

                if ($voucher->status !== 'active') {
                    throw new InvalidVoucherException("Voucher {$voucher->code} is not active and cannot be merged.");
                }

                // §16 item 80: expiry is `expires_at` alone (status stays
                // `active`), and a closed month may already have booked
                // this credit as breakage — never hand it back.
                if ($voucher->isExpired()) {
                    throw new InvalidVoucherException("Voucher {$voucher->code} has expired and cannot be merged.");
                }
            }

            $this->assertSameCustomer($vouchers);
            $this->assertSameBrand($vouchers);

            // ADR-154 2026-12-15 PR 5 addendum, point 3: one currency per voucher.
            $currencies = $vouchers->map(fn (Voucher $v) => $v->currency ?? 'MYR')->unique();
            if ($currencies->count() > 1) {
                throw new InvalidVoucherException('Vouchers in different currencies can\'t be merged.');
            }
            $foreign = $vouchers->first()->isForeign();
            $totalLocal = $foreign ? (int) $vouchers->sum('charge_remaining_minor') : null;

            // ADR-004 2026-11-12 addendum, decision 2: a voucher is all the
            // customer's own money or all gift credit, never a mix.
            $sources = $vouchers->pluck('source')->unique();
            if ($sources->count() > 1) {
                throw new InvalidVoucherException('A refund voucher for a failed order can\'t be merged with gift credit.');
            }

            // ADR-036 2026-11-07 addendum: credit with no expiry is the
            // customer's own money, and a merge must not put a date on it.
            if ($expiresAt !== null && $vouchers->contains(fn (Voucher $voucher) => $voucher->expires_at === null)) {
                throw new InvalidVoucherException('These vouchers include credit with no expiry date, so the merged voucher can\'t have one.');
            }

            // ADR-158 decision 18: its unspent part belongs to one affiliate's balance, on its own expiry.
            if ($vouchers->contains(fn (Voucher $v) => $v->isAffiliatePaid())) {
                throw new InvalidVoucherException('A voucher an affiliate paid for can\'t be merged.');
            }

            // ADR-153 decision 1: a marketing voucher merges only with marketing vouchers charged to the same envelope.
            $marketing = $vouchers->map(fn (Voucher $v) => $v->isMarketing())->unique();
            if ($marketing->count() > 1) {
                throw new InvalidVoucherException('A marketing voucher can only be merged with other marketing vouchers.');
            }
            if ($marketing->sole()) {
                $envelopes = $vouchers->map(fn (Voucher $v) => $this->costs->marketing->chargeEnvelopeId($v))->unique();
                if ($envelopes->count() !== 1 || $envelopes->first() === null) {
                    throw new InvalidVoucherException('These marketing vouchers were charged to different envelopes (or not charged yet), so they can\'t be merged.');
                }
                // ADR-153 decision 3: marketing credit always ends, unless a source never did.
                if ($expiresAt === null && ! $vouchers->contains(fn (Voucher $v) => $v->expires_at === null)) {
                    throw new InvalidVoucherException('A merged marketing voucher needs an expiry date.');
                }
            }

            $reference = $vouchers->first();
            $totalRemaining = (int) $vouchers->sum('remaining');

            $target = Voucher::query()->create([
                'source' => $sources->sole(),
                'affiliate_id' => $reference->affiliate_id,
                'code' => $this->generateCode(),
                'customer_email' => $reference->customer_email,
                'customer_phone' => $reference->customer_phone,
                'customer_phone_msisdn' => $reference->customer_phone_msisdn,
                'amount' => $totalRemaining,
                'remaining' => $totalRemaining,
                'currency' => $currencies->sole(),
                'charge_amount_minor' => $totalLocal,
                'charge_remaining_minor' => $totalLocal,
                'status' => 'active',
                'expires_at' => self::endOfMalaysiaDay($expiresAt),
                'reason' => $reason,
                'created_by' => $mergedBy,
                'approved_by' => null,
            ]);

            foreach ($vouchers as $voucher) {
                $voucher->remaining = 0;
                $voucher->charge_remaining_minor = $foreign ? 0 : null;
                $voucher->status = 'merged';
                $voucher->save();

                VoucherMerge::query()->create([
                    'source_voucher_id' => $voucher->id,
                    'target_voucher_id' => $target->id,
                    'reason' => $reason,
                    'merged_by' => $mergedBy,
                ]);
            }

            return $target;
        });
    }

    /**
     * ADR-036 2026-11-07 addendum (PRD §16 item 168): a voucher an order is
     * still using can't be merged or revoked, because restore() would give
     * that value back to a voucher nobody can spend, and the books would
     * lose it too. Caller holds the voucher lock.
     *
     * A plain read on purpose. restore() locks the redemption and then the
     * voucher, so a locking read here would deadlock with it. A plain read
     * is enough: every reservation takes the voucher lock, so it committed
     * before ours, and this is the transaction's first plain read, so its
     * snapshot starts after that lock. A stale `reserved` can only refuse.
     */
    private function assertNoOpenRedemption(Voucher $voucher): void
    {
        $open = VoucherRedemption::query()
            ->with('order:id,order_number')
            ->where('voucher_id', $voucher->id)
            ->where('status', 'reserved')
            ->first();

        if ($open !== null) {
            throw new InvalidVoucherException("Order {$open->order->order_number} is still using voucher {$voucher->code}. Wait for it to finish, or resolve the order first.");
        }
    }

    /**
     * Same email/phone equivalence rule assertUsable() already applies
     * to a single voucher — extended here to require every selected
     * voucher agree with the first on customer identity, so a merge
     * can never silently combine two unrelated customers' vouchers.
     */
    private function assertSameCustomer(Collection $vouchers): void
    {
        $reference = $vouchers->first();

        foreach ($vouchers as $voucher) {
            $emailMatches = Str::lower($voucher->customer_email) === Str::lower($reference->customer_email);
            $phoneMatches = $voucher->customer_phone_msisdn !== null
                && $voucher->customer_phone_msisdn === $reference->customer_phone_msisdn;

            if (! $emailMatches && ! $phoneMatches) {
                throw new InvalidVoucherException('Selected vouchers do not all belong to the same customer.');
            }
        }
    }

    /**
     * ADR-060 PR-4d, decision 5: a voucher is brand-scoped, so a merge
     * can only ever combine vouchers of one storefront brand — the
     * merged code inherits that brand and stays redeemable only there.
     */
    private function assertSameBrand(Collection $vouchers): void
    {
        $reference = $vouchers->first();

        foreach ($vouchers as $voucher) {
            if ($voucher->affiliate_id !== $reference->affiliate_id) {
                throw new InvalidVoucherException('Selected vouchers do not all belong to the same storefront brand.');
            }
        }
    }

    private function generateCode(): string
    {
        do {
            $code = 'VC-'.Str::upper(Str::random(8));
        } while (Voucher::query()->where('code', $code)->exists());

        return $code;
    }

    /**
     * Read-only — never locks, never mutates. The Apply-button check
     * (ADR-024 decision #1): validates the code is usable for this
     * customer and this order's price, without committing to anything.
     * The real, locked spend only ever happens in redeem(), called
     * later from CheckoutService::requestPayment() after the gateway
     * confirms success (or immediately, for a full-cover order).
     *
     * Every failure reason (not found, inactive, expired, wrong
     * customer) surfaces through the identical InvalidVoucherException
     * message — deliberately indistinguishable from the caller's side,
     * matching this codebase's own blacklist/velocity-guard discipline
     * (foundation-security.md §4): a fraudster probing codes must never
     * be able to tell "wrong owner" from "doesn't exist" apart.
     */
    public function preview(string $code, string $customerEmail, ?string $customerPhoneMsisdn, int $sellingPriceMinor, ?int $affiliateId = null, string $currency = 'MYR'): VoucherPreview
    {
        $voucher = $this->findUsableVoucher($code, $customerEmail, $customerPhoneMsisdn, $affiliateId, $currency);

        // In the order's (= the voucher's) units; its MYR is what the use takes off the book (ADR-154 PR 5 addendum, point 4).
        $discount = min($voucher->localRemaining(), $sellingPriceMinor);

        return new VoucherPreview(
            voucherId: $voucher->id,
            discountMinor: $discount,
            remainingAfterMinor: $voucher->localRemaining() - $discount,
            discountMyrSen: $voucher->myrShareOf($discount),
        );
    }

    /**
     * An admin cancels an active gift voucher. ADR-127 P1: `revoked_at` is the
     * dated fact — Cash Position stops owing the balance from then, and the
     * Monthly Summary books the unspent balance as income of that month.
     * Locked like redeem(), so a revoke and a redemption cannot interleave.
     *
     * ADR-004 2026-11-12 addendum, decision 8: never the customer's own
     * money, which would turn cash we owe into income. That is paid out
     * with refundInCash() or left for the customer to spend.
     */
    public function revoke(Voucher $voucher, int $adminUserId, string $reason): Voucher
    {
        return DB::transaction(function () use ($voucher, $adminUserId, $reason) {
            $locked = Voucher::query()->lockForUpdate()->findOrFail($voucher->id);

            if ($locked->status !== 'active') {
                throw ValidationException::withMessages(['status' => ['Only an active voucher can be revoked.']]);
            }

            if ($locked->isCustomerCash()) {
                throw ValidationException::withMessages(['status' => ["Voucher {$locked->code} is a failed order's refund, the customer's own money, so it can't be revoked. Leave it for the customer to spend, or refund it in cash."]]);
            }

            // ADR-153 decision 8: its balance already became breakage (or came back) at expiry.
            if ($locked->isExpired()) {
                throw ValidationException::withMessages(['status' => ["Voucher {$locked->code} has already expired, so there is nothing left to revoke."]]);
            }

            $this->assertNoOpenRedemption($locked);

            // ADR-153 decision 5, ADR-158 decision 17: before the revoke is saved, so the balance is still the customer's.
            $this->costs->closeOut($locked, $adminUserId);

            $locked->update(['status' => 'revoked', 'revoked_at' => now(), 'revoked_reason' => $reason, 'revoked_by' => $adminUserId]);

            return $locked;
        });
    }

    /**
     * ADR-004 2026-11-12 addendum, decisions 3-7: pay a customer-cash
     * voucher's remaining balance out by bank transfer. The transfer is
     * sent first; this records it. The amount is the balance, never typed.
     * The voucher ends `refunded`, and `balanceAsOf()` reads the refund, so
     * Cash Position's claim falls with the bank balance and no profit moves.
     *
     * @param  array{bank_name: string, bank_account_no: string, bank_account_holder: string, bank_reference: string}  $bank
     */
    public function refundInCash(Voucher $voucher, int $adminUserId, string $transferredOn, array $bank, UploadedFile $proof, string $reason): VoucherCashRefund
    {
        $refund = AccountingFileStore::storeThen($proof, config('filesystems.accounting_disk'), 'accounting/voucher-cash-refunds', $transferredOn, fn (?string $path) => DB::transaction(function () use ($voucher, $adminUserId, $transferredOn, $bank, $reason, $path) {
            AccountingPeriod::assertTransferDate($transferredOn, 'transferred_on', 'The transfer date must be a day this month, not in the future. Record the refund on the day you send it.');
            $locked = Voucher::query()->lockForUpdate()->findOrFail($voucher->id);

            if (($refusal = $locked->cashRefundRefusal()) !== null) {
                throw new InvalidVoucherException($refusal);
            }

            $this->assertNoOpenRedemption($locked);

            $late = Order::query()->whereIn('id', $this->sourceOrderIds($locked))->withLateSupplierResult()->value('order_number');
            if ($late !== null) {
                throw new InvalidVoucherException("The supplier reported a late result for order {$late}. Check with the supplier whether it was delivered before refunding.");
            }

            $refund = VoucherCashRefund::query()->create([
                'voucher_id' => $locked->id,
                'amount_sen' => $locked->remaining,
                'transferred_on' => $transferredOn,
                ...$bank,
                'proof_path' => $path,
                'reason' => $reason,
                'created_by' => $adminUserId,
            ]);

            $locked->update(['remaining' => 0, 'status' => 'refunded']);

            return $refund;
        }));

        Log::info('Voucher refunded in cash', ['voucher_id' => $voucher->id, 'amount_sen' => $refund->amount_sen, 'transferred_on' => $transferredOn, 'admin_user_id' => $adminUserId]);

        return $refund;
    }

    /**
     * The failed orders a customer-cash voucher stands for: its own order,
     * or, for a merge target, its sources' orders (merges can chain).
     *
     * @return list<int>
     */
    public function sourceOrderIds(Voucher $voucher): array
    {
        if ($voucher->order_id !== null) {
            return [$voucher->order_id];
        }

        return Voucher::query()
            ->whereIn('id', VoucherMerge::query()->where('target_voucher_id', $voucher->id)->select('source_voucher_id'))
            ->get()
            ->flatMap(fn (Voucher $source) => $this->sourceOrderIds($source))
            ->all();
    }

    /**
     * The real, locked spend (ADR-024 decision #1/#2). Idempotent by
     * design — safe to call more than once for the same order (a
     * belt-and-suspenders match for CheckoutService::requestPayment()
     * being reachable from both initiate() and resume()): the
     * existence check is the friendly fast path, voucher_redemptions'
     * unique index on order_id is the real serialization point for a
     * genuine concurrent double-call, exactly the same two-layer
     * pattern VoucherController::storeFromOrder() already established
     * for the same reason.
     */
    /**
     * ADR-154 2026-12-15 PR 5 addendum, points 2–4: `$amount` is in the
     * order's currency, which must be the voucher's; the use takes
     * `myrShareOf($amount)` off the MYR book. A foreign voucher's MYR must be
     * what checkout booked as the order's `voucher_discount`
     * (`$expectedMyrSen`): recomputed under the lock, a difference refuses.
     */
    public function redeem(int $voucherId, int $orderId, int $amount, string $customerEmail, ?string $customerPhoneMsisdn, ?int $affiliateId = null, string $currency = 'MYR', ?int $expectedMyrSen = null): void
    {
        if (VoucherRedemption::query()->where('order_id', $orderId)->exists()) {
            return;
        }

        try {
            DB::transaction(function () use ($voucherId, $orderId, $amount, $customerEmail, $customerPhoneMsisdn, $affiliateId, $currency, $expectedMyrSen) {
                $voucher = Voucher::query()->lockForUpdate()->findOrFail($voucherId);

                if ($voucher->isForeign() && $expectedMyrSen === null) {
                    throw new LogicException("Voucher {$voucher->code} is in {$voucher->currency}: its use needs the MYR the order booked.");
                }

                $this->assertUsable($voucher, $customerEmail, $customerPhoneMsisdn, $affiliateId, $currency);

                if ($voucher->localRemaining() < $amount) {
                    throw new InvalidVoucherException(
                        "Voucher {$voucher->code} has insufficient remaining balance: has {$voucher->localRemaining()}, requested {$amount}",
                    );
                }

                $myr = $voucher->myrShareOf($amount);
                if ($expectedMyrSen !== null && $expectedMyrSen !== $myr) {
                    throw new InvalidVoucherException("Voucher {$voucher->code} changed since the order was priced: its use is now {$myr} sen, the order booked {$expectedMyrSen}.");
                }

                $voucher->remaining -= $myr;
                if ($voucher->isForeign()) {
                    $voucher->charge_remaining_minor -= $amount;
                }

                if ($voucher->localRemaining() === 0) {
                    $voucher->status = 'exhausted';
                }

                $voucher->save();

                VoucherRedemption::query()->create([
                    'voucher_id' => $voucher->id,
                    'order_id' => $orderId,
                    'amount' => $myr,
                    'charge_amount_minor' => $voucher->isForeign() ? $amount : null,
                    'status' => 'reserved',
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // Lost a genuine race against a concurrent duplicate redeem
            // call for the same order (e.g. requestPayment() reached
            // twice under a byzantine double-success race) — the
            // transaction above already rolled back this call's own
            // `remaining` decrement, so nothing was double-spent. The
            // winning call's row is what stands; not an error from
            // this caller's point of view.
        }
    }

    /**
     * Marks a reserved redemption permanent — the order it paid for
     * was delivered (ADR-024 decision #6: both payment and delivery
     * succeeded). No-op if this order never redeemed a voucher, so
     * callers (DeliveryBooking::book()) can call this
     * unconditionally for every delivered order.
     */
    public function commit(int $orderId): void
    {
        VoucherRedemption::query()
            ->where('order_id', $orderId)
            ->where('status', 'reserved')
            ->update(['status' => 'committed']);
    }

    /**
     * ADR-102 2026-12-01 addendum: a delivered order reopened after a late
     * supplier failure holds its redemption again, so Issue Voucher gives it
     * back (restore() reads only `reserved`) and a resend commits it anew.
     */
    public function reopen(int $orderId): void
    {
        VoucherRedemption::query()
            ->where('order_id', $orderId)
            ->where('status', 'committed')
            ->update(['status' => 'reserved']);
    }

    /**
     * Gives a reserved redemption's amount back to the voucher's
     * `remaining` balance — ADR-024 decision #6's two triggers
     * (payment never completed, or delivery abandoned via admin's
     * "Issue Voucher"). No-op if this order never redeemed a voucher
     * (most orders), so every restore-trigger call site can invoke
     * this unconditionally without checking first.
     *
     * Deliberately only reactivates an `exhausted` voucher back to
     * `active`. A voucher here can't be merged or revoked: merge() and
     * revoke() refuse one with an open redemption. It can have expired
     * meanwhile; the balance is still credited back, `redeem()` keeps it
     * unspendable, and the Monthly Summary books it as breakage of this
     * month (ADR-127). Only gift credit can expire (ADR-036 2026-11-07
     * addendum), so this never takes a customer's own money.
     */
    /**
     * `$amount` is in the voucher's units and `$myrAmount` its MYR book, the
     * order's own share (ADR-154 2026-12-15 PR 5 addendum, point 2); for a
     * MYR voucher they are one figure, so `$myrAmount` may be left out.
     */
    public function restore(int $orderId, ?int $amount = null, ?int $myrAmount = null): void
    {
        DB::transaction(function () use ($orderId, $amount, $myrAmount) {
            $redemption = VoucherRedemption::query()
                ->where('order_id', $orderId)
                ->where('status', 'reserved')
                ->lockForUpdate()
                ->first();

            if ($redemption === null) {
                return;
            }

            // ADR-094 decision 34: a partial combo delivery gives back
            // only the undelivered share; null is the whole redemption.
            // Nothing to give back means the redemption was fully spent.
            $foreign = $redemption->charge_amount_minor !== null;
            $restoredLocal = min($amount ?? $redemption->localAmount(), $redemption->localAmount());
            if ($foreign && $amount !== null && $restoredLocal < $redemption->localAmount() && $myrAmount === null) {
                throw new LogicException("Order #{$orderId}'s voucher is foreign: a partial restore needs its MYR.");
            }
            $restoredAmount = $restoredLocal === $redemption->localAmount()
                ? $redemption->amount
                : min($foreign ? $myrAmount : $restoredLocal, $redemption->amount);

            if ($restoredLocal <= 0) {
                $redemption->update(['status' => 'committed']);

                return;
            }

            $voucher = Voucher::query()->lockForUpdate()->findOrFail($redemption->voucher_id);

            $voucher->remaining += $restoredAmount;
            if ($foreign) {
                $voucher->charge_remaining_minor += $restoredLocal;
            }

            if ($voucher->status === 'exhausted') {
                $voucher->status = 'active';
            }

            $voucher->save();

            $redemption->update([
                'status' => 'restored',
                'restored_amount' => $restoredAmount,
                'charge_restored_minor' => $foreign ? $restoredLocal : null,
                'restored_at' => now(),
            ]);

            // After expiry nobody can spend it, so the share goes back to whoever paid for the voucher.
            $this->costs->returnRestored($redemption, $voucher);
        });
    }

    private function findUsableVoucher(string $code, string $customerEmail, ?string $customerPhoneMsisdn, ?int $affiliateId, string $currency): Voucher
    {
        $voucher = Voucher::query()->where('code', $code)->first();

        if ($voucher === null) {
            throw new InvalidVoucherException('This voucher code is not valid for this order.');
        }

        $this->assertUsable($voucher, $customerEmail, $customerPhoneMsisdn, $affiliateId, $currency);

        return $voucher;
    }

    /**
     * ADR-024 decision #3 — a voucher is compensation for a specific
     * customer, never a public bearer coupon: it must match the
     * checkout's own customer_email OR (if the voucher has one)
     * customer_phone. A single identical, generic message covers every
     * failure reason — see preview()'s own doc comment for why.
     *
     * ADR-060 PR-4d, decision 5 — and it is scoped to the storefront
     * brand it was issued on: `$affiliateId` is the `Host`-resolved
     * brand of the checkout using it. A voucher from another brand is
     * rejected through the same generic message (a probe must not learn
     * "wrong brand" any more than "wrong owner"). `$affiliateId` is null
     * only for non-storefront callers (dev/test commands) — the brand
     * check is skipped there, exactly as before this PR.
     */
    private function assertUsable(Voucher $voucher, string $customerEmail, ?string $customerPhoneMsisdn, ?int $affiliateId, string $currency): void
    {
        $genericMessage = 'This voucher code is not valid for this order.';

        if ($voucher->status !== 'active') {
            throw new InvalidVoucherException($genericMessage);
        }

        // ADR-154 2026-12-15 PR 5 addendum, point 3: a voucher is spent only in its own currency.
        if (($voucher->currency ?? 'MYR') !== $currency) {
            throw new InvalidVoucherException($genericMessage);
        }

        if ($affiliateId !== null && $voucher->affiliate_id !== $affiliateId) {
            throw new InvalidVoucherException($genericMessage);
        }

        if ($voucher->isExpired()) {
            throw new InvalidVoucherException($genericMessage);
        }

        $emailMatches = Str::lower($voucher->customer_email) === Str::lower($customerEmail);
        // ADR-116 decision 8 and its 2026-12-13 addendum: the numbers as read,
        // never the raw strings — `012…` at checkout matches `+6012…` on the voucher.
        $phoneMatches = $voucher->customer_phone_msisdn !== null && $voucher->customer_phone_msisdn === $customerPhoneMsisdn;

        if (! $emailMatches && ! $phoneMatches) {
            throw new InvalidVoucherException($genericMessage);
        }
    }
}
