<?php

namespace App\Services\Tracking;

use App\Models\MembershipCheckoutAttempt;
use App\Models\Order;
use App\Services\Payment\Charge;
use App\Services\Pricing\PricingBasis;
use App\Support\Money;
use Carbon\CarbonInterface;

/**
 * ADR-151 decisions 6, 9 and 11: one purchase, as every vendor receives it.
 *
 * `value` is what the customer paid, in the currency they paid in: the
 * order's charge (`Order::expectedCharge()`: `final_amount` for a Malaysian
 * order, ADR-151 2026-12-14 addendum) or a membership attempt's
 * `total_charged_sen`. `ref` is the order or subscription number: GA4's
 * `transaction_id` and the Meta/TikTok event ID, so the browser's copy is
 * deduplicated. `itemId` matches the storefront's (`{game}:{package}`).
 * No cost, margin, contact or Player ID ever enters it (a hashed contact
 * travels beside it, `HashedContact`), and `coupon` is a
 * promo/KOL code only, never a voucher.
 */
final readonly class PurchaseEvent
{
    public const SUBJECT_ORDER = 'order';

    public const SUBJECT_MEMBERSHIP = 'membership';

    public function __construct(
        public string $subjectType,
        public int $subjectId,
        public string $ref,
        public Charge $value,
        public ?string $coupon,
        public string $gameSlug,
        public string $gameName,
        public string $itemName,
        public string $kind,
        public CarbonInterface $occurredAt,
    ) {}

    public static function fromOrder(Order $order): self
    {
        $order->loadMissing(['game', 'package', 'promoCode', 'jokiOrder']);

        $kind = match (true) {
            $order->jokiOrder !== null => 'joki',
            $order->pricing_basis === PricingBasis::NightMarket => 'night_market',
            default => 'topup',
        };

        return new self(
            subjectType: self::SUBJECT_ORDER,
            subjectId: $order->id,
            ref: $order->order_number,
            value: $order->expectedCharge(),
            coupon: $order->promoCode?->code,
            gameSlug: $order->game?->slug ?? 'unknown',
            gameName: $order->game?->name ?? 'Unknown',
            itemName: $order->package?->name ?? 'Unknown',
            kind: $kind,
            occurredAt: $order->paid_at ?? $order->updated_at ?? now(),
        );
    }

    public static function fromMembershipAttempt(MembershipCheckoutAttempt $attempt): self
    {
        $attempt->loadMissing('membershipPlan');

        return new self(
            subjectType: self::SUBJECT_MEMBERSHIP,
            subjectId: $attempt->id,
            ref: $attempt->subscription_number,
            value: $attempt->expectedCharge(),
            coupon: null,
            gameSlug: 'membership',
            gameName: 'Membership',
            itemName: $attempt->membershipPlan?->name ?? 'Membership',
            kind: 'membership',
            occurredAt: $attempt->updated_at ?? now(),
        );
    }

    public function itemId(): string
    {
        return $this->gameSlug.':'.$this->itemName;
    }

    /** The amount in major units, as every vendor takes it (beside `value->currency`). */
    public function valueMajor(): float
    {
        return (float) Money::decimal($this->value);
    }
}
