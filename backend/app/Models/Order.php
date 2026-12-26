<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAffiliate;
use App\Models\Concerns\HasChargeSet;
use App\Models\Concerns\HasPaymentWindow;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use App\Services\Order\PlacedVia;
use App\Services\Payment\Charge;
use App\Services\Pricing\PricingBasis;
use App\Services\Supplier\Digiflazz\DigiflazzAdapter;
use App\Services\Supplier\SupplierAdapterFactory;
use App\Services\Supplier\SupplierOutcome;
use App\Support\ContactMask;
use App\Support\CustomerPhone;
use App\Support\Money;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * @property string|null $customer_phone_msisdn
 */
class Order extends Model
{
    /** ADR-057: tenant-scoped to the current affiliate under the affiliate guard. */
    use BelongsToAffiliate;

    use HasChargeSet;

    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    use HasPaymentWindow;

    /** ADR-134 decision 13: what this order's cost and profit rest on — the market mid-rate (orders before ADR-134) or the deposit's landed cost. */
    public const COST_RATE_MARKET = 'market';

    public const COST_RATE_LANDED = 'landed';

    /** A declared property, so Eloquent's __set never turns it into a column. */
    private ?bool $isLoginOrderCache = null;

    protected $fillable = [
        'order_number',
        'checkout_idempotency_key',
        'idempotency_payload_hash',
        'reference_number',
        'is_test',
        'customer_email',
        'customer_name',
        'customer_phone',
        'customer_phone_msisdn',
        'player_id',
        'server_id',
        'game_id',
        'package_id',
        'product_key',
        'product_name',
        'supplier_id',
        'supplier_product_ref',
        'affiliate_id',
        'wallet_reseller_id',
        'voucher_id',
        'promo_code_id',
        'attributed_promo_code_id',
        'pricing_basis',
        'night_market_card_id',
        'membership_id',
        'member_discount_percent',
        'member_quota_sen',
        'member_quota_minor',
        'markup_percent',
        'normal_selling_price',
        'cost_price',
        'standard_selling_price',
        'affiliate_markup_pct',
        'wholesale_markup_pct',
        'selling_price',
        'voucher_discount',
        'promo_discount_sen',
        'transaction_fee',
        'final_amount',
        'region',
        'currency',
        'fx_quote_id',
        'fx_rate',
        'charge_selling_minor',
        'charge_promo_minor',
        'charge_voucher_minor',
        'charge_fee_minor',
        'charge_amount_minor',
        'payment_expires_at',
        'platform_profit',
        'affiliate_profit',
        'real_cost_price_sen',
        'cost_rate',
        'profit_reconciled_flagged',
        'payment_status',
        'paid_at',
        'gateway_fee_sen',
        'delivery_status',
        'delivered_at',
        'fulfil_not_before',
        'recognised_at',
        'manual_activity_at',
        'payment_method',
        'payment_gateway',
        'channel_code',
        'placed_via',
        'payment_ref',
        'supplier_ref',
        'supplier_response',
    ];

    protected $casts = [
        'is_test' => 'boolean',
        'pricing_basis' => PricingBasis::class,
        'member_discount_percent' => 'decimal:2',
        'member_quota_sen' => 'integer',
        'member_quota_minor' => 'integer',
        'markup_percent' => 'decimal:2',
        'normal_selling_price' => 'integer',
        'cost_price' => 'integer',
        'standard_selling_price' => 'integer',
        'affiliate_markup_pct' => 'decimal:2',
        'wholesale_markup_pct' => 'decimal:2',
        'selling_price' => 'integer',
        'voucher_discount' => 'integer',
        'promo_discount_sen' => 'integer',
        'transaction_fee' => 'integer',
        'final_amount' => 'integer',
        'fx_rate' => 'decimal:10',
        'charge_selling_minor' => 'integer',
        'charge_promo_minor' => 'integer',
        'charge_voucher_minor' => 'integer',
        'charge_fee_minor' => 'integer',
        'charge_amount_minor' => 'integer',
        'payment_expires_at' => 'datetime',
        'platform_profit' => 'integer',
        'affiliate_profit' => 'integer',
        'real_cost_price_sen' => 'integer',
        'profit_reconciled_flagged' => 'boolean',
        'payment_status' => PaymentStatus::class,
        'paid_at' => 'datetime',
        'delivery_status' => DeliveryStatus::class,
        'placed_via' => PlacedVia::class,
        'delivered_at' => 'datetime',
        'fulfil_not_before' => 'datetime',
        'recognised_at' => 'datetime',
        'manual_activity_at' => 'datetime',
        'supplier_response' => 'array',
    ];

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * The supplier that fulfils this order. A combo has no supplier of its
     * own (ADR-094 decision 3); its components share one (decision 4).
     */
    public function fulfilmentSupplier(): ?Supplier
    {
        return $this->isCombo()
            ? $this->package->components->first()?->supplier
            : $this->supplier;
    }

    /**
     * ADR-103 decision 17: the one test, true with or without seeded legs.
     * A package loaded with a partial select answers false, so this stays
     * out of `$appends` and list payloads.
     */
    public function isCombo(): bool
    {
        return $this->package?->is_combo === true;
    }

    /**
     * ADR-125 decision 38: a login order is one with a credential row,
     * never read from the game (`orders.game_id` has no foreign key and a
     * schema can be removed later). Memoized per instance.
     */
    public function isLoginOrder(): bool
    {
        return $this->isLoginOrderCache ??= OrderCredential::query()->where('order_id', $this->id)->exists();
    }

    /**
     * ADR-125 decisions 31/38: what a customer-facing surface shows for the
     * account the order went to — the masked login for a login order, the
     * Player ID (and Server ID) otherwise. Admin surfaces keep the raw value.
     */
    /** ADR-116 2026-12-13 addendum: the phone as typed and as read, together. */
    public function customerPhone(): ?CustomerPhone
    {
        return CustomerPhone::stored($this->customer_phone, $this->customer_phone_msisdn);
    }

