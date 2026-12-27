<?php

namespace App\Services\CsAssistant;

use App\Models\Affiliate;
use App\Models\CsAssistantSettings;
use App\Models\CsBotDraft;
use App\Models\CsMessage;
use App\Models\CustomerNotification;
use App\Models\Order;
use App\Models\WhatsappContact;
use App\Services\Affiliate\AffiliateStatus;
use App\Services\Notification\WhatsAppRecipient;
use App\Services\Order\PaymentStatus;
use App\Services\Region\Region;
use App\Support\BrandIdentity;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What Laravel knows about a CS chat, looked up from the database and never
 * from the message text (decisions 9 and 13): the brand, and the facts of the
 * order the customer named. Shared by the nightly suggester and the responder.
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
     * 2026-12-26 addendum, decision 12: the knowledge is Malaysian, so a chat
     * about another region's order goes to staff. The order says which region;
     * without one, the sender's own number does, and a hidden number counts
     * as Malaysian.
     *
     * @param  list<string>  $orderNumbers
     */
    public static function isForeign(array $orderNumbers, ?string $phone): bool
    {
        $regions = $orderNumbers === [] ? collect() : Order::query()->whereIn('order_number', $orderNumbers)->pluck('region');

        return $regions->isEmpty()
            ? $phone !== null && ! str_starts_with($phone, '60')
            : $regions->contains(fn (Region|string|null $region) => ($region instanceof Region ? $region : Region::tryFrom((string) $region)) !== Region::MY);
    }

    private const GIVEN_BACK = 'Team: (dealt with the request above and gave this chat back to you)';

    /**
     * Decision 7: the last two hours of the chat before this burst, for the
     * model: the customer, the assistant (its answers are on the draft rows,
     * not in `cs_messages`) and staff. A chat staff gave back says so: without
     * that line the model hands "nak cakap dengan orang" over again (2026-12-27 addendum).
     *
     * @param  Collection<int, CsMessage>  $chat  oldest first
     * @param  Collection<int, CsBotDraft>  $answers  the assistant's answered drafts in this chat
     * @param  Collection<int, CarbonInterface>  $givenBackAt  when staff gave this chat back
     * @return array{lines: list<string>, order_numbers: list<string>, answered: bool}
     */
    public static function recent(Collection $chat, Collection $answers, CsMessage $first, Collection $givenBackAt): array
    {
        $since = $first->sent_at->copy()->subMinutes(CsConversation::GAP_MINUTES);
        $messages = $chat->filter(fn (CsMessage $m) => $m->sent_at->gte($since) && ($m->sent_at->lt($first->sent_at) || ($m->sent_at->eq($first->sent_at) && $m->id < $first->id)));
        $answers = $answers->filter(fn (CsBotDraft $d) => $d->created_at->gte($since));

        $lines = $messages
            ->filter(fn (CsMessage $m) => $m->sender !== CsMessage::SENDER_SYSTEM)
            ->map(fn (CsMessage $m) => ['at' => $m->sent_at, 'line' => ($m->sender === CsMessage::SENDER_STAFF ? 'Team: ' : 'Customer: ').($m->body ?? "[{$m->type}]")])
            ->concat($answers->map(fn (CsBotDraft $d) => ['at' => $d->created_at, 'line' => 'You: '.CsTextRedactor::redact((string) $d->reply)]))
            ->whenNotEmpty(fn (Collection $lines) => $lines->concat($givenBackAt
                ->filter(fn (CarbonInterface $at) => $at->gte($since))
                ->map(fn (CarbonInterface $at) => ['at' => $at, 'line' => self::GIVEN_BACK])))
            ->sortBy(fn (array $l) => $l['at']->getTimestamp())
            ->pluck('line')->values()->all();

        return [
            'lines' => $lines,
            'order_numbers' => $messages->where('sender', CsMessage::SENDER_CUSTOMER)->flatMap(fn (CsMessage $m) => $m->order_numbers ?? [])->unique()->values()->all(),
            'answered' => $answers->isNotEmpty(),
        ];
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

    /**
     * 2026-12-27 third addendum: the open order of a customer who named none.
     * Open: paid, and neither delivered nor compensated. The number is what
     * WhatsApp shows, else the one OpenWA has proven this hidden chat to be
     * (ADR-116 2026-11-03 addendum); a chat nobody has proven finds nothing.
     * One that needs a person wins, else the newest.
     */
    public static function openOrderOf(WhatsAppRecipient $customer): ?string
    {
        $phone = $customer->phone
            ?? ($customer->chatId === null ? null : WhatsappContact::query()->where('chat_id', $customer->chatId)->value('phone'));

        if ($phone === null) {
            return null;
        }

        $orders = Order::query()
            ->where('customer_phone_msisdn', $phone)
            ->where('is_test', false)
            ->whereNull('wallet_reseller_id')
            ->where('payment_status', PaymentStatus::Paid)
            ->whereNot(fn (Builder $q) => $q->closed())
            ->with(['game:id,name,delivery_mode', 'package:id,name'])
            ->latest('id')
            ->get();

        return ($orders->first(fn (Order $order) => CsOrderSituation::of(self::factsOf($order))->forcedHandover !== null) ?? $orders->first())?->order_number;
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
