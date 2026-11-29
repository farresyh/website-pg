<?php

namespace App\Services\Notification;

use App\Jobs\ResolveCheckoutContactJob;
use App\Models\MessageSubscription;
use App\Models\Order;
use App\Models\PlatformSettings;
use App\Models\WhatsappContact;
use App\Services\Membership\MembershipWhatsAppReminders;
use App\Services\NightMarket\NightMarketAlerts;
use App\Services\OpenWa\OpenWaClient;
use App\Support\PhoneNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ADR-116 decision 5 and its 2026-09-30 and 2026-11-01 addenda: a direct
 * message to the customer-support number.
 * - `STOP` opts the sender out of receipts; `START` opts it back in.
 * - Any message carrying an order number (`PG-…`), whichever button
 *   prefilled it or typed by hand, opts the sender in and gets that order's
 *   status card back, or a "not found" reply for a mistyped number. That
 *   status card row also makes the chat a follower of the order
 *   (CustomerNotificationService::receiptRecipients()).
 * - An order-number message never undoes a STOP; only START does. Otherwise
 *   a customer who said STOP and later chats with support would get receipts
 *   they turned off.
 *
 * The sender is its phone when WhatsApp gives one, else its privacy-id chat
 * (`…@lid`): a hidden number is answered in its own chat, never ignored.
 *
 * The order's checkout number is then resolved through one OpenWA lookup
 * (ResolveCheckoutContactJob): a hidden chat proven to be it is tied to it
 * (2026-11-03 addendum); otherwise the checkout number itself is opted in as
 * `asked_order`, if WhatsApp knows it and the platform switch is on (second
 * 2026-11-26 addendum). A contact's own message makes an `asked_order` row an
 * ordinary opt-in. Anything else is a normal support chat and is left alone.
 */
final class CustomerWhatsAppInboundService
{
    /** @var list<WhatsAppOptIn> */
    private readonly array $optIns;

    public function __construct(
        private readonly CustomerNotificationService $notifications,
        NightMarketAlerts $nightMarketAlerts,
        MembershipWhatsAppReminders $membershipReminders,
    ) {
        $this->optIns = [$nightMarketAlerts, $membershipReminders];
    }

    /** @param  array<string, mixed>  $data  OpenWA `message.received` data */
    public function handle(array $data): void
    {
        if (($data['fromMe'] ?? false) === true || ! $this->isDirectMessage($data)) {
            return;
        }

        $text = trim((string) ($data['body'] ?? $data['text'] ?? ''));
        $messageId = (string) ($data['id'] ?? $data['messageId'] ?? '');
        $phone = $this->senderPhone($data);
        $lidChat = $this->senderLidChat($data);

        if ($messageId === '' || $text === '') {
            return;
        }

        if ($phone === null && $lidChat === null) {
            Log::warning('Customer WhatsApp: inbound message with no phone and no privacy-id chat, ignored', ['from' => $data['from'] ?? null]);

            return;
        }

        $to = $phone !== null ? WhatsAppRecipient::phone($phone) : new WhatsAppRecipient(null, $lidChat);

        // Second 2026-11-26 addendum, decision 2: a checkout number opted in
        // because someone asked about its order has now written itself.
        WhatsappContact::matching($phone, $lidChat)
            ->where('opt_in_source', WhatsappContact::SOURCE_ASKED_ORDER)
            ->update(['opt_in_source' => WhatsappContact::SOURCE_MESSAGE]);

        if (strcasecmp($text, 'STOP') === 0 || strcasecmp($text, 'START') === 0) {
            $stop = strcasecmp($text, 'STOP') === 0;
            $this->rememberSender($phone, $lidChat);
            WhatsappContact::matching($phone, $lidChat)->update(['opted_out_at' => $stop ? now() : null]);
            // One STOP ends every purpose; START brings back receipts only (ADR-068 2026-11-29 addendum, decision 4).
            if ($stop) {
                MessageSubscription::stopWhatsApp($phone, $lidChat);
            }
            $stop ? $this->notifications->stopReply($to, $messageId) : $this->notifications->startReply($to, $messageId);

            return;
        }

        // Opt-in keywords come before the order-number match: a store host may
        // contain "pg-" (ADR-068 2026-11-29 addendum, decision 14). The sender
        // is remembered first, which opts a new sender in for receipts too;
        // it never undoes a STOP (decision 2).
        foreach ($this->optIns as $optIn) {
            if ($optIn->matches($text)) {
                $optIn->handleWhatsApp($text, $this->rememberSender($phone, $lidChat), $to, $messageId);

                return;
            }
        }

        if (preg_match('/\bPG-[A-Z0-9]{6,}\b/i', $text, $match) !== 1) {
            return;
        }

        $this->rememberSender($phone, $lidChat);

        // Usually a typo. Order numbers are random per purchase, so saying "not
        // found" gives away nothing guessable (founder's call, ADR-116 addendum).
        $orderNumber = strtoupper($match[0]);
        $order = Order::query()->where('order_number', $orderNumber)->first();
        if ($order === null) {
            $this->notifications->orderNotFound($orderNumber, $to, $messageId);

            return;
        }

        $this->notifications->orderStatusCard($order, $to, $messageId);
        $this->queueCheckoutResolution($order, $phone, $lidChat);
    }