    public function publicPlayerLabel(): string
    {
        if ($this->isLoginOrder()) {
            return (string) ContactMask::identifier($this->player_id);
        }

        return $this->player_id.($this->server_id ? " ({$this->server_id})" : '');
    }

    /**
     * ADR-116 2026-12-06 addendum, decisions 8 and 10: the product a customer
     * surface names is the order's snapshot `product_name`, which a resend,
     * failover or reopen never changes; the live package name is only the
     * fallback for a row written before the snapshot existed.
     */
    public function publicProductName(): ?string
    {
        return $this->product_name ?? $this->package?->name;
    }

    /**
     * ADR-126: a joki order — the only orders priced on the Fixed basis.
     * Its cost is the penjoki's agreed payout and no path may move it.
     */
    public function isJoki(): bool
    {
        return $this->pricing_basis === PricingBasis::Fixed;
    }

    /** The query-level mirror of isJoki(). */
    /** Orders that count as sales: paid, and not a sandbox order (ADR-018). Reports and readiness read it here. */
    public function scopePaidAndReal(Builder $query): Builder
    {
        return $query->where('is_test', false)->where('payment_status', PaymentStatus::Paid->value);
    }

    public function scopeJoki(Builder $query): Builder
    {
        return $query->where('pricing_basis', PricingBasis::Fixed->value);
    }

    /**
     * ADR-126 F4: the general Need Action, stuck count and Manual Queue
     * leave joki to the Joki board (JokiBoard), which shows every one.
     */
    public function scopeNotJoki(Builder $query): Builder
    {
        return $query->where('pricing_basis', '!=', PricingBasis::Fixed->value);
    }

    /** ADR-126 decision 1: what a joki order bought, and its progress. */
    public function jokiOrder(): HasOne
    {
        return $this->hasOne(JokiOrder::class);
    }

    /** ADR-126 decision 16: every Assign of this joki order, oldest first. */
    public function jokiAssignments(): HasMany
    {
        return $this->hasMany(JokiAssignment::class)->orderBy('id');
    }

    /**
     * The assignment the order is on now, or null if it was never assigned
     * (every non-joki order). A group post and a login link belong to one
     * assignment, so a reassignment — even back to an earlier penjoki —
     * gets a fresh post and kills the old link.
     */
    public function currentJokiAssignmentId(): ?int
    {
        $id = JokiAssignment::query()->where('order_id', $this->id)->max('id');

        return $id === null ? null : (int) $id;
    }

    /** ADR-125 decision 3: Pending past its supplier's stale window (Supplier::pendingPolicy()). */
    /**
     * ADR-102 2026-11-05 addendum: whether this order's stored reference may
     * still be re-submitted. Past the supplier's `max_reconcile_age_days` the
     * supplier no longer recognises it, so a re-submit would be a new
     * purchase. The poll, Check supplier, Confirm Failed and every re-submit
     * (plain and combo leg) read this one rule. A manual supplier has no window.
     */
    public function sameReferenceWithinWindow(): bool
    {
        $maxAgeDays = ($this->fulfilmentSupplier()?->pendingPolicy() ?? Supplier::defaultPendingPolicy())['max_age_days'];

        return $maxAgeDays === null || $this->created_at->gt(now()->subDays($maxAgeDays));
    }

    public function isStalePending(): bool
    {
        if ($this->delivery_status !== DeliveryStatus::Pending) {
            return false;
        }

        $policy = $this->fulfilmentSupplier()?->pendingPolicy() ?? Supplier::defaultPendingPolicy();

        return $this->pendingClock()->lte(now()->subMinutes($policy['stale_minutes']));
    }

    /**
     * ADR-126 2026-10-23 addendum, decision 20: when this Pending order's
     * wait started. A manual order's group post (later assign and progress)
     * stamps `manual_activity_at`; before that, and for an API supplier,
     * it is `updated_at`, which marks entry into Pending.
     */
    public function pendingClock(): Carbon
    {
        return $this->manual_activity_at ?? $this->updated_at;
    }

    /**
     * ADR-094 decision 7: populated only for a combo order (`package`
     * resolves to a `Package` with `is_combo=true`) — one row per real
     * outbound supplier call, in leg order. Empty for every ordinary
     * single-supplier order.
     */
    public function deliveryLegs(): HasMany
    {
        return $this->hasMany(OrderDeliveryLeg::class)->orderBy('leg_number');
    }

    /**
     * ADR-094 decision 9 (2026-09-15 Phase 4), widened by ADR-094's
     * 2026-09-21 addendum decision 25: a combo order's delivery_status
     * can land in NeedsReview for two structurally different reasons —
     * real leg-level ambiguity with NOTHING delivered yet (no Delivered
     * leg present at all) versus a genuine partial delivery (at least
     * one leg Delivered, alongside at least one leg that is Failed or
     * itself NeedsReview — an ambiguous duplicate_reference, an
     * unexpected exception mid-attempt, or a rare Digiflazz malformed-
     * envelope case; confirmed supplier-agnostic, not Gamevion-only).
     * Only the second is this decision's carve-out from ADR-026
     * decision 4c's "Issue Voucher is blocked from needs_review" rule —
     * the first case still requires a human Retry/Resend call, never a
     * refund (Mark Delivered is no longer a candidate here either,
     * decision 24 blocks it for every combo order). Pending is still
     * excluded — defensive, and structurally unreachable at this point
     * anyway: `ComboFulfillment::resolveOutcome()`'s own status-priority ordering
     * means no leg can still be Pending once the order itself has
     * reached NeedsReview. Non-combo orders (`deliveryLegs` empty) are
     * always false here — their own needs_review path is unchanged.
     */
    /**
     * ADR-111 decision 7 — replaces ADR-107 decision 3's combo-only,
     * negative-only `hasNegativeComboProfit()`: a persisted, universal
     * signal (any order type, not just combo) that fires on any negative
     * reconciled `platform_profit` OR a material drift from the
     * pre-reconciliation estimate (more than RM1 AND more than 1% of
     * `selling_price`). Written by `OrderFulfillmentService` at the
     * moment real-cost reconciliation actually runs — reading it here is
     * a plain column read, not a re-derivation, so it stays accurate even
     * after the order's `platform_profit` is later viewed again.
     */
    public function hasReconciledProfitFlag(): bool
    {
        return $this->profit_reconciled_flagged;
    }

