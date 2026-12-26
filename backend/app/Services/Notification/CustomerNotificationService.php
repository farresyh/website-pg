<?php

namespace App\Services\Notification;

use App\Jobs\SendOrderPaymentReceiptJob;
use App\Models\CustomerNotification;
use App\Models\JokiSetting;
use App\Models\Membership;
use App\Models\MessageSubscription;
use App\Models\Order;
use App\Models\OrderPaymentReceipt;
use App\Models\OrderResendAttempt;
use App\Models\PlatformSettings;
use App\Models\Voucher;
use App\Models\VoucherRedemption;
use App\Models\WhatsappContact;
use App\Services\Fulfillment\LateFailureReopenService;
use App\Services\Membership\BuyerPromo;
use App\Services\Membership\MembershipReminderService;
use App\Services\Order\DeliveryStatus;
use App\Services\Region\Region;
use App\Support\BrandIdentity;
use App\Support\MalaysiaTime;
use App\Support\Money;
use App\Support\PhoneNumber;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ADR-116: the one place a customer WhatsApp notification is decided,
 * worded, recorded and queued. Callers (VoucherController,
 * OrderFulfillmentService, CustomerWhatsAppInboundService) name the event;
 * this class applies every rule:
 * - scope: storefront orders only, never reseller-wallet or `is_test`;
 * - the master switch and CS-session config (a `skipped` row, so the admin
 *   sees why nothing went out);
 * - phone normalisation;
 * - per-brand wording.
 * De-duplication and pacing are WhatsAppOutbox's.
 *
 * Call it after the DB transaction that created the voucher or delivered
 * the order has committed. The one exception is `orderPaymentReceipt()`,
 * an email: it is called inside the transaction that makes the order Paid.
 */
final class CustomerNotificationService
{
    public const EVENT_VOUCHER_ISSUED = 'voucher_issued';

    public const EVENT_VOUCHER_RESTORED = 'voucher_restored';

    public const EVENT_DELIVERED_RECEIPT = 'delivered_receipt';

    public const EVENT_STATUS_CARD = 'status_card';

    public const EVENT_STOP_REPLY = 'stop_reply';

    public const EVENT_START_REPLY = 'start_reply';

    public const EVENT_ORDER_NOT_FOUND = 'order_not_found';

    public const EVENT_JOKI_PROGRESS = 'joki_progress';

    public const EVENT_NIGHT_MARKET_OPT_IN = 'nm_opt_in';

    public const EVENT_NIGHT_MARKET_OPEN = 'nm_open';

    public const EVENT_OPT_IN_INVALID = 'opt_in_invalid';

    public const EVENT_MEMBERSHIP_OPT_IN = 'membership_opt_in';

    public const EVENT_MEMBERSHIP_FINAL = 'membership_final';

    /**
     * ADR-068 2026-11-29 addendum, decision 18: the one STOP line, true for
     * every message that carries it, since one STOP ends every purpose. Not
     * on voucher messages (they still go after a STOP), "order not found",
     * or the STOP/START replies.
     */
    public const STOP_FOOTER = 'Reply STOP to stop all messages from us.';

    public function __construct(private readonly WhatsAppOutbox $outbox) {}

