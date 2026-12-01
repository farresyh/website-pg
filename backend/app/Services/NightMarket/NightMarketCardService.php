<?php

namespace App\Services\NightMarket;

use App\Models\NightMarketCard;
use App\Models\Order;
use App\Services\Campaign\PromoCustomer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ADR-141 decision 15: the card is the fourth checkout instrument, beside
 * the voucher, the member quota and the promo code, with their lifecycle
 * and call sites: reserved in `CheckoutService::reserveAll` (under the
 * Order lock), given back in `OrderPaymentOutcomeService::applyFailed` and,
 * on a full failure only, in `OrderSettlementService::settle`; made
 * permanent in `OrderFulfillmentService::commitInstruments`. Shaped like
 * `CampaignService`'s reserve / commit / restore. Every method is a no-op
 * for an order that used no card, and idempotent per order.
 */
final class NightMarketCardService
{
    /**
     * Claims the order's card, or fails closed (the order then fails, as a
     * lost voucher race does). Decision 11: one card per package per player
     * identity per week on the brand, whichever email it was dealt to, so
     * every card of that brand, week and package is locked together, in id
     * order, before the check (two checkouts for the same package can never
     * deadlock or both pass).
     */
    public function reserve(Order $order): bool
    {
        if ($order->night_market_card_id === null) {
            return true;
        }

        return DB::transaction(function () use ($order) {
            $card = NightMarketCard::query()->find($order->night_market_card_id);

            if ($card === null || (int) $card->affiliate_id !== (int) $order->affiliate_id || (int) $card->package_id !== (int) $order->package_id) {
                return false;
            }

            $group = NightMarketCard::query()
                ->where('affiliate_id', $card->affiliate_id)
                ->whereDate('week_key', $card->week_key)
                ->where('package_id', $card->package_id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $card = $group->firstWhere('id', $card->id);

            if ($card->order_id !== null && (int) $card->order_id === (int) $order->id && $card->status !== NightMarketCard::STATUS_AVAILABLE) {
                return true;
            }

            if ($card->status !== NightMarketCard::STATUS_AVAILABLE) {
                return false;
            }

            $buyer = PromoCustomer::forOrder($order->loadMissing('game:id,family'));
            $taken = $group->filter(fn (NightMarketCard $c) => $c->id !== $card->id
                && in_array($c->status, [NightMarketCard::STATUS_RESERVED, NightMarketCard::STATUS_BOUGHT], true)
                && $c->order_id !== null);

            $sameBuyer = Order::query()
                ->with('game:id,family')
                ->whereIn('id', $taken->pluck('order_id'))
                ->get()
                ->contains(fn (Order $other) => PromoCustomer::forOrder($other)->sameAs($buyer));

            if ($sameBuyer) {
                return false;
            }

            $card->update([
                'status' => NightMarketCard::STATUS_RESERVED,
                'order_id' => $order->id,
                'reserved_at' => now(),
            ]);
            $this->forgetShownCards($card);

            return true;
        });
    }

    /** Delivered (or partly delivered and compensated): the card is spent for good. */
    public function commit(int $orderId): void
    {
        $card = NightMarketCard::query()->where('order_id', $orderId)->lockForUpdate()->first();

        if ($card === null || $card->status === NightMarketCard::STATUS_BOUGHT) {
            return;
        }

        if ($card->status !== NightMarketCard::STATUS_RESERVED) {
            // Given back after a failure, then delivered after all (a late resend): the card was
            // released and may already be someone else's, so it is left as it is.
            Log::warning('Night Market card not committed: it was released before the order delivered', [
                'order_id' => $orderId,
                'card_id' => $card->id,
                'status' => $card->status,
            ]);

            return;
        }

        $card->update(['status' => NightMarketCard::STATUS_BOUGHT, 'bought_at' => now()]);
        $this->forgetShownCards($card);
    }

    /**
     * ADR-102 2026-12-01 addendum: VoucherService::reopen()'s twin. The card
     * stays the order's, reserved, so restore() can release it or a resend
     * commit it again.
     */
    public function reopen(int $orderId): void
    {
        $card = NightMarketCard::query()
            ->where('order_id', $orderId)
            ->where('status', NightMarketCard::STATUS_BOUGHT)
            ->lockForUpdate()
            ->first();

        if ($card === null) {
            return;
        }

        $card->update(['status' => NightMarketCard::STATUS_RESERVED, 'bought_at' => null]);
        $this->forgetShownCards($card);
    }

    /**
     * A failed payment, or a delivery that failed in full (decision 16): the
     * card can be bought again, but only inside its own week, which checkout
     * checks. A card already bought is never given back.
     */
    public function restore(int $orderId): void
    {
        $card = NightMarketCard::query()
            ->where('order_id', $orderId)
            ->where('status', NightMarketCard::STATUS_RESERVED)
            ->lockForUpdate()
            ->first();

        if ($card === null) {
            return;
        }

        $card->update([
            'status' => NightMarketCard::STATUS_AVAILABLE,
            'order_id' => null,
            'reserved_at' => null,
        ]);
        $this->forgetShownCards($card);
    }

    /** Decision 28: the cards page's cached answer is dropped once the change is committed. */
    private function forgetShownCards(NightMarketCard $card): void
    {
        DB::afterCommit(fn () => NightMarketCards::forget($card));
    }
}
