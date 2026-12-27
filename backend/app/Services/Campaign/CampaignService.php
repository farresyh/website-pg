<?php

namespace App\Services\Campaign;

use App\Models\Campaign;
use App\Models\Order;
use App\Models\PlatformSettings;
use App\Models\PromoCode;
use App\Models\PromoCodeRedemption;
use App\Models\Reseller;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use App\Services\Pricing\PricingBasis;
use App\Services\Pricing\PricingResolution;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * ADR-118 (2026-11-04 addendum V1–V20): the one owner of promo codes on
 * the money path, a KOL's and an event promo's (ADR-158) alike.
 *
 * - quote(): read-only. Validates a code for one order and returns the
 *   lowered pricing (V3, V7, V10). Checkout applies it before
 *   computeTotal(), so `selling_price` and `platform_profit` are both
 *   after the promo (R1) and every existing profit writer stays correct.
 * - reserve(): the third instrument in CheckoutService::reserveAll()
 *   (V8), under the brand-level lock that serialises the new-customer rule;
 *   an event promo's under its own code's lock (ADR-158 decision 8).
 * - commit() / restore(): the delivery and failure seams (V9).
 *
 * The budget used is never a counter: it is Σ(amount − restored) over the
 * code's redemptions, read under the code's row lock.
 */
final class CampaignService
{
    /**
     * @throws InvalidPromoCodeException
     */
    public function quote(string $code, int $brandId, PricingResolution $pricing, PromoCustomer $customer): PromoQuote
    {
        $promo = $this->onBrand($code, $brandId);

        if ($promo === null) {
            throw new InvalidPromoCodeException(PromoRejection::Invalid);
        }

        if (! $promo->isRedeemableNow()) {
            throw new InvalidPromoCodeException(PromoRejection::Ended);
        }

        // ADR-158 decision 3: on the price before the discount.
        if ($promo->min_order_sen !== null && $pricing->sellingPriceSen < $promo->min_order_sen) {
            throw new InvalidPromoCodeException(PromoRejection::BelowMinimum);
        }

        $quote = $this->priced($promo, $pricing);

        if ($this->usedSen($promo) + $quote->discountSen > $promo->budget_sen) {
            throw new InvalidPromoCodeException(PromoRejection::Exhausted);
        }

        // Read-only, so a same-customer abandoned checkout does not block:
        // checkout cancels it first (V8), and reserve() re-checks under lock.
        if ($promo->campaign->isEvent()) {
            if ($this->hasUsed($promo, $customer, ignoreAbandonedOf: $customer)) {
                throw new InvalidPromoCodeException(PromoRejection::AlreadyUsed);
            }
        } elseif (! $this->isNewCustomer($brandId, $customer, ignoreAbandonedOf: $customer)) {
            throw new InvalidPromoCodeException(PromoRejection::NotNewCustomer);
        }

        return $quote;
    }

    /**
     * V8: an unpaid Pending checkout on this brand holding a promo
     * redemption, from a customer identical on email, phone and player
     * account — the one a fresh checkout may cancel and replace. A KOL code
     * looks across the brand's KOL codes, an event promo at itself only
     * (ADR-158 decision 25).
     */
    public function abandonedCheckoutOf(int $brandId, PromoCustomer $customer, string $code): ?Order
    {
        $promo = $this->onBrand($code, $brandId);

        $holders = $promo?->campaign->isEvent()
            ? $this->ordersHolding($promo, $customer)
            : $this->liveRedemptions($brandId)->map(fn (PromoCodeRedemption $r) => $r->order);

        return $holders
            ->first(fn (Order $order) => $order->payment_status === PaymentStatus::Pending
                && PromoCustomer::forOrder($order)->identicalTo($customer));
    }

    /** Why a code its customer's own unpaid checkout still holds is refused, in the words of its kind. */
    public function heldElsewhere(string $code): PromoRejection
    {
        $promo = PromoCode::query()->with('campaign')->where('code', PromoCode::normalise($code))->first();

        return $promo?->campaign->isEvent() ? PromoRejection::AlreadyUsed : PromoRejection::NotNewCustomer;
    }

