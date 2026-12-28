<?php

namespace App\Services\Reseller;

use App\Jobs\FulfillOrderJob;
use App\Models\Affiliate;
use App\Models\Order;
use App\Models\Reseller;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Order\DuplicateOrderException;
use App\Services\Order\OrderDraft;
use App\Services\Order\OrderFactory;
use App\Services\Order\PaymentStatus;
use App\Services\Pricing\OrderPricingResolver;
use App\Support\CustomerPhone;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * ADR-073 decision 4: the ONE internal order-placement contract both the
 * Reseller API (ADR-074) and Reseller Bot (ADR-075) channels call —
 * their money/tier/order logic is byte-for-byte identical, only the
 * transport and identification mechanism differ (ADR-072 decision 1).
 * Neither channel exists yet (PR-E/PR-F) — this service has no HTTP
 * route of its own in this PR, same shape `CheckoutService` had before
 * `CheckoutController` existed.
 */
final class ResellerOrderPlacementService
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly OrderPricingResolver $pricingResolver,
        private readonly OrderFactory $orderFactory,
        private readonly ResellerAccountStatus $accountStatus,
    ) {}

    /**
     * Contract order, per decision 4: is_active gate (ADR-142: also re-read
     * under the wallet lock) → idempotency
     * check (no-op replay, never a second debit) → resolve tier price →
     * one `DB::transaction()` (lock the wallet ledger account, check
     * balance, debit, create the Order) → dispatch `FulfillOrderJob`
     * only after that transaction commits (`config/queue.php`'s
     * `after_commit => false` — the same race `CheckoutService::
     * settleWithVoucher()` already avoids).
     *
     * Pricing goes through `OrderPricingResolver::resolveResellerWallet()`
     * (ADR-060 PR-4b — the same seam the storefront checkout uses, so the
     * three inline `calculateForAffiliate(…, 0.0)` copies in this channel
     * are gone): wholesale base `cost × (1 + tier%)`, no affiliate margin,
     * `affiliateProfit = 0` by construction (ADR-073 decision 6), and the
     * tier markup snapshotted onto `orders.wholesale_markup_pct`.
     *
     * ADR-084 PR-1 decision 5: returns a `ResellerOrderPlacementResult` so
     * a caller can tell a fresh placement from an idempotent replay. When
     * `$request->payloadHash` is set (Reseller API), a replay whose stored
     * hash differs throws `IdempotencyKeyPayloadMismatchException` — the
     * same key was reused for a genuinely different order.
     */
    public function placeOrder(Reseller $reseller, ResellerOrderPlacementRequest $request): ResellerOrderPlacementResult
    {
        // ADR-142 decision 18: a fast refusal here; the real check is under the wallet lock below.
        $this->accountStatus->assertActive($reseller);

        $isTest = $request->scenario !== null;

        if (($replay = $this->replayOf($reseller, $request->idempotencyKey, $request->payloadHash, $isTest)) !== null) {
            return $replay;
        }

        if ($reseller->reseller_tier_id === null) {
            throw new NoResellerTierAssignedException("Reseller #{$reseller->id} has no wallet tier assigned.");
        }

        $tier = $reseller->tier;
        $pricing = $this->pricingResolver->resolveResellerWallet(
            $request->costPriceSen,
            $request->standardSellingPriceSen,
            (float) $tier->markup_percent,
        );

        // ADR-074 2026-10-08 addendum: checked against the same $pricing
        // the debit below uses, so the guarded and charged amounts are one
        // number. After the replay check: a replay charges nothing.
        if ($request->maxPriceSen !== null && $pricing->sellingPriceSen > $request->maxPriceSen) {
            throw new PriceAboveMaxException($pricing->sellingPriceSen, $request->maxPriceSen);
        }

        $primaryAffiliateId = Affiliate::primary()->id;

        try {
            $order = DB::transaction(function () use ($reseller, $request, $pricing, $primaryAffiliateId, $isTest) {
                // The wallet lock first, then the flag re-read under it, so an order and a
                // deactivation that cross never let the order through after the switch-off.
                // A test order takes no lock a real order could wait for (ADR-160 decision 6).
                if (! $isTest) {
                    $this->accountStatus->lockActive($reseller);
                }

                $order = $this->orderFactory->create(new OrderDraft(
                    pricing: $pricing,
                    idempotencyKey: self::storedKey($request->idempotencyKey, $isTest),
                    customerEmail: $reseller->email ?? "wallet+reseller-{$reseller->id}@pekangame.internal",
                    customerName: $reseller->business_name,
                    // ADR-154 decision 5: resellers are Malaysian.
                    customerPhone: CustomerPhone::typed($reseller->phone, 'MY'),
                    playerId: $request->playerId,
                    serverId: $request->serverId,
                    affiliateId: $primaryAffiliateId,
                    paymentStatus: PaymentStatus::Paid,
                    paidAt: now(),
                    paymentMethod: 'wallet',
                    placedVia: $request->placedVia,
                    gameId: $request->gameId,
                    packageId: $request->packageId,
                    supplierId: $request->supplierId,
                    supplierProductRef: $request->supplierProductRef,
                    walletResellerId: $reseller->id,
                    idempotencyPayloadHash: $request->payloadHash,
                    scenario: $request->scenario,
                ));

                // ADR-073 decision 4: debit AFTER the Order exists (not
                // before, as the decision's prose ordering literally
                // reads) so the ledger entry carries a real
                // reference_type/reference_id back to it — same trail
                // every other order_profit/withdrawal credit already
                // leaves. Atomicity is identical either way: a thrown
                // InsufficientBalanceException rolls back this whole
                // transaction, so a rejected debit still leaves no Order
                // row committed anywhere — the decision's actual load-
                // bearing requirement.
                $this->ledger->debit(
                    LedgerOwnerType::resellerWallet($isTest),
                    $reseller->id,
                    $pricing->sellingPriceSen,
                    WalletEntryType::Debit->value,
                    referenceType: 'order',
                    referenceId: $order->id,
                );

                return $order;
            });
        } catch (DuplicateOrderException) {
            // Lost a genuine race — a concurrent request with the same
            // idempotency key won the INSERT between our lookup above and
            // now (OrderFactory maps the unique-constraint violation to
            // this). Same no-op-replay outcome as finding it up front,
            // never a second debit — the transaction rolled back before
            // `debit()` ran.
            return $this->replayOf($reseller, $request->idempotencyKey, $request->payloadHash, $isTest)
                ?? throw new RuntimeException('Lost a duplicate-order race but the winning row is gone.');
        }

        // ADR-073 decision 4: dispatched only after the transaction above
        // has committed — config/queue.php sets after_commit => false on
        // every connection including redis, so a job dispatched from
        // inside the transaction risks a worker grabbing it before the
        // commit is visible. Mirrors CheckoutService::settleWithVoucher().
        FulfillOrderJob::dispatch($order->fresh());

        return new ResellerOrderPlacementResult($order->fresh(), wasReplay: false);
    }

    /**
     * The order this key already placed, or null. A channel with checks of its
     * own before `placeOrder()` (the portal) asks first, so a retry is answered
     * with its order and never judged as a new one.
     *
     * @throws IdempotencyKeyPayloadMismatchException
     */
    public function replayOf(Reseller $reseller, string $idempotencyKey, ?string $payloadHash, bool $isTest = false): ?ResellerOrderPlacementResult
    {
        $existing = $this->findByIdempotencyKey($reseller, $idempotencyKey, $isTest);
        if ($existing === null) {
            return null;
        }

        $this->assertPayloadMatches($existing, $payloadHash);

        return new ResellerOrderPlacementResult($existing, wasReplay: true);
    }

    /**
     * ADR-074 addendum, 2026-09-26: the one place both idempotency lookups
     * (pre-check and race-recovery) scope by `wallet_reseller_id` — kept as
     * a single named lookup so the two call sites can't drift out of sync
     * with the DB's own composite `idempotency_scope` constraint.
     */
    public function findByIdempotencyKey(Reseller $reseller, string $idempotencyKey, bool $isTest = false): ?Order
    {
        return Order::query()
            ->where('wallet_reseller_id', $reseller->id)
            // ADR-160: a test order never answers for a real one, or the other way round.
            ->where('is_test', $isTest)
            ->where('checkout_idempotency_key', self::storedKey($idempotencyKey, $isTest))
            ->first();
    }

    /**
     * ADR-161 decision 4: live and test orders share one unique index, and a
     * partner may send both the same key. A test key is stored hashed, longer
     * than any key a channel accepts (100), so it can never block a live order.
     */
    private static function storedKey(string $idempotencyKey, bool $isTest): string
    {
        return $isTest ? 'test:'.hash('sha512', $idempotencyKey) : $idempotencyKey;
    }

    /**
     * ADR-084 PR-1 decision 5. No-op when the caller supplied no hash (the
     * Bot channel) or when the stored order predates payload hashing —
     * only a real mismatch of two present hashes is a conflict.
     */
    private function assertPayloadMatches(Order $existing, ?string $payloadHash): void
    {
        if ($payloadHash === null || $existing->idempotency_payload_hash === null) {
            return;
        }

        if (! hash_equals($existing->idempotency_payload_hash, $payloadHash)) {
            throw new IdempotencyKeyPayloadMismatchException(
                "Idempotency key {$existing->checkout_idempotency_key} was reused with a different payload.",
            );
        }
    }
}