    /**
     * ADR-022 2026-12-04 addendum, decision 24: what paid for the order, as
     * the register and the orders workbook label it: a reseller's wallet,
     * a voucher that covered all of it, or the gateway it was paid on.
     */
    /**
     * The member quota this order debits, in the membership's own units. Like
     * every charge column, `member_quota_minor` is null on a Malaysian order,
     * whose units are its MYR book (ADR-154 2026-12-15 PR 5 addendum, point 7;
     * 2026-12-17 pre-launch addendum, point 7: one reader, no fallback elsewhere).
     */
    public function memberQuotaDebitMinor(): ?int
    {
        return $this->member_quota_minor ?? $this->member_quota_sen;
    }

    public function fundingSource(): ?string
    {
        return match (true) {
            $this->wallet_reseller_id !== null => 'reseller_wallet',
            $this->isCoveredByVoucher() => 'voucher',
            default => $this->payment_gateway,
        };
    }

    /**
     * ADR-111 addendum (2026-09-22, founder-requested): a single
     * "Cost Price" figure for Order Detail/CSV export to show — never
     * two competing cost columns (`cost_price` catalog snapshot vs
     * `real_cost_price_sen`), which reads as ambiguous to an accountant
     * auditing off this export (the documented source of truth for
     * order-level P&L). Reverse-engineers WHICH cost basis
     * `OrderFulfillmentService` actually used to arrive at the
     * currently-stored `platform_profit` (the real-cost-reconciliation
     * feature flag can be off, or the FX rate genuinely unavailable at
     * capture time, so `real_cost_price_sen` being non-null does NOT by
     * itself mean it was used) rather than guessing — the residual
     * formula is basis-agnostic (ADR-105 decision 8 / ADR-111 decision
     * 3), so checking which cost input satisfies it is exact, not a
     * heuristic. `Selling Price − Cost Price − Affiliate Profit` always
     * equals `Platform Profit` for whatever this returns.
     */
    public function effectiveCostPriceSen(): int
    {
        return $this->costReconciliation()['cost'];
    }

    /**
     * 'real' — every cost figure that went into `platform_profit` was
     * the supplier's own real per-transaction price. 'mixed' — combo
     * only: some legs' real cost was known, at least one leg fell back
     * to its catalog `cost_price` (a genuinely unavailable FX rate at
     * that leg's own delivery moment, decision 6). 'estimated' — the
     * catalog snapshot was used, either because real-cost reconciliation
     * was off at delivery time, or this order hasn't delivered yet.
     */
    public function costBasis(): string
    {
        return $this->costReconciliation()['basis'];
    }

    /**
     * ADR-106 2026-11-02 addendum: what each delivered unit (the order, or
     * a combo leg) cost against what it was expected to cost at checkout,
     * placed on the attempt row that delivered it. Derived, never stored:
     * a unit is delivered once, its cost already has one home
     * (effectiveCostPriceSen() / the leg's real cost) and its checkout cost
     * is its `initial` attempt row. A leg with no real cost reports
     * nothing, since its catalog cost at delivery is kept nowhere.
     *
     * @return list<array{attempt_id: int, order_delivery_leg_id: int|null, cost_vs_checkout_sen: int, cost_basis: string}>
     */
    public function costVsCheckout(): array
    {
        $attempts = $this->resendAttempts->sortBy('id');

        if ($this->deliveryLegs->isEmpty()) {
            $rows = $this->delivery_status === DeliveryStatus::Delivered
                ? [self::costVsCheckoutRow($attempts->whereNull('order_delivery_leg_id'), null, $this->effectiveCostPriceSen(), $this->costBasis())]
                : [];
        } else {
            $rows = $this->deliveryLegs
                ->filter(fn (OrderDeliveryLeg $leg) => $leg->status === DeliveryStatus::Delivered && $leg->real_cost_price_sen !== null)
                ->map(fn (OrderDeliveryLeg $leg) => self::costVsCheckoutRow($attempts->where('order_delivery_leg_id', $leg->id), $leg->id, $leg->real_cost_price_sen, 'real'))
                ->all();
        }

        return array_values(array_filter($rows));
    }

    /** @param  Collection<int, OrderResendAttempt>  $unitAttempts  one unit's attempts, oldest first */
    private static function costVsCheckoutRow(Collection $unitAttempts, ?int $legId, int $costSen, string $basis): ?array
    {
        $checkout = $unitAttempts->firstWhere('attempt_type', 'initial');
        $delivering = $unitAttempts->where('outcome', 'success')->last();

        if ($checkout === null || $delivering === null) {
            return null;
        }

        return [
            'attempt_id' => $delivering->id,
            'order_delivery_leg_id' => $legId,
            'cost_vs_checkout_sen' => $costSen - $checkout->cost_price_sen,
            'cost_basis' => $basis,
        ];
    }

    /**
     * The platform's profit is what is left of the revenue after cost and
     * the affiliate's share. The one formula for every recompute: delivery,
     * resend, settlement, and the cost basis read back from a stored profit.
     */
    /**
     * ADR-147 decision 14: when a paid order held through its supplier's
     * cutoff will be sent, while it still waits. Null once it has started
     * (the column is kept as the record of the hold) or when never held.
     */
    public function heldUntil(): ?Carbon
    {
        return $this->delivery_status === DeliveryStatus::NotStarted && $this->fulfil_not_before?->isFuture()
            ? $this->fulfil_not_before
            : null;
    }