    /**
     * Reserves the order's promo or returns false (the order then fails
     * closed, CheckoutService::reserveOrClose()). Callers hold the Order
     * lock; lock order Order → Voucher → Membership → the brand's codes.
     * Idempotent per order, like VoucherService::redeem().
     */
    public function reserve(Order $order): bool
    {
        if ($order->promo_code_id === null) {
            return true;
        }

        if (PromoCodeRedemption::query()->where('order_id', $order->id)->exists()) {
            return true;
        }

        return DB::transaction(function () use ($order) {
            // ADR-158 decision 8: an event promo has no rule across codes, so it locks its own row only.
            $isEvent = Campaign::query()->withoutGlobalScope('kind')
                ->where('kind', Campaign::KIND_EVENT)
                ->whereHas('promoCodes', fn (Builder $q) => $q->whereKey($order->promo_code_id))
                ->exists();

            // V5: one lock per brand, so two first orders with two KOLs' codes serialise.
            // ponytail: locks every active code of the brand; a per-brand lock row once codes number in the dozens.
            $codes = PromoCode::query()
                ->when(
                    $isEvent,
                    fn (Builder $q) => $q->whereKey($order->promo_code_id),
                    fn (Builder $q) => $q->whereHas('campaign', fn (Builder $q) => $q->where('kind', Campaign::KIND_KOL)->where('affiliate_id', $order->affiliate_id)),
                )
                ->where('is_active', true)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $promo = $codes->firstWhere('id', $order->promo_code_id);

            if ($promo === null || ! $promo->isRedeemableNow()) {
                return false;
            }

            // Locking reads from here on: under MySQL's REPEATABLE READ a plain
            // read would still see this transaction's first snapshot, taken
            // before the lock above was granted, and miss the redemption the
            // previous holder just committed (found by the concurrency test).
            if ($this->usedSen($promo, locking: true) + $order->promo_discount_sen > $promo->budget_sen) {
                return false;
            }

            $customer = PromoCustomer::forOrder($order->loadMissing('game:id,family'));
            $eligible = $isEvent
                ? ! $this->hasUsed($promo, $customer, locking: true)
                : $this->isNewCustomer($order->affiliate_id, $customer, exceptOrderId: $order->id, locking: true);

            if (! $eligible) {
                return false;
            }

            PromoCodeRedemption::query()->create([
                'promo_code_id' => $promo->id,
                'order_id' => $order->id,
                'amount_sen' => $order->promo_discount_sen,
                'status' => PromoCodeRedemption::STATUS_RESERVED,
            ]);

            return true;
        });
    }

    /**
     * Delivered: the redemption is permanent. V9: a redemption already
     * restored (a Paid-after-Failed order an admin then delivered) is
     * re-reserved unconditionally — the discount was given, so it never
     * blocks a delivery; going past the budget is flagged, not refused.
     */
    public function commit(int $orderId): void
    {
        $redemption = PromoCodeRedemption::query()->where('order_id', $orderId)->lockForUpdate()->first();

        if ($redemption === null || $redemption->status === PromoCodeRedemption::STATUS_COMMITTED) {
            return;
        }

        $this->claimLaterOrders($redemption);

        if ($redemption->status === PromoCodeRedemption::STATUS_RESERVED) {
            $redemption->update(['status' => PromoCodeRedemption::STATUS_COMMITTED]);

            return;
        }

        $redemption->update(['status' => PromoCodeRedemption::STATUS_COMMITTED, 'restored_sen' => 0, 'restored_at' => null]);

        $promo = $redemption->promoCode()->firstOrFail();
        $overCap = $this->usedSen($promo) > $promo->budget_sen;
        $redemption->update(['over_cap' => $overCap]);

        Log::warning('Promo redemption re-reserved after a restore', [
            'order_id' => $orderId,
            'promo_code_id' => $promo->id,
            'over_cap' => $overCap,
        ]);
    }