    /**
     * Called by ResolveCheckoutContactJob. The checkout phone is the truth:
     * one OpenWA lookup gives its `@lid`. Throws when OpenWA does not answer
     * (the job retries).
     * - No `@lid` (unknown to WhatsApp): nothing changes (second 2026-11-26
     *   addendum, decision 9).
     * - The sender's own hidden chat: tied to the phone (2026-11-03 addendum).
     * - Anyone else: the checkout number is opted in as `asked_order`, with its
     *   chat, unless the platform switch is off (decisions 1, 2 and 6).
     */
    public function resolveCheckout(int $orderId, ?string $senderChat): void
    {
        $order = Order::query()->find($orderId);
        $checkout = $order !== null && $this->notifications->inScope($order) ? PhoneNumber::normalize($order->customer_phone) : null;

        if ($checkout === null) {
            return;
        }

        $lid = OpenWaClient::customerSupport()->lidForPhone($checkout);

        if ($lid === null) {
            return;
        }

        if ($senderChat !== null && $lid === $senderChat) {
            $this->tie($checkout, $lid, WhatsappContact::SOURCE_LID_MATCH, null);

            return;
        }

        if (PlatformSettings::current()->opt_in_checkout_on_order_message) {
            $this->tie($checkout, $lid, WhatsappContact::SOURCE_ASKED_ORDER, $order->id);
        }
    }

    /**
     * Queues the one lookup only when it can change something. A visible
     * sender that is the checkout number is already its row; otherwise the
     * lookup is only for the opt-in, so it waits for the switch and skips a
     * checkout number we already know. A hidden sender may prove to be the
     * checkout number, unless the checkout number's chat is already known.
     */
    private function queueCheckoutResolution(Order $order, ?string $phone, ?string $lidChat): void
    {
        $checkout = $this->notifications->inScope($order) ? PhoneNumber::normalize($order->customer_phone) : null;

        if ($checkout === null || $checkout === $phone) {
            return;
        }

        $known = WhatsappContact::matching($checkout, null)->first();

        if ($phone !== null && ($known !== null || ! PlatformSettings::current()->opt_in_checkout_on_order_message)) {
            return;
        }

        if ($phone === null && $known?->chat_id !== null) {
            return;
        }

        ResolveCheckoutContactJob::dispatch($order->id, $phone === null ? $lidChat : null);
    }