    public static function residualProfit(int $revenueSen, int $costSen, int $affiliateProfitSen): int
    {
        return $revenueSen - $costSen - $affiliateProfitSen;
    }

    /**
     * @return array{cost: int, basis: string}
     */
    private function costReconciliation(): array
    {
        if ($this->deliveryLegs->isNotEmpty()) {
            return $this->comboCostReconciliation();
        }

        if ($this->real_cost_price_sen !== null
            && $this->platform_profit === self::residualProfit($this->selling_price, $this->real_cost_price_sen, $this->affiliate_profit)) {
            return ['cost' => $this->real_cost_price_sen, 'basis' => 'real'];
        }

        return ['cost' => $this->cost_price, 'basis' => 'estimated'];
    }

    /**
     * @return array{cost: int, basis: string}
     */
    private function comboCostReconciliation(): array
    {
        // ADR-094 decision 35: a partial delivery's profit covers only the
        // delivered legs, out of what was kept after compensation.
        $partial = $this->delivery_status === DeliveryStatus::PartiallyDelivered;
        $legs = $partial ? $this->deliveryLegs->where('status', DeliveryStatus::Delivered) : $this->deliveryLegs;
        $revenue = $partial ? $this->selling_price - $this->compensationAmountSen() : $this->selling_price;
        $catalogTotal = (int) $legs->sum(fn (OrderDeliveryLeg $leg) => $leg->componentPackage?->cost_price ?? 0);
        $realTotal = (int) $legs->sum(fn (OrderDeliveryLeg $leg) => $leg->real_cost_price_sen ?? $leg->componentPackage?->cost_price ?? 0);
        $realLegs = $legs->filter(fn (OrderDeliveryLeg $leg) => $leg->real_cost_price_sen !== null)->count();

        // Item 63: classified by how many legs carry a real cost. With
        // none, the "real" total IS the catalog total — 'estimated'.
        if ($realLegs > 0 && $this->platform_profit === self::residualProfit($revenue, $realTotal, $this->affiliate_profit)) {
            return ['cost' => $realTotal, 'basis' => $realLegs === $legs->count() ? 'real' : 'mixed'];
        }

        // §16 item 121: once realised, the profit was set from each leg's
        // catalog cost at delivery or settlement (ADR-107), which no column
        // keeps, so read it back from the profit rather than today's catalog.
        if ($this->isRealised()) {
            return ['cost' => $revenue - $this->platform_profit - $this->affiliate_profit, 'basis' => 'estimated'];
        }

        return ['cost' => $catalogTotal, 'basis' => 'estimated'];
    }

    /**
     * ADR-094 2026-10-04 addendum — what this order gave back, read from
     * the compensation facts themselves: the voucher issued for it, the
     * share of its paid-with voucher restored, and any wallet refund.
     */
    public function compensationAmountSen(): int
    {
        return $this->cashCompensationSen() + (int) ($this->voucherRedemption?->restored_amount ?? 0);
    }

    /**
     * The part of compensationAmountSen() given back for cash paid (not for
     * a voucher it paid with). A read model (ADR-102 2026-11-25 addendum):
     * it reads the `voucher` and `walletRefunds` relations, so a caller that
     * eager-loads them pays no query per order. Guards use
     * isAlreadyCompensated(), which always reads fresh.
     */
    public function cashCompensationSen(): int
    {
        return (int) ($this->voucher?->amount ?? 0) + $this->walletRefundSen();
    }

    /** What was credited back to the reseller's wallet for this order: the sum of its refund entries, as walletRefundSql(). A read model, like cashCompensationSen(). */
    public function walletRefundSen(): int
    {
        return (int) $this->walletRefundEntries()->sum('amount');
    }

    /**
     * ADR-094 decision 35 — an order whose economics are final: delivered,
     * or partially delivered and settled (its delivered profit credited).
     */
    public function isRealised(): bool
    {
        // A read model (ADR-102 2026-11-25 addendum, decision 4): no guard
        // calls it, so it reads relations, not isAlreadyCompensated()'s
        // fresh queries. scopeRealised() is its query mirror.
        return $this->delivery_status === DeliveryStatus::Delivered
            || ($this->delivery_status === DeliveryStatus::PartiallyDelivered
                && ($this->voucher !== null || $this->voucherRedemption?->status === 'restored' || $this->walletRefundLedgerEntry() !== null));
    }

    /**
     * ADR-048 addendum (2026-09-29, audit K-1): the order lane every
     * fulfillment job for this order runs on — reseller-wallet orders
     * (portal/API/bot) get their own so a reseller bulk run can't starve
     * storefront buyers. Retail keeps `orders` so jobs queued before
     * this split still drain.
     */
    public function orderLane(): string
    {
        return $this->wallet_reseller_id !== null ? 'orders-reseller' : 'orders';
    }

    /**
     * ADR-026 addendum (2026-09-16, found shipping ADR-098), renamed by
     * ADR-102 decision 3/5 — the raw "resubmitting this reference is
     * unsafe" signal (never routing — see SupplierResponse's own
     * doc comment for the split from outcomeConfirmedFailed). Drives
     * the admin panel's "Resending is unlikely to change this outcome"
     * warning text. Reconstructs the same classification
     * `ReconcilePendingDeliveriesCommand`'s catch-up queries use, from
     * the persisted `error_code` alone (the original `SupplierResponse`
     * itself is long gone by the time an admin is looking at this
     * order) — never a second hand-copied rc list,
     * `DigiflazzAdapter::resendUnsafeWithSameReference()` stays the
     * single source of truth.
     */
    public function deliveryRetryUnsafeWithSameReference(): bool
    {
        $errorCode = $this->supplier_response['error_code'] ?? null;

        if ($errorCode === null) {
            return false;
        }

        if ($errorCode === 'duplicate_reference') {
            return true;
        }

        return $this->supplier?->slug === 'digiflazz'
            && DigiflazzAdapter::resendUnsafeWithSameReference((string) $errorCode);
    }