    /**
     * ADR-102 2026-12-01 addendum: VoucherService::reopen()'s twin. The budget
     * is a sum over held redemptions (no counter), so nothing else moves.
     */
    public function reopen(int $orderId): void
    {
        PromoCodeRedemption::query()
            ->where('order_id', $orderId)
            ->where('status', PromoCodeRedemption::STATUS_COMMITTED)
            ->update(['status' => PromoCodeRedemption::STATUS_RESERVED]);
    }

    /**
     * Payment failed (whole) or the order was compensated (the undelivered
     * share, mirroring VoucherService::restore()). Null is the whole
     * redemption. A restored redemption frees the customer's slot (V5).
     */
    public function restore(int $orderId, ?int $amountSen = null): void
    {
        $redemption = PromoCodeRedemption::query()
            ->where('order_id', $orderId)
            ->where('status', PromoCodeRedemption::STATUS_RESERVED)
            ->lockForUpdate()
            ->first();

        if ($redemption === null) {
            return;
        }

        $restored = min($amountSen ?? $redemption->amount_sen, $redemption->amount_sen);

        if ($restored <= 0) {
            $redemption->update(['status' => PromoCodeRedemption::STATUS_COMMITTED]);
            $this->claimLaterOrders($redemption);

            return;
        }

        $redemption->update(['status' => PromoCodeRedemption::STATUS_RESTORED, 'restored_sen' => $restored, 'restored_at' => now()]);

        if ($redemption->heldSen() > 0) {
            $this->claimLaterOrders($redemption);
        }
    }

    /**
     * V6/V21: the code a new order on this brand counts for — the one
     * the customer kept something from, the oldest if two match (V23).
     * Null for a customer no KOL brought in. Stamped at order creation; a
     * stamp with a value is never rewritten.
     */
    public function attributionFor(int $brandId, PromoCustomer $customer): ?int
    {
        if (! $this->brandHasCampaigns($brandId)) {
            return null;
        }

        return $this->redemptionsOnBrand($brandId)
            ->kept()
            ->orderBy('id')
            ->get()
            ->first(fn (PromoCodeRedemption $r) => PromoCustomer::forOrder($r->order)->sameAs($customer))
            ?->promo_code_id;
    }