    /**
     * One row holds the phone and its chat. The phone's row is kept; any
     * other row for this phone or chat is folded into it and deleted first
     * (both columns are unique). STOP on any wins; the earlier opt-in is
     * kept; a phone tied to an older chat takes this one (2026-11-03
     * decisions 2–4). The source is a writer's when any row (or this tie)
     * comes from one; `asked_order` only when none does (second 2026-11-26
     * addendum, decision 2).
     */
    private function tie(string $phone, string $lidChat, string $source, ?int $askedOrderId): void
    {
        DB::transaction(function () use ($phone, $lidChat, $source, $askedOrderId) {
            $rows = WhatsappContact::matching($phone, $lidChat)->lockForUpdate()->get();

            if ($rows->isEmpty()) {
                WhatsappContact::query()->create([
                    'phone' => $phone,
                    'chat_id' => $lidChat,
                    'opted_in_at' => now(),
                    'opt_in_source' => $source,
                    'opt_in_order_id' => $source === WhatsappContact::SOURCE_ASKED_ORDER ? $askedOrderId : null,
                ]);

                return;
            }

            $keep = $rows->firstWhere('phone', $phone) ?? $rows->first();
            $others = $rows->reject(fn (WhatsappContact $row) => $row->is($keep));
            $writer = $rows->pluck('opt_in_source')->first(fn (string $s) => $s !== WhatsappContact::SOURCE_ASKED_ORDER)
                ?? ($source !== WhatsappContact::SOURCE_ASKED_ORDER ? $source : null);

            $keep->opted_out_at ??= $others->pluck('opted_out_at')->filter()->min();
            $keep->opted_in_at = $rows->pluck('opted_in_at')->min();
            $keep->opt_in_source = $writer ?? WhatsappContact::SOURCE_ASKED_ORDER;
            $keep->opt_in_order_id = $writer !== null ? null : ($rows->pluck('opt_in_order_id')->filter()->first() ?? $askedOrderId);
            MessageSubscription::moveToContact($others->modelKeys(), $keep->id);
            $others->each->delete();

            $keep->phone = $phone;
            $keep->chat_id = $lidChat;
            $keep->save();
        });

        Log::info('Customer WhatsApp: checkout phone resolved', ['chat_id' => $lidChat, 'source' => $source]);
    }

    /**
     * One row per sender. When a message carries both a phone and a privacy
     * id, both are stored on the one row that matches. Two rows that already
     * exist (the same person seen first one way, then the other) are left
     * apart: WhatsappContact reads STOP on either as STOP. Returns the row an
     * opt-in attaches to.
     */
    private function rememberSender(?string $phone, ?string $lidChat): WhatsappContact
    {
        $rows = WhatsappContact::matching($phone, $lidChat)->get();

        if ($rows->isEmpty()) {
            try {
                return WhatsappContact::query()->create(['phone' => $phone, 'chat_id' => $lidChat, 'opted_in_at' => now(), 'opt_in_source' => WhatsappContact::SOURCE_MESSAGE]);
            } catch (UniqueConstraintViolationException) {
                // A concurrent webhook for the same sender created it first.
                return WhatsappContact::matching($phone, $lidChat)->firstOrFail();
            }
        }

        if ($rows->count() === 1) {
            $row = $rows->first();
            $row->phone ??= $phone;
            $row->chat_id ??= $lidChat;
            $row->save();

            return $row;
        }

        // ponytail: two rows apart (seen by phone, then by chat) stay apart; the
        // phone's row is the one a subscription points at. Ceiling: a later STOP
        // that carries only the chat misses it. Merge such rows if that is seen.
        return $rows->firstWhere('phone', $phone) ?? $rows->first();
    }

    /** @param  array<string, mixed>  $data */
    private function isDirectMessage(array $data): bool
    {
        if (isset($data['kind']) && is_string($data['kind'])) {
            return $data['kind'] === 'individual';
        }

        return ! (bool) ($data['isGroup'] ?? false);
    }

    /**
     * OpenWA gives `from` as `<digits>@c.us`. For a WhatsApp privacy id (`@lid`)
     * it adds a best-effort `senderPhone` instead, often null for a stranger.
     *
     * @param  array<string, mixed>  $data
     */
    private function senderPhone(array $data): ?string
    {
        $candidate = $data['senderPhone'] ?? null;
        $from = (string) ($data['from'] ?? $data['chatId'] ?? '');

        if (! is_string($candidate) && str_ends_with($from, '@c.us')) {
            $candidate = substr($from, 0, -5);
        }

        return PhoneNumber::normalize(is_string($candidate) ? $candidate : null);
    }

    /** @param  array<string, mixed>  $data */
    private function senderLidChat(array $data): ?string
    {
        $from = (string) ($data['from'] ?? $data['chatId'] ?? '');

        return preg_match('/^\d+@lid$/', $from) === 1 ? $from : null;
    }
}