    /**
     * ADR-102 decision 3 — the SCOPED rule that actually disables the
     * Resend/Retry button (as opposed to deliveryRetryUnsafeWithSameReference()
     * above, the raw underlying signal): a non-combo order only
     * disables from NeedsReview, since a non-combo Failed order always
     * gets a fresh reference on resend (decision 9) and is therefore
     * NEVER genuinely futile there — consulting the flag for a Failed
     * non-combo order would wrongly disable a perfectly resendable
     * order (e.g. one that just correctly landed on Failed via decision
     * 4's reclassification) forever.
     *
     * ADR-103 decision 8 — a combo order's own "combo" branch (this
     * method used to short-circuit true for ANY combo order whose own
     * `supplier_response` looked unsafe, which in practice was always
     * false — a real combo order never populates that column, only its
     * legs do) is retired and folded into the same NeedsReview-only
     * rule via an OR-rollup: unsafe if ANY leg is currently NeedsReview
     * with its own `resend_unsafe_with_same_reference` flag set. One
     * Retry click retries every outstanding leg together (decision 7 —
     * no per-leg admin UI), so one genuinely unsafe leg is enough to
     * warrant the same disable+override-reason treatment. A Failed leg
     * is never checked here, same reasoning as the non-combo case above
     * — decision 3 always mints it a fresh reference on retry.
     */
    public function resendUnsafeToOverride(): bool
    {
        if ($this->deliveryLegs->isNotEmpty()) {
            return $this->deliveryLegs
                ->where('status', DeliveryStatus::NeedsReview)
                ->contains(fn (OrderDeliveryLeg $leg) => $leg->resend_unsafe_with_same_reference === true);
        }

        if (! $this->deliveryRetryUnsafeWithSameReference()) {
            return false;
        }

        return $this->delivery_status === DeliveryStatus::NeedsReview;
    }

    public const PAST_WINDOW_MESSAGE = 'This order is too old to re-submit with the same reference: the supplier no longer recognises it, so it would be a new purchase. Use Confirm Failed.';

    public const PACKAGE_SWAP_BLOCKED_MESSAGE = 'This order is still awaiting the supplier\'s final answer for its original package. Retry the same package, or settle it first (Check Supplier / Confirm Failed), then resend a different package from Failed.';

    /**
     * ADR-102 2026-10-05 addendum, decision 8: a NeedsReview resend reuses
     * the ref_id (ORD-8), and a replay-safe supplier answers a known ref_id
     * with the original transaction — so a different package would record
     * one package's profit while the supplier replays another's. A swap
     * from Failed takes a fresh reference and stays allowed.
     */
    public function blocksPackageSwapTo(Package $target): bool
    {
        return $this->delivery_status === DeliveryStatus::NeedsReview
            && $target->id !== $this->package_id
            && SupplierAdapterFactory::resubmitReplaysOutcome($this->supplier);
    }

    /**
     * ADR-024 addendum (2026-09-17, restore-only) — true once this
     * order's own voucher redemption has been given back (Path B's
     * "restore" trigger), independent of whether a compensation Voucher
     * row was also minted. A full-cover-by-voucher order that later
     * fails delivery restores the original voucher but issues no new
     * one (its cash portion is 0) — `voucher()` alone stays null
     * forever for that order, so `isAlreadyCompensated()` below folds
     * this in too, or a resend/retry could still slip through after
     * the original voucher's balance was already given back.
     */
    public function isVoucherRestored(): bool
    {
        return $this->voucherRedemption()->where('status', 'restored')->exists();
    }

    /**
     * ADR-102 decision 1 — the single source of truth for "this order
     * is already settled, leave delivery alone": true when a
     * compensation voucher exists for it (`voucher()`, VCH-7) OR a
     * reseller-wallet refund has already been paid out
     * (`isAlreadyRefundedToWallet()`). Every guard that used to
     * hand-roll `Voucher::where('order_id', ...)->exists()` alone
     * (`OrderController::retryDelivery()`/`resend()`/`markDelivered()`/
     * `confirmFailed()`, `OrderResendService::assertResendable()`)
     * reads this instead — the wallet-refund half was a real gap none
     * of them checked before (order `PG-CGDZOLEHAIR8`, refunded to
     * wallet, `delivery_status=failed`, nothing stopped a further
     * resend from delivering the goods on top of the refund already
     * given).
     */
    /** ADR-116 decision 9 — WhatsApp messages sent (or skipped) to this order's customer. */
    public function customerNotifications(): HasMany
    {
        return $this->hasMany(CustomerNotification::class);
    }

    /** ADR-116 2026-12-06 addendum, decision 12: the payment receipt email, if one was written. */
    public function paymentReceipt(): HasOne
    {
        return $this->hasOne(OrderPaymentReceipt::class);
    }

    /**
     * ADR-154 2026-12-14 addendum, decision 1: a foreign order is charged its
     * own set (PR 4b, `expectedCharge()` from `HasChargeSet`); a Malaysian
     * order has none, and its charge is its MYR book.
     */
    protected function chargedSen(): int
    {
        return (int) $this->final_amount;
    }