    /**
     * V22: orders the customer placed before this redemption was kept were
     * stamped with nothing. After the delivery commits, so it never waits on
     * another order's row inside a delivery, and a failure can't undo one.
     *
     * ponytail: an order committing in the same milliseconds stays unstamped;
     * a nightly sweep if it is ever seen.
     */
    private function claimLaterOrders(PromoCodeRedemption $redemption): void
    {
        // ADR-158 decision 7: an event promo never takes a customer.
        if ($redemption->promoCode->campaign->isEvent()) {
            return;
        }

        DB::afterCommit(function () use ($redemption) {
            try {
                $first = Order::query()->with('game:id,family')->findOrFail($redemption->order_id);
                $customer = PromoCustomer::forOrder($first);

                $ids = Order::query()
                    ->with('game:id,family')
                    ->where('affiliate_id', $first->affiliate_id)
                    ->where('id', '>', $first->id)
                    ->whereNull('attributed_promo_code_id')
                    ->whereNull('wallet_reseller_id')
                    ->where('is_test', false)
                    ->get(['id', 'game_id', 'customer_email', 'customer_phone_msisdn', 'player_id', 'server_id'])
                    ->filter(fn (Order $order) => PromoCustomer::forOrder($order)->sameAs($customer))
                    ->modelKeys();

                Order::query()->whereKey($ids)->whereNull('attributed_promo_code_id')
                    ->update(['attributed_promo_code_id' => $redemption->promo_code_id]);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    public function usedSen(PromoCode $promo, bool $locking = false): int
    {
        return (int) PromoCodeRedemption::query()
            ->where('promo_code_id', $promo->id)
            ->when($locking, fn (Builder $q) => $q->sharedLock())
            ->get(['amount_sen', 'restored_sen'])
            ->sum(fn (PromoCodeRedemption $r) => $r->heldSen());
    }

    /** V10: the code form's list — would this (unsaved) code be refused on this price? */
    public function refusedOn(PromoCode $promo, PricingResolution $pricing): bool
    {
        try {
            $this->priced($promo, $pricing);

            return false;
        } catch (InvalidPromoCodeException) {
            return true;
        }
    }

    /**
     * V3 + V10: the discount on this order, refused below the panel margin
     * floor. ADR-158 decision 11: one the affiliate pays for has no floor,
     * since its held budget covers a loss, and works on the affiliate's own
     * basis and on Standard, where a lapsed tier prices.
     */
    private function priced(PromoCode $promo, PricingResolution $pricing): PromoQuote
    {
        // The code form's probe has no campaign yet: a KOL code's rules.
        $paidByAffiliate = $promo->campaign?->isFundedByAffiliate() ?? false;
        $allowed = $paidByAffiliate ? [PricingBasis::Standard, PricingBasis::Affiliate] : [PricingBasis::Standard];

        // V2: Member is turned off by checkout before pricing; Fixed is joki.
        if (! in_array($pricing->basis, $allowed, true)) {
            throw new InvalidPromoCodeException(PromoRejection::NotApplicable);
        }

        $discount = intdiv($pricing->sellingPriceSen * (int) round((float) $promo->discount_percent * 100), 10_000);

        if ($promo->max_discount_sen !== null) {
            $discount = min($discount, $promo->max_discount_sen);
        }

        $after = $pricing->withPromoDiscount($discount, $paidByAffiliate);
        $belowFloor = ! $paidByAffiliate
            && $after->platformProfitSen * 100 < (float) PlatformSettings::current()->campaign_min_margin_percent * $after->sellingPriceSen;

        if ($discount <= 0 || $belowFloor) {
            throw new InvalidPromoCodeException(PromoRejection::NotApplicable);
        }

        return new PromoQuote($promo->id, $discount, $after, creditsKol: ! ($promo->campaign?->isEvent() ?? false));
    }

    /**
     * V5: no delivered order on the brand (wallet orders excluded), no live
     * redemption of any of the brand's codes, and not a reseller's own
     * email or phone.
     *
     * ponytail: scans the brand's delivered orders in PHP (any one of email,
     * phone or account matches); `customer_phone_msisdn` now lets the phone
     * part move into SQL when this shows in Pulse.
     */
    private function isNewCustomer(int $brandId, PromoCustomer $customer, ?int $exceptOrderId = null, ?PromoCustomer $ignoreAbandonedOf = null, bool $locking = false): bool
    {
        $boughtBefore = Order::query()
            ->with('game:id,family')
            ->where('affiliate_id', $brandId)
            ->whereNull('wallet_reseller_id')
            ->where('is_test', false)
            ->whereIn('delivery_status', [DeliveryStatus::Delivered->value, DeliveryStatus::PartiallyDelivered->value])
            ->when($exceptOrderId, fn (Builder $q) => $q->whereKeyNot($exceptOrderId))
            ->get(['id', 'game_id', 'customer_email', 'customer_phone_msisdn', 'player_id', 'server_id'])
            ->contains(fn (Order $o) => PromoCustomer::forOrder($o)->sameAs($customer));

        if ($boughtBefore) {
            return false;
        }

        $holdsOne = $this->liveRedemptions($brandId, $locking)
            ->reject(fn (PromoCodeRedemption $r) => $r->order_id === $exceptOrderId)
            ->reject(fn (PromoCodeRedemption $r) => $ignoreAbandonedOf !== null
                && $r->order->payment_status === PaymentStatus::Pending
                && PromoCustomer::forOrder($r->order)->identicalTo($ignoreAbandonedOf))
            ->contains(fn (PromoCodeRedemption $r) => PromoCustomer::forOrder($r->order)->sameAs($customer));

        if ($holdsOne) {
            return false;
        }

        return ! Reseller::query()->get(['email', 'phone'])
            ->contains(fn (Reseller $r) => $customer->matchesContact($r->email, PhoneNumber::canonical($r->phone, 'MY')));
    }

    private function holding(PromoCode $promo): Builder
    {
        return PromoCodeRedemption::query()->where('promo_code_id', $promo->id)->whereColumn('restored_sen', '<', 'amount_sen');
    }

    private function onBrand(string $code, int $brandId): ?PromoCode
    {
        $promo = PromoCode::query()->with('campaign')->where('code', PromoCode::normalise($code))->first();

        return $promo?->campaign->affiliate_id === $brandId ? $promo : null;
    }

    /** ADR-158 decision 4: once per customer per event promo, whatever they bought before. */
    private function hasUsed(PromoCode $promo, PromoCustomer $customer, ?PromoCustomer $ignoreAbandonedOf = null, bool $locking = false): bool
    {
        $orderIds = null;

        if ($locking) {
            $orderIds = $this->holding($promo)->sharedLock()->pluck('order_id');

            // An order this transaction's snapshot is too old to show can't be compared: refuse, nothing is paid yet.
            if (Order::query()->whereKey($orderIds)->count() < $orderIds->count()) {
                return true;
            }
        }

        return $this->ordersHolding($promo, $customer, $orderIds)
            ->reject(fn (Order $order) => $ignoreAbandonedOf !== null
                && $order->payment_status === PaymentStatus::Pending
                && PromoCustomer::forOrder($order)->identicalTo($ignoreAbandonedOf))
            ->isNotEmpty();
    }

    /**
     * ADR-158 decisions 4 and 27: this customer's orders that still hold some
     * of an event promo; a full refund lets go, a partial delivery does not.
     * SQL narrows, `sameAs()` decides. Only redemptions are ever locked:
     * locking another buyer's order here would deadlock with its delivery.
     *
     * @param  ?Collection<int, int>  $orderIds  read under lock by the caller; null reads them here
     * @return Collection<int, Order>
     */
    private function ordersHolding(PromoCode $promo, PromoCustomer $customer, ?Collection $orderIds = null): Collection
    {
        return Order::query()
            ->with('game:id,family')
            ->whereIn('id', $orderIds ?? $this->holding($promo)->select('order_id'))
            ->where(fn (Builder $q) => $q
                ->whereRaw('LOWER(TRIM(customer_email)) = ?', [Str::lower(trim($customer->email))])
                ->orWhereRaw('TRIM(player_id) = ?', [trim($customer->playerId)])
                ->when($customer->phone !== null, fn (Builder $q) => $q->orWhere('customer_phone_msisdn', $customer->phone)))
            ->get(['id', 'game_id', 'customer_email', 'customer_phone_msisdn', 'player_id', 'server_id', 'payment_status', 'payment_ref', 'payment_gateway', 'order_number'])
            ->filter(fn (Order $order) => PromoCustomer::forOrder($order)->sameAs($customer))
            ->values();
    }

    /** @return Collection<int, PromoCodeRedemption> */
    private function liveRedemptions(int $brandId, bool $locking = false): Collection
    {
        if (! $this->brandHasCampaigns($brandId)) {
            return collect();
        }

        return $this->redemptionsOnBrand($brandId)
            ->whereIn('status', [PromoCodeRedemption::STATUS_RESERVED, PromoCodeRedemption::STATUS_COMMITTED])
            ->when($locking, fn (Builder $q) => $q->sharedLock())
            ->get();
    }

    private function redemptionsOnBrand(int $brandId): Builder
    {
        return PromoCodeRedemption::query()
            ->with('order:id,game_id,customer_email,customer_phone_msisdn,player_id,server_id,payment_status,payment_ref,payment_gateway,order_number', 'order.game:id,family')
            ->whereHas('promoCode.campaign', fn (Builder $q) => $q->where('kind', Campaign::KIND_KOL)->where('affiliate_id', $brandId));
    }

    private function brandHasCampaigns(int $brandId): bool
    {
        return Campaign::query()->where('affiliate_id', $brandId)->exists();
    }
}
