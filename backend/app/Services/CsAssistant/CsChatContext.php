<?php

namespace App\Services\CsAssistant;

use App\Models\Affiliate;
use App\Models\CsAssistantSettings;
use App\Models\CsMessage;
use App\Models\CustomerNotification;
use App\Models\Order;
use App\Services\Affiliate\AffiliateStatus;
use App\Services\Order\PaymentStatus;
use App\Support\BrandIdentity;
use Illuminate\Support\Collection;

/**
 * What Laravel knows about a CS chat, looked up from the database and never
 * from the message text (decisions 9 and 13): the brand, and the facts of the
 * order the customer named. Shared by the nightly suggester and Shadow.
 */
final class CsChatContext
{
    /**
     * Decision 9 (2026-11-30 addendum, 3): the order's own brand, else that of
     * our latest send to the chat before the question, else the store named
     * in the storefront's Contact Support prefill when it is exactly an active
     * brand's name, else unknown (null). A forged prefill only gets another
     * brand's public answers.
     *
     * @param  list<string>  $orderNumbers
     * @param  Collection<int, CsMessage>  $chat  oldest first
     */
    public static function brand(array $orderNumbers, Collection $chat, CsMessage $first): ?int
    {
        if ($orderNumbers !== []) {
            $id = Order::query()->whereIn('order_number', $orderNumbers)->value('affiliate_id');
            if ($id !== null) {
                return $id;
            }
        }

        // Only a send about an order says which brand; a STOP reply or a handover text does not.
        $orders = CustomerNotification::query()->whereKey($chat->pluck('customer_notification_id')->filter()->unique()->values())
            ->whereNotNull('order_id')->pluck('order_id', 'id');
        $sends = $chat->filter(fn (CsMessage $m) => $orders->has($m->customer_notification_id));
        $send = $sends->filter(fn (CsMessage $m) => $m->sent_at->lte($first->sent_at))->last() ?? $sends->first();

        if ($send !== null) {
            return Order::query()->whereKey($orders[$send->customer_notification_id])->value('affiliate_id');
        }

        return self::prefilledBrand($chat, $first);
    }

    /** `whatsapp.ts` / `OrderStatusTracker.tsx`: "Salam support {store}, saya …". */
    private const PREFILL = '/^\s*salam support (.+?), saya /iu';

    /** @param  Collection<int, CsMessage>  $chat  oldest first */
    private static function prefilledBrand(Collection $chat, CsMessage $first): ?int
    {
        $named = $chat
            ->filter(fn (CsMessage $m) => $m->sender === CsMessage::SENDER_CUSTOMER && $m->sent_at->lte($first->sent_at) && filled($m->body))
            ->reverse()
            ->map(fn (CsMessage $m) => preg_match(self::PREFILL, (string) $m->body, $match) === 1 ? mb_strtolower(trim($match[1])) : null)
            ->first(fn (?string $name) => $name !== null);

        if ($named === null) {
            return null;
        }

        $ids = Affiliate::query()->where('status', AffiliateStatus::Active->value)->pluck('id')
            ->filter(fn (int $id) => mb_strtolower(BrandIdentity::of($id)->name) === $named)
            ->values();

        return $ids->count() === 1 ? $ids->first() : null;
    }

    /**
     * The facts CsOrderSituation reads, or null when none of the numbers is
     * an order. Of the orders the customer named, the newest one that forces
     * a handover wins (decision 6: a failed or late order always reaches a
     * person), else the newest paid one, else the newest. D134: a newer
     * unpaid retry once hid an older paid order that had failed.
     *
     * @param  list<string>  $orderNumbers
     * @return array{payment_status: string, delivery_status: string, minutes_since_paid: ?int, expected_minutes: ?int, package: ?string, game: ?string}|null
     */
    public static function orderFacts(array $orderNumbers): ?array
    {
        if ($orderNumbers === []) {
            return null;
        }

        $facts = Order::query()
            ->where('is_test', false)
            ->whereIn('order_number', $orderNumbers)
            ->with(['game:id,name,delivery_mode', 'package:id,name'])
            ->latest('id')
            ->get()
            ->map(fn (Order $order) => self::factsOf($order));

        return $facts->first(fn (array $f) => CsOrderSituation::of($f)->forcedHandover !== null)
            ?? $facts->firstWhere('payment_status', PaymentStatus::Paid->value)
            ?? $facts->first();
    }

    /** @return array{payment_status: string, delivery_status: string, minutes_since_paid: ?int, expected_minutes: ?int, package: ?string, game: ?string} */
    private static function factsOf(Order $order): array
    {
        $paid = $order->payment_status === PaymentStatus::Paid;

        return [
            'payment_status' => $order->payment_status->value,
            'delivery_status' => $order->delivery_status->value,
            'minutes_since_paid' => $paid && $order->paid_at !== null ? (int) $order->paid_at->diffInMinutes(now()) : null,
            // Decision 7: a manual game has its own, longer limit (a panel setting; games carry no per-game time).
            'expected_minutes' => $order->game?->delivery_mode === 'manual' ? CsAssistantSettings::current()->manual_handover_minutes : null,
            'package' => $order->package?->name,
            'game' => $order->game?->name,
        ];
    }
}