    /**
     * What the customer saw and paid, line by line, in the currency they paid
     * in (ADR-154 2026-12-14 4c addendum): a Malaysian order's book columns,
     * a foreign order's charge set. `selling` is after the promo, so
     * final = selling − voucher + fee in both.
     *
     * @return array{selling: Charge, promo: Charge, voucher: Charge, fee: Charge, final: Charge}
     */
    public function chargeMoney(): array
    {
        if ($this->charge_amount_minor === null) {
            return [
                'selling' => Charge::myr((int) $this->selling_price),
                'promo' => Charge::myr((int) $this->promo_discount_sen),
                'voucher' => Charge::myr((int) $this->voucher_discount),
                'fee' => Charge::myr((int) $this->transaction_fee),
                'final' => Charge::myr((int) $this->final_amount),
            ];
        }

        return [
            'selling' => new Charge($this->currency, (int) $this->charge_selling_minor),
            'promo' => new Charge($this->currency, (int) $this->charge_promo_minor),
            'voucher' => new Charge($this->currency, (int) $this->charge_voucher_minor),
            'fee' => new Charge($this->currency, (int) $this->charge_fee_minor),
            'final' => $this->expectedCharge(),
        ];
    }

    /**
     * ADR-154 decision 28: a foreign order's money as the customer paid it,
     * formatted, beside the MYR book every staff and partner screen shows.
     * Null for a Malaysian order. Admin Orders, Customer Analytics and the
     * partner portal all show it from here (item 229).
     *
     * @return array{selling: string, promo: string, voucher: string, fee: string, final: string}|null
     */
    public function chargeDisplay(): ?array
    {
        return $this->isForeign() ? array_map(Money::format(...), $this->chargeMoney()) : null;
    }

    public function isAlreadyCompensated(): bool
    {
        return $this->voucher()->exists() || $this->isAlreadyRefundedToWallet() || $this->isVoucherRestored();
    }

    /**
     * A partner portal's delivery tab (ADR-092 2026-11-26 addendum):
     * "processing" is in progress (DeliveryStatus::inProgress()), so an
     * order pending at the supplier shows there; any other value is exact.
     */
    public function scopeDeliveryTab(Builder $query, string $status): Builder
    {
        return $status === DeliveryStatus::Processing->value
            ? $query->whereIn('delivery_status', DeliveryStatus::inProgress())
            : $query->where('delivery_status', $status);
    }

    /**
     * ADR-108 decision 1 — the query-level mirror of isAlreadyCompensated()
     * above: every order genuinely still needing admin action (paid,
     * delivery failed, and not already settled). `OrderController::index()`'s
     * `need_action` filter and `summary()`'s KPI count both call this
     * instead of hand-rolling `payment_status`+`delivery_status` alone, so
     * the two can never drift apart from each other or from the guard this
     * mirrors. Confirmed live on production 2026-09-18: without this
     * exclusion, the "Need Action" KPI counted 4 orders that were all
     * already compensated — real actionable count was 0.
     */
    public function scopeNeedsAction(Builder $query): Builder
    {
        return $query
            ->where('payment_status', PaymentStatus::Paid->value)
            // ADR-094 decision 30 — the compensable statuses.
            ->whereIn('delivery_status', [DeliveryStatus::Failed->value, DeliveryStatus::PartiallyDelivered->value])
            ->whereNot(fn (Builder $q) => $q->compensated());
    }

    /**
     * The query-level mirror of isAlreadyCompensated() (ADR-124 2026-10-18
     * addendum, decision 5): a compensation voucher, a restored voucher
     * redemption, or a reseller-wallet refund. The one place this rule is
     * written for queries; OrderCompensationScopeTest holds it equal to
     * the method.
     */
    /**
     * ADR-127 decision 11, as revised by the ADR-102 2026-11-15 addendum: a
     * supplier result that arrived after the order (or one of its combo legs)
     * was final is kept in `late_supplier_results` and never changes
     * `delivery_status`. A late Success may mean the item reached the player,
     * so no automatic refund (ADR-139 decision 29) and no cash refund
     * (ADR-004 2026-11-12 addendum, decision 4) goes ahead while one is
     * recorded. A late Failure blocks nothing.
     */
    public function lateSupplierResults(): HasMany
    {
        return $this->hasMany(LateSupplierResult::class);
    }

    public function scopeWithoutLateSupplierResult(Builder $query): Builder
    {
        return $query->whereDoesntHave('lateSupplierResults', fn (Builder $q) => $q->where('outcome', SupplierOutcome::Success->value));
    }

    public function scopeWithLateSupplierResult(Builder $query): Builder
    {
        return $query->whereHas('lateSupplierResults', fn (Builder $q) => $q->where('outcome', SupplierOutcome::Success->value));
    }