    /**
     * ADR-116 2026-12-06 addendum, decisions 1–3 and 11–16, and its second
     * addendum, B: the order payment receipt email. Called inside the
     * transaction that makes a storefront order Paid, with the locked row,
     * at both places that happens (`OrderPaymentOutcomeService::applyPaid()`,
     * `CheckoutService`'s voucher full cover). The receipt row commits with
     * Paid or not at all, once per order; the job is queued after commit, and
     * a dispatch error is only logged, since the sweep
     * (`app:redispatch-order-payment-receipts`) re-queues the row.
     * `$afterFailure`: paid after the order failed or was compensated, so the
     * receipt shows the amount only (decision 4).
     */
    public function orderPaymentReceipt(Order $order, bool $afterFailure = false): void
    {
        $email = trim((string) $order->customer_email);

        if (! $this->inScope($order) || $email === '' || ! PlatformSettings::current()->payment_receipt_email_enabled) {
            return;
        }

        $inserted = OrderPaymentReceipt::query()->insertOrIgnore([
            'order_id' => $order->id,
            'email' => $email,
            'after_failure' => $afterFailure,
            'status' => OrderPaymentReceipt::STATUS_QUEUED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($inserted === 0) {
            return;
        }

        $receiptId = (int) OrderPaymentReceipt::query()->where('order_id', $order->id)->value('id');

        DB::afterCommit(function () use ($receiptId, $order) {
            try {
                SendOrderPaymentReceiptJob::dispatch($receiptId);
            } catch (\Throwable $e) {
                Log::error('Order payment receipt not queued; the sweep will retry', ['order_number' => $order->order_number, 'error' => $e->getMessage()]);
            }
        });
    }

    /**
     * ADR-116 decision 4: the order just became Delivered. A receipt goes to
     * each of receiptRecipients(); with none there is no row at all, since
     * not sending is the normal case.
     */
    public function orderDelivered(int $orderId): void
    {
        $order = Order::query()->with(['game:id,name', 'package:id,name'])->find($orderId);

        if ($order === null || ! $this->inScope($order)) {
            return;
        }

        foreach ($this->receiptRecipients($order) as $to) {
            $this->queueReceipt($order, $to);
        }
    }

    /**
     * Who gets an order's receipt and joki progress.
     * - A known checkout phone that said STOP: nobody, so a STOP can't be
     *   bypassed through another chat (2026-11-01 addendum decision 3).
     * - Otherwise the checkout phone if it receives receipts, plus every chat
     *   that asked about this order (its status-card rows) and hasn't said STOP
     *   (second 2026-11-26 addendum, decision 5: "Notify Me" keeps working for
     *   the person who pressed it).
     * One message per person: recipients are grouped by contact, so a phone
     * and the hidden chat tied to it count once, the phone first. A hidden
     * chat is told apart from the checkout phone only once the phone's own
     * chat is known (the lookup); until then it may be the same person, so
     * it is left out.
     *
     * @return list<WhatsAppRecipient>
     */
    private function receiptRecipients(Order $order): array
    {
        $checkout = $order->customer_phone_msisdn;
        $candidates = [];

        $checkoutReceives = false;
        if ($checkout !== null && WhatsappContact::knows($checkout, null)) {
            if (! WhatsappContact::receivesReceipts($checkout, null)) {
                return [];
            }
            $candidates[] = WhatsAppRecipient::phone($checkout);
            $checkoutReceives = true;
        }
        $checkoutChatUnknown = $checkoutReceives && WhatsappContact::matching($checkout, null)->value('chat_id') === null;

        $followers = CustomerNotification::query()
            ->where('order_id', $order->id)
            ->where('session', CustomerNotification::SESSION_CUSTOMER_SUPPORT)
            ->where('event', self::EVENT_STATUS_CARD)
            ->get(['phone', 'chat_id'])
            ->map(fn (CustomerNotification $row) => new WhatsAppRecipient($row->phone, $row->chat_id))
            ->filter(fn (WhatsAppRecipient $to) => $to->key() !== null && WhatsappContact::receivesReceipts($to->phone, $to->chatId))
            ->reject(fn (WhatsAppRecipient $to) => $checkoutChatUnknown && $to->phone === null);

        return collect([...$candidates, ...$followers])
            ->unique(fn (WhatsAppRecipient $to) => WhatsappContact::matching($to->phone, $to->chatId)->value('id') ?? $to->key())
            ->values()
            ->all();
    }

    /**
     * The checkout phone keeps the original per-order dedupe key; a follower's
     * key carries its address, so each recipient gets the message once.
     */
    private function recipientSuffix(Order $order, WhatsAppRecipient $to): string
    {
        return $to->phone !== null && $to->phone === $order->customer_phone_msisdn ? '' : ':to:'.$to->key();
    }

    /**
     * ADR-116 2026-09-30 addendum: any message carrying a valid order number
     * gets that order's status card back, whichever button sent it or even if
     * it was typed by hand. The card holds only what the public track-order
     * page shows, so it goes to whoever sent the number.
     *
     * Every message is answered, even when the card is unchanged (ADR-116
     * 2026-10-12 addendum). A retried webhook is already safe: the dedupe key
     * is the inbound message id.
     *
     * ponytail: no per-number cap. Ceiling: a scripted flood would queue
     * behind the one paced lane and delay voucher messages (Horizon's LongWait
     * does not see delayed jobs). Add a DB count or a next-send-slot guard if
     * that is ever observed.
     */
    public function orderStatusCard(Order $order, WhatsAppRecipient $to, string $inboundMessageId): void
    {
        if (! $this->inScope($order)) {
            return;
        }

        $this->queue(
            event: self::EVENT_STATUS_CARD,
            dedupeKey: self::EVENT_STATUS_CARD.':message:'.$inboundMessageId,
            to: $to,
            message: OrderStatusCard::render($order->loadMissing(['game:id,name', 'package:id,name']), $this->brand($order->affiliate_id)),
            orderId: $order->id,
            voucherId: null,
        );
    }

    /**
     * ADR-116 addendum: the message quoted an order number we don't have,
     * usually a typo. No brand (there's no order to take it from). Answered
     * every time, so a customer who corrects the typo always gets a reply.
     */
    public function orderNotFound(string $orderNumber, WhatsAppRecipient $to, string $inboundMessageId): void
    {
        $this->queue(
            event: self::EVENT_ORDER_NOT_FOUND,
            dedupeKey: self::EVENT_ORDER_NOT_FOUND.':message:'.$inboundMessageId,
            to: $to,
            message: "We couldn't find order {$orderNumber}. Please check the order number for typos.\n\n"
                ."You can find it on your order page right after payment, or in the payment receipt sent to your email.\n\n"
                .'Still stuck? Just reply here and our team will help.',
            orderId: null,
            voucherId: null,
        );
    }

    /**
     * ADR-141 decision 26: confirms "NIGHT MARKET ON". The customer wrote
     * first, so this is a reply, not a cold message.
     */
    public function nightMarketOptInReply(int $affiliateId, WhatsAppRecipient $to, string $inboundMessageId): void
    {
        $brand = $this->brand($affiliateId);

        $this->queue(
            event: self::EVENT_NIGHT_MARKET_OPT_IN,
            dedupeKey: self::EVENT_NIGHT_MARKET_OPT_IN.':message:'.$inboundMessageId,
            to: $to,
            message: "*{$brand['name']}*: You're on the list. We'll message you here when Night Market opens, Fridays at 8 pm.\n\n".self::STOP_FOOTER,
            orderId: null,
            voucherId: null,
        );
    }

    /**
     * ADR-141 decision 26: Friday 20:00, to a number that asked for it.
     * One per brand, recipient and week (the dedupe key); the outbox paces
     * them through the session's slots, never a burst.
     */
    public function nightMarketOpen(MessageSubscription $subscription, WhatsAppRecipient $to, string $week): void
    {
        $brand = $this->brand($subscription->affiliate_id);
        $address = PhoneNumber::international($to->phone) ?? $to->chatId;

        $this->queue(
            event: self::EVENT_NIGHT_MARKET_OPEN,
            dedupeKey: self::EVENT_NIGHT_MARKET_OPEN.":{$subscription->affiliate_id}:{$week}:{$address}",
            to: $to,
            message: "*{$brand['name']}* Night Market is open. Your four cards are ready until Sunday 11:59 pm: ".BrandIdentity::pageUrlAt($brand['origin'], Region::MY, BrandIdentity::NIGHT_MARKET)."\n\n".self::STOP_FOOTER,
            orderId: null,
            voucherId: null,
            subscriptionId: $subscription->id,
        );
    }

    /**
     * ADR-068 2026-11-29 addendum, decisions 1 and 19: confirms "MEMBER
     * REMIND ON". Says when the first reminder comes: an opt-in on the last
     * day is too late for this period (the H+1 email still goes).
     */
    public function membershipOptInReply(Membership $membership, WhatsAppRecipient $to, string $inboundMessageId): void
    {
        $brand = $this->brand($membership->affiliate_id);
        $tier = $membership->membershipPlan->name;
        $remindOn = $membership->expiresOn()->subDay();

        $when = app(MembershipReminderService::class)->whatsAppReachesThisPeriod($membership)
            ? "on {$remindOn->toFormattedDayDateString()}, the day before your {$tier} membership ends"
            : "the day before your {$tier} membership ends, from your next renewal on. This one ends on {$membership->expiresOn()->toFormattedDayDateString()}";

        $this->queue(
            event: self::EVENT_MEMBERSHIP_OPT_IN,
            dedupeKey: self::EVENT_MEMBERSHIP_OPT_IN.':message:'.$inboundMessageId,
            to: $to,
            message: "*{$brand['name']}*: Done. We'll remind you here {$when}.\n\n".self::STOP_FOOTER,
            orderId: null,
            voucherId: null,
        );
    }

    /**
     * ADR-068 2026-11-29 addendum, decisions 15–16 and 19: the one WhatsApp
     * renewal reminder of a period. One per membership and end date, to
     * whichever number holds the opt-in; re-checked at send time.
     */
    public function membershipFinal(MessageSubscription $subscription, Membership $membership): void
    {
        $to = $subscription->recipient();

        if ($to === null) {
            return;
        }

        $brand = $this->brand($membership->affiliate_id);
        $plan = $membership->membershipPlan;

        $this->queue(
            event: self::EVENT_MEMBERSHIP_FINAL,
            dedupeKey: $this->membershipFinalKey($membership),
            to: $to,
            message: "*{$brand['name']}*: Your {$plan->name} membership ends on {$membership->expiresOn()->toFormattedDayDateString()}. "
                .'Renew for '.Money::format($membership->planFee()).' to keep your member prices: '.BrandIdentity::pageUrlAt($brand['origin'], $membership->regionEnum(), BrandIdentity::MEMBERSHIP)."\n\n".self::STOP_FOOTER,
            orderId: null,
            voucherId: null,
            subscriptionId: $subscription->id,
        );
    }

    /**
     * ADR-068 2026-11-29 addendum, decision 5: an opt-in keyword that could
     * not be honoured (unknown store, feature off, wrong or stale code). At
     * most one reply per sender per Malaysia day, so a flood of bad opt-ins
     * cannot make the shared session send a flood back. Branded when the
     * store is known.
     */
    public function optInInvalid(?int $affiliateId, int $contactId, WhatsAppRecipient $to, string $where): void
    {
        $prefix = $affiliateId !== null ? '*'.$this->brand($affiliateId)['name'].'*: ' : '';

        $this->queue(
            event: self::EVENT_OPT_IN_INVALID,
            dedupeKey: self::EVENT_OPT_IN_INVALID.":{$contactId}:".now()->setTimezone(MalaysiaTime::TIMEZONE)->toDateString(),
            to: $to,
            message: "{$prefix}We couldn't turn this on. Please tap the WhatsApp button on {$where} again.",
            orderId: null,
            voucherId: null,
        );
    }

    /** ADR-116 addendum: confirms a START, which undoes an earlier STOP. */
    public function startReply(WhatsAppRecipient $to, string $inboundMessageId): void
    {
        $this->queue(
            event: self::EVENT_START_REPLY,
            dedupeKey: self::EVENT_START_REPLY.':message:'.$inboundMessageId,
            to: $to,
            message: "You're back on. We'll send your order receipts here again. Reply STOP anytime to stop them.",
            orderId: null,
            voucherId: null,
        );
    }

    /** ADR-116 decision 5: confirms a STOP. Voucher messages still come, since that is the customer's money. */
    public function stopReply(WhatsAppRecipient $to, string $inboundMessageId): void
    {
        $this->queue(
            event: self::EVENT_STOP_REPLY,
            dedupeKey: self::EVENT_STOP_REPLY.':message:'.$inboundMessageId,
            to: $to,
            message: "Done. You won't receive any more messages from us here: no order receipts, alerts or reminders. If an order ever needs a refund voucher, we'll still send you its code. Reply START to turn receipts back on.",
            orderId: null,
            voucherId: null,
        );
    }

    /** ADR-136: what the support assistant tells a customer who just wrote (a handover; Live's answers). */
    public function supportAssistantReply(WhatsAppRecipient $to, string $dedupeKey, string $message): ?CustomerNotification
    {
        return $this->queue(
            event: WhatsAppOutbox::EVENT_CS_REPLY,
            dedupeKey: WhatsAppOutbox::EVENT_CS_REPLY.':'.$dedupeKey,
            to: $to,
            message: $message,
            orderId: null,
            voucherId: null,
        );
    }

    /**
     * ADR-126 decision 10 and S23: a joki order's rank moved. Only for a
     * customer who opted in (as receipts). The first update goes at once;
     * after that at most one message per `progress_message_interval_minutes`
     * (panel, default 120). While one is waiting to go, a newer update adds
     * nothing: prepare() words it at send time with the latest rank.
     */
    public function jokiProgress(int $orderId): void
    {
        $order = Order::query()->find($orderId);

        if ($order === null || ! $order->isJoki() || ! $this->inScope($order)) {
            return;
        }

        $all = CustomerNotification::query()
            ->where('order_id', $order->id)
            ->where('event', self::EVENT_JOKI_PROGRESS)
            ->orderByDesc('id')
            ->get(['id', 'phone', 'chat_id', 'status', 'sent_at', 'created_at']);
        $interval = JokiSetting::current()->progress_message_interval_minutes;

        foreach ($this->receiptRecipients($order) as $to) {
            $earlier = $all->filter(fn (CustomerNotification $row) => ($row->chat_id ?? $row->phone) === $to->key());

            if ($earlier->contains('status', CustomerNotification::STATUS_QUEUED)) {
                continue;
            }

            $last = $earlier->first();

            $this->queue(
                event: self::EVENT_JOKI_PROGRESS,
                dedupeKey: self::EVENT_JOKI_PROGRESS.':order:'.$order->id.$this->recipientSuffix($order, $to).':n'.($earlier->count() + 1),
                to: $to,
                message: 'Joki progress update (worded when sent).',
                orderId: $order->id,
                voucherId: null,
                notBefore: $last === null ? null : ($last->sent_at ?? $last->created_at)->copy()->addMinutes($interval),
            );
        }
    }

    /**
     * The text a queued customer message goes out with. A joki progress
     * update is worded now, with the latest rank, or dropped (null) when
     * the order is no longer being played or the customer stopped updates.
     */
    public function prepare(CustomerNotification $notification): ?string
    {
        if ($notification->message_subscription_id !== null) {
            return $this->subscriptionStillWants($notification) ? $notification->message : null;
        }

        if ($notification->event !== self::EVENT_JOKI_PROGRESS) {
            return $notification->message;
        }

        $order = Order::query()->with('jokiOrder')->find($notification->order_id);
        $current = $order?->jokiOrder?->current_rank;

        if ($order === null || $order->delivery_status !== DeliveryStatus::Pending || $current === null
            || ! WhatsappContact::receivesReceipts($notification->phone, $notification->chat_id)) {
            return null;
        }

        $brand = $this->brand($order->affiliate_id);

        return implode("\n", [
            "*{$brand['name']}* · Order {$order->order_number}",
            '',
            "🎮 Joki progress: {$current['label']}",
            "🎯 Target: {$order->jokiOrder->to_rank['label']}",
            '',
            'Track it: '.BrandIdentity::orderStatusUrlAt($brand['origin'], $order->order_number),
            self::STOP_FOOTER,
        ]);
    }

    /**
     * ADR-068 2026-11-29 addendum, decision 17: a message sent because of an
     * opt-in goes only while that opt-in stands (a STOP or unsubscribe after
     * it was queued wins) and its feature is still on for the brand.
     */
    private function subscriptionStillWants(CustomerNotification $notification): bool
    {
        $subscription = MessageSubscription::query()->with('affiliate')->find($notification->message_subscription_id);

        if ($subscription === null || ! $subscription->isActive() || $subscription->affiliate === null) {
            return false;
        }

        return match ($subscription->purpose) {
            MessageSubscription::PURPOSE_NIGHT_MARKET => $subscription->affiliate->nightMarketEnabledEffective(),
            // Still the same period and still due: a renewal or the switch going off drops it.
            MessageSubscription::PURPOSE_MEMBERSHIP_REMINDER => $this->membershipStillDue($subscription, $notification),
            default => false,
        };
    }

    private function membershipStillDue(MessageSubscription $subscription, CustomerNotification $notification): bool
    {
        $membership = Membership::query()->with(['membershipPlan', 'affiliate'])->find($subscription->subject_id);

        return $membership !== null
            && $notification->dedupe_key === $this->membershipFinalKey($membership)
            && app(MembershipReminderService::class)->finalDueOnWhatsApp($membership);
    }

    /** One per membership and paid-through end: a renewal moves the end, so the next period gets its own. */
    private function membershipFinalKey(Membership $membership): string
    {
        return self::EVENT_MEMBERSHIP_FINAL.":{$membership->id}:{$membership->expires_at->getTimestamp()}";
    }

    /** The paid-through end a `membership_final` row was for, read back from its key (admin history). */
    public static function membershipFinalPeriodEnd(CustomerNotification $notification): ?CarbonImmutable
    {
        $timestamp = explode(':', (string) $notification->dedupe_key)[2] ?? null;

        return $notification->event === self::EVENT_MEMBERSHIP_FINAL && ctype_digit((string) $timestamp)
            ? CarbonImmutable::createFromTimestampUTC((int) $timestamp)
            : null;
    }

    /**
     * ADR-102 2026-12-01 addendum: an order delivered again after a
     * late-failure reopen gets a fresh receipt. Empty for every order never
     * reopened, so their key is unchanged.
     */
    private function reopenSuffix(Order $order): string
    {
        $reopens = OrderResendAttempt::query()
            ->where('order_id', $order->id)
            ->where('attempt_type', LateFailureReopenService::ATTEMPT_TYPE)
            ->count();

        return $reopens === 0 ? '' : ":reopen:{$reopens}";
    }

    /**
     * Second 2026-11-26 addendum, decision 4: the first receipt to a checkout
     * number opted in because someone asked about its order says why, once.
     */
    private function queueReceipt(Order $order, WhatsAppRecipient $to): void
    {
        $brand = $this->brand($order->affiliate_id);
        // ADR-055 2026-12-08 addendum: one promo line in the receipt only,
        // never in OrderStatusCard::render(), which also answers a
        // customer's own question about their order.
        $promo = PlatformSettings::current()->buyer_promo_whatsapp_enabled
            ? app(BuyerPromo::class)->receiptLine($order, $brand['origin'])
            : null;
        $card = OrderStatusCard::render($order, $brand).($promo === null ? '' : "\n\n*{$promo['title']}*\n{$promo['text']}\n{$promo['url']}");

        DB::transaction(function () use ($order, $to, $card) {
            $unexplained = $to->phone === null ? null : WhatsappContact::query()
                ->with('askedOrder:id,order_number')
                ->where('phone', $to->phone)
                ->where('opt_in_source', WhatsappContact::SOURCE_ASKED_ORDER)
                ->whereNull('explained_at')
                ->lockForUpdate()
                ->first();

            $footer = match (true) {
                $unexplained === null => self::STOP_FOOTER,
                $unexplained->askedOrder !== null => "You're getting this receipt because order {$unexplained->askedOrder->order_number} was sent to our support chat. ".self::STOP_FOOTER,
                default => "You're getting this receipt because an order placed with this number was sent to our support chat. ".self::STOP_FOOTER,
            };

            $this->queue(
                event: self::EVENT_DELIVERED_RECEIPT,
                dedupeKey: self::EVENT_DELIVERED_RECEIPT.':order:'.$order->id.$this->recipientSuffix($order, $to).$this->reopenSuffix($order),
                to: $to,
                message: $card."\n\n".$footer,
                orderId: $order->id,
                voucherId: null,
            );

            $unexplained?->update(['explained_at' => now()]);
        });
    }

    /** A new voucher: from a failed order (Path B) or standalone with a phone (Path A). */
    public function voucherIssued(Voucher $voucher): void
    {
        $order = $voucher->order_id !== null ? Order::query()->find($voucher->order_id) : null;

        if ($order !== null && ! $this->inScope($order)) {
            return;
        }

        $this->queue(
            event: self::EVENT_VOUCHER_ISSUED,
            dedupeKey: self::EVENT_VOUCHER_ISSUED.':voucher:'.$voucher->id,
            to: WhatsAppRecipient::phone($voucher->customer_phone_msisdn ?? $order?->customer_phone_msisdn),
            message: $this->voucherIssuedMessage($voucher, $order),
            orderId: $order?->id,
            voucherId: $voucher->id,
        );
    }

    /** A full-voucher-cover order failed: the voucher it paid with got its balance back (ADR-024 restore-only). */
    public function voucherRestored(Order $order): void
    {
        $redemption = $this->restoredRedemption($order);

        if ($redemption === null || ! $this->inScope($order)) {
            return;
        }

        $voucher = $redemption->voucher;
        $brand = $this->brand($order->affiliate_id);

        $this->queue(
            event: self::EVENT_VOUCHER_RESTORED,
            dedupeKey: self::EVENT_VOUCHER_RESTORED.':order:'.$order->id,
            to: WhatsAppRecipient::phone($order->customer_phone_msisdn),
            message: "*{$brand['name']}*: Hi {$this->firstName($order->customer_name)}, "
                .($order->delivery_status === DeliveryStatus::PartiallyDelivered ? 'part of your order' : 'your order')
                ." {$order->order_number} couldn't be completed, "
                .'so '.Money::format($redemption->restoredCharge())." has been returned to your voucher *{$voucher->code}*.\n\n"
                .'You can use it again at checkout on '.BrandIdentity::of($order->affiliate_id)->storeAddress($voucher->regionEnum()).'.',
            orderId: $order->id,
            voucherId: $voucher->id,
        );
    }

    private function voucherIssuedMessage(Voucher $voucher, ?Order $order): string
    {
        $brand = $this->brand($voucher->affiliate_id);

        $opening = match (true) {
            $order === null => 'Hi there, you have received store credit.',
            // ADR-094 decision 39 — never says why (combo stays opaque).
            $order->delivery_status === DeliveryStatus::PartiallyDelivered => "Hi {$this->firstName($order->customer_name)}, sorry, part of your order {$order->order_number} couldn't be completed. We've issued you store credit for that part.",
            default => "Hi {$this->firstName($order->customer_name)}, sorry, we couldn't complete your order {$order->order_number}. We've issued you store credit instead.",
        };

        $lines = [
            "*{$brand['name']}*: {$opening}",
            '',
            "Voucher: *{$voucher->code}*",
            // ADR-154 2026-12-15 PR 5 addendum: in the voucher's own currency.
            'Value: '.Money::format($voucher->faceValue()),
        ];

        if ($voucher->expires_at !== null) {
            $lines[] = 'Valid until: '.$voucher->expires_at->timezone(MalaysiaTime::TIMEZONE)->format('j M Y');
        }

        $lines[] = '';
        $lines[] = 'Use it at checkout on '.BrandIdentity::of($voucher->affiliate_id)->storeAddress($voucher->regionEnum()).' with the same email or phone number'
            .($order !== null ? ' you ordered with.' : ' this voucher was issued to.');

        // ADR-024 decision 7: a partly-voucher-paid order that fails gets a new
        // voucher for the cash part AND its original voucher restored.
        $restored = $order !== null ? $this->restoredRedemption($order) : null;
        if ($restored !== null) {
            $lines[] = '';
            $lines[] = 'The '.Money::format($restored->restoredCharge())." you paid with voucher {$restored->voucher->code} has also been returned to that voucher.";
        }

        return implode("\n", $lines);
    }

    /** `$to->phone` is a number as read (an MSISDN); checked once more here. A chat id is used only when there is no phone. */
    private function queue(string $event, string $dedupeKey, WhatsAppRecipient $to, string $message, ?int $orderId, ?int $voucherId, ?DateTimeInterface $notBefore = null, ?int $subscriptionId = null): ?CustomerNotification
    {
        $phone = PhoneNumber::international($to->phone);
        $chatId = $phone === null ? $to->chatId : null;

        return $this->outbox->enqueue(
            session: CustomerNotification::SESSION_CUSTOMER_SUPPORT,
            event: $event,
            dedupeKey: $dedupeKey,
            message: $message,
            phone: $phone,
            chatId: $chatId,
            orderId: $orderId,
            voucherId: $voucherId,
            notBefore: $notBefore,
            subscriptionId: $subscriptionId,
            skipReason: match (true) {
                ! PlatformSettings::current()->whatsapp_notifications_enabled => 'WhatsApp notifications are switched off',
                config('services.openwa.cs_session_id') === null => 'Customer-support WhatsApp session is not configured',
                $phone === null && $chatId === null => 'No usable phone number',
                default => null,
            },
        );
    }

    /** Storefront orders only: never a reseller-wallet or `is_test` order. */
    public function inScope(Order $order): bool
    {
        return $order->wallet_reseller_id === null && ! $order->is_test;
    }

    private function restoredRedemption(Order $order): ?VoucherRedemption
    {
        return VoucherRedemption::query()
            ->with('voucher')
            ->where('order_id', $order->id)
            ->where('status', 'restored')
            ->first();
    }

    /** @return array{name: string, host: string, origin: string} */
    private function brand(int $affiliateId): array
    {
        $brand = BrandIdentity::of($affiliateId);

        return ['name' => $brand->name, 'host' => $brand->host(), 'origin' => $brand->origin];
    }

    private function firstName(?string $name): string
    {
        $first = trim(explode(' ', trim((string) $name))[0]);

        return $first !== '' ? $first : 'there';
    }
}