    public function scopeCompensated(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereHas('voucher')
            ->orWhereHas('voucherRedemption', fn (Builder $r) => $r->where('status', 'restored'))
            ->orWhereExists(function ($e) {
                $e->selectRaw('1')
                    ->from('ledger_entries')
                    ->where('ledger_entries.owner_type', LedgerOwnerType::ResellerWallet->value)
                    ->where('ledger_entries.type', 'wallet_refund')
                    ->where('ledger_entries.reference_type', 'order')
                    ->whereColumn('ledger_entries.reference_id', 'orders.id')
                    ->whereColumn('ledger_entries.owner_id', 'orders.wallet_reseller_id');
            }));
    }

    /**
     * ADR-102 2026-11-25 addendum, decision 3: the query mirror of
     * isRealised() — delivered, or partially delivered and compensated
     * (settled). OrderCompensationScopeTest holds the two equal.
     */
    public function scopeRealised(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('delivery_status', DeliveryStatus::Delivered->value)
            ->orWhere(fn (Builder $p) => $p
                ->where('delivery_status', DeliveryStatus::PartiallyDelivered->value)
                ->compensated()));
    }

    /**
     * ADR-124 2026-10-18 addendum, decision 3: an order nothing will
     * deliver again — Delivered (no exit in OrderStatusService), or
     * compensated (refused by fulfill() and every resend/retry/settle
     * guard, ADR-102 decision 1).
     */
    public function scopeClosed(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('delivery_status', DeliveryStatus::Delivered->value)
            ->orWhere(fn (Builder $c) => $c->compensated()));
    }

    /**
     * ADR-073: true once a `wallet_refund` ledger entry exists for
     * this order's reseller-wallet account. Always false for a
     * non-wallet order (`wallet_reseller_id` null). Promoted out of
     * `OrderController::alreadyRefundedToWallet()` (ADR-102 decision 1)
     * so both the admin-detail response and every resend/retry guard
     * share the exact same check, computed fresh (never cached/stored)
     * since it's a cheap indexed lookup and must never go stale.
     */
    public function isAlreadyRefundedToWallet(): bool
    {
        return $this->walletRefundQuery()->exists();
    }

    /**
     * ADR-102 decision 11 (b) — the underlying `LedgerEntry` itself,
     * not just the boolean above: the admin Order Detail "Wallet
     * Refund" card needs the actual `amount`/`created_at`, not just a
     * yes/no. A read model, from the `walletRefunds` relation (eager-load
     * it for a page of orders); the same entries `walletRefundQuery()`
     * matches, so the two can't drift on what counts as a refund.
     */
    public function walletRefundLedgerEntry(): ?LedgerEntry
    {
        return $this->walletRefundEntries()->first();
    }

    /**
     * Net Sales for one `orders` row, as SQL (ADR-086 addendum, Bug 4):
     * `final_amount` minus its `wallet_refund` ledger entries. A wallet
     * refund reverses a wallet debit; a storefront voucher already nets
     * out of the redeeming order's `final_amount`, so it needs nothing
     * here. A correlated subquery on `orders.id`, never the refund's own
     * `created_at`, so a later refund still nets against the day the order
     * was paid. Prod evidence it fixed: Naeem Industries order 27 (RM343.51
     * failed + refunded) and FixFast order 5 had inflated Sales.
     * The one PHP copy, used by Reports and Customer Analytics. The
     * `llm_report_orders` view inlines the same SQL (frozen migration);
     * `LlmReportViewParityTest` fails if the two drift.
     */
    public static function netSalesSql(): string
    {
        return 'final_amount - '.self::walletRefundSql();
    }

    /**
     * The `wallet_refund` total for one `orders` row, as SQL — the half of
     * netSalesSql() the Reports Bridge also nets from `selling_price`
     * (ADR-104 R7). Subtract it from a money column directly: on MySQL the
     * columns are unsigned, so `selling_price - final_amount` overflows.
     */
    public static function walletRefundSql(): string
    {
        $owner = LedgerOwnerType::ResellerWallet->value;

        return "COALESCE((SELECT SUM(wr.amount) FROM ledger_entries wr WHERE wr.owner_type = '{$owner}' AND wr.owner_id = orders.wallet_reseller_id AND wr.type = 'wallet_refund' AND wr.reference_type = 'order' AND wr.reference_id = orders.id), 0)";
    }

    /**
     * ADR-108 2026-10-04 addendum — the profit this order actually earned:
     * its `order_profit` ledger entries, a reasoned correction included.
     * Null when nothing was credited (not delivered, failed, refunded,
     * unpaid, sandbox). The `platform_profit`/`affiliate_profit` columns
     * are the expected profit — the plan the credit is made from — and
     * are not this.
     *
     * @return array{platform: int, affiliate: int}|null
     */
    public function earnedProfit(): ?array
    {
        return self::earnedProfitsFor(new Collection([$this]))[$this->id];
    }

    /**
     * earnedProfit() for a page or chunk of orders in one query: every
     * order id is a key.
     *
     * @param  Collection<int, Order>  $orders
     * @return array<int, array{platform: int, affiliate: int}|null>
     */
    public static function earnedProfitsFor(Collection $orders): array
    {
        $earned = array_fill_keys($orders->pluck('id')->all(), null);
        if ($earned === []) {
            return [];
        }

        LedgerEntry::query()
            ->where('type', 'order_profit')
            ->where('reference_type', 'order')
            ->whereIn('reference_id', array_keys($earned))
            ->selectRaw('reference_id, owner_type, SUM(amount) as total')
            ->groupBy('reference_id', 'owner_type')
            ->get()
            ->each(function (LedgerEntry $row) use (&$earned): void {
                $key = $row->owner_type === LedgerOwnerType::Platform->value ? 'platform' : 'affiliate';
                $earned[(int) $row->reference_id] ??= ['platform' => 0, 'affiliate' => 0];
                $earned[(int) $row->reference_id][$key] = (int) $row->total;
            });

        return $earned;
    }

    /**
     * ADR-102 2026-11-25 addendum, decision 1: this order's reseller-wallet
     * refunds as a relation, so a page of orders loads them in one query
     * (`with('walletRefunds')`). The owner must also be the order's own
     * wallet, which a relation can't compare to a parent column: read it
     * through walletRefundEntries(), never directly.
     */
    public function walletRefunds(): HasMany
    {
        return $this->hasMany(LedgerEntry::class, 'reference_id')
            ->where('reference_type', 'order')
            ->where('type', 'wallet_refund')
            ->where('owner_type', LedgerOwnerType::ResellerWallet->value)
            ->orderBy('id');
    }

    /** @return Collection<int, LedgerEntry> the refunds booked to this order's own wallet; none, and no query, for a non-wallet order */
    private function walletRefundEntries(): Collection
    {
        if ($this->wallet_reseller_id === null) {
            return new Collection;
        }

        return $this->walletRefunds->filter(fn (LedgerEntry $e) => (int) $e->owner_id === (int) $this->wallet_reseller_id)->values();
    }

    /** The fresh-read twin of walletRefundEntries(), for guards. */
    private function walletRefundQuery(): Builder
    {
        if ($this->wallet_reseller_id === null) {
            return LedgerEntry::query()->whereRaw('1 = 0');
        }

        return LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::ResellerWallet->value)
            ->where('owner_id', $this->wallet_reseller_id)
            ->where('type', 'wallet_refund')
            ->where('reference_type', 'order')
            ->where('reference_id', $this->id);
    }

    /**
     * ADR-073 decision 5: which `Reseller` (wallet) account placed this
     * order, distinct from `affiliate()` (which brand's storefront it
     * belongs to — always the primary brand for a wallet order). Null
     * for every non-wallet order.
     */
    public function walletReseller(): BelongsTo
    {
        return $this->belongsTo(Reseller::class, 'wallet_reseller_id');
    }

    /**
     * ADR-027 Phase 6: which membership (if any) funded this order at
     * the member price — null for every guest/standard order. Snapshot
     * for audit/traceability, not a live pricing dependency (ORD-9's
     * discipline: `member_discount_percent`/`normal_selling_price` are
     * already frozen onto the order itself).
     */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    /** ADR-141 decision 27: the Night Market card this order used, null for every other basis. */
    public function nightMarketCard(): BelongsTo
    {
        return $this->belongsTo(NightMarketCard::class);
    }

    /**
     * ADR-017 decision #4: "Delivery Logs" history — every admin
     * resend attempt, most recent first is left to the caller
     * (OrderController::show() orders it explicitly).
     */
    public function resendAttempts(): HasMany
    {
        return $this->hasMany(OrderResendAttempt::class);
    }

    /**
     * VCH-7 (ORD-7's other resolution path): at most one, enforced by
     * the unique index on vouchers.order_id, not just app logic — see
     * VoucherController::storeFromOrder().
     */
    public function voucher(): HasOne
    {
        return $this->hasOne(Voucher::class);
    }

    /**
     * ADR-102 decision 11 (a) — the voucher this order itself was PAID
     * WITH (`orders.voucher_id`, set by `VoucherService::redeem()` at
     * checkout), not the compensation voucher `voucher()` above
     * represents. Never eager-loaded/exposed anywhere before this —
     * the admin Order Detail "Voucher Used to Pay" card needs it.
     */
    public function paidWithVoucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class, 'voucher_id');
    }

    /**
     * ADR-024 decision #2 — the inverse relation: which Voucher (if
     * any) this order itself spent to pay for part of its price. At
     * most one, enforced by voucher_redemptions.order_id's unique
     * index. Distinct from voucher() above, which is Path B's "a
     * voucher was issued because this order failed."
     */
    public function voucherRedemption(): HasOne
    {
        return $this->hasOne(VoucherRedemption::class);
    }

    /**
     * ADR-153 decision 11: what a marketing voucher finally paid for this
     * order (less any give-back). Not a KOL's sales: the KOL revenue base,
     * statement lines and scorecard read `selling − this`.
     */
    public function marketingVoucherPaidSen(): int
    {
        $redemption = $this->voucherRedemption;

        return $redemption !== null && $redemption->voucher->isMarketing()
            ? max(0, $redemption->amount - (int) $redemption->restored_amount)
            : 0;
    }

    /** ADR-118 V1–V20: the KOL code redeemed on this order, if any. */
    public function promoCodeRedemption(): HasOne
    {
        return $this->hasOne(PromoCodeRedemption::class);
    }

    /** ADR-118 V6: the KOL code this order counts for, redeemed here or earlier. */
    public function attributedPromoCode(): BelongsTo
    {
        return $this->belongsTo(PromoCode::class, 'attributed_promo_code_id');
    }

    /** ADR-118 V18: the code applied at checkout, for the admin order detail. */
    public function promoCode(): BelongsTo
    {
        return $this->belongsTo(PromoCode::class);
    }

    /**
     * ADR-053 (REV-1..5): at most one, enforced by reviews.order_id's
     * unique index — the primary spam control on submission.
     */
    public function review(): HasOne
    {
        return $this->hasOne(Review::class);
    }

    /**
     * ADR-086 2026-10-25 addendum: one order, one place. A reseller-wallet
     * order also carries the primary brand's `affiliate_id` (ADR-073
     * decision 5), but it belongs to its Reseller only; an Affiliate's
     * figures (the primary brand's too) are its storefront orders. Every
     * admin view that filters or groups orders by Affiliate goes through
     * this or `affiliateKeySql()`.
     */
    public function scopeSoldByAffiliate(Builder $query, int $affiliateId, string $table = 'orders'): Builder
    {
        return $query->where("{$table}.affiliate_id", $affiliateId)->whereNull("{$table}.wallet_reseller_id");
    }

    /** The Affiliate an order counts toward, as SQL: null for a reseller-wallet order. */
    public static function affiliateKeySql(string $table = 'orders'): string
    {
        return "CASE WHEN {$table}.wallet_reseller_id IS NULL THEN {$table}.affiliate_id END";
    }

    /**
     * Scope a public storefront proof-of-ownership lookup (track-order,
     * review submission — ADR-011 / ADR-053) to the brand whose
     * storefront the request came in on (ADR-060 `X-Storefront-Host` →
     * `StorefrontBrand`). Without this an order number placed on one
     * affiliate's storefront resolves on any other's — a cross-tenant
     * leak of the buyer's game / masked contact / that brand's retail
     * price.
     *
     * An order placed on the primary brand's own storefront may carry
     * `affiliate_id = null` (legacy) or the primary affiliate's id;
     * a third-party affiliate sees only rows tagged with its own id.
     * Same shape as `ReviewCatalogController::gameReviews()`.
     */
    public function scopeForStorefrontBrand(Builder $query, Affiliate $brand): Builder
    {
        return $query->where(function (Builder $q) use ($brand) {
            $q->where('affiliate_id', $brand->id);

            if ($brand->is_primary) {
                $q->orWhereNull('affiliate_id');
            }
        });
    }
}
