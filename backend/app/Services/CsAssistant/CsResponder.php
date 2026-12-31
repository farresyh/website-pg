<?php

namespace App\Services\CsAssistant;

use App\Jobs\DraftCsReplyJob;
use App\Models\CsAssistantSettings;
use App\Models\CsBotDraft;
use App\Models\CsHandover;
use App\Models\CsIgnoredChat;
use App\Models\CsMessage;
use App\Models\CustomerNotification;
use App\Services\CsAssistant\Handover\CsHandovers;
use App\Services\Llm\ChatModels;
use App\Services\Notification\CustomerNotificationService;
use App\Services\Notification\WhatsAppRecipient;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * ADR-136 decisions 11, 18 and 22, and the 2026-12-26 addendum: the one
 * pipeline from a customer's burst to what the assistant does about it. A
 * delayed job per customer message exits when a newer one arrived, so the
 * last message of a burst answers for the whole burst. The decision is kept
 * as one draft row; Live then sends it or hands the chat over, Shadow stops
 * there.
 */
final class CsResponder
{
    /** Decision 25: another bot answering ours must not go on for ever. */
    public const REPLIES_PER_HOUR = 10;

    /** Older than this when its turn comes (a stopped queue), a question gets staff, never a late answer. */
    private const TOO_LATE_MINUTES = 10;

    public function __construct(
        private readonly CsAnswerer $answerer,
        private readonly CsSpend $spend,
        private readonly ChatModels $models,
        private readonly CsHandovers $handovers,
        private readonly CustomerNotificationService $customers,
        private readonly CsAlerts $alerts,
    ) {}

    /**
     * The module's one entry point from the webhook (decision 33).
     *
     * @param  bool  $answered  the inbound service already answered this whole message
     */
    public function onCustomerMessage(CsMessage $message, WhatsAppRecipient $customer, ?string $name, bool $answered): void
    {
        $settings = CsAssistantSettings::current();
        if ($settings->mode === CsAssistantSettings::MODE_OFF || $message->sender !== CsMessage::SENDER_CUSTOMER) {
            return;
        }

        DraftCsReplyJob::dispatch($message->id, $customer, $name, $answered)->delay(now()->addSeconds($settings->burst_wait_seconds));
    }

    public function respond(int $lastMessageId, WhatsAppRecipient $customer, ?string $name = null, bool $answered = false): ?CsBotDraft
    {
        $settings = CsAssistantSettings::current();
        $last = CsMessage::query()->find($lastMessageId);

        if ($settings->mode === CsAssistantSettings::MODE_OFF || $last === null || $last->sender !== CsMessage::SENDER_CUSTOMER
            || CsBotDraft::query()->where('last_message_id', $last->id)->exists()
            || CsIgnoredChat::query()->where('chat_hash', $last->chat_hash)->exists()
            || ! CsChatRule::isOurs($last)) {
            return null;
        }

        $chat = CsConversation::chat($last->chat_hash);
        if (CsConversation::isOutreach($chat)) {
            return null;
        }

        // The burst is the question of the turn this message ends (it is the chat's last, so nothing answered it yet).
        $answers = CsBotDraft::query()->where('chat_hash', $last->chat_hash)->answered()->get();
        // A question staff took and gave back is theirs, not part of the next one (2026-12-27 addendum).
        $settled = CsBotDraft::query()->where('chat_hash', $last->chat_hash)->givenBack()->pluck('last_message_id');
        $turn = CsConversation::turnEndingWith($chat, $last->id, $answers->pluck('last_message_id')->concat($settled)->all());
        $burst = collect($turn['question'] ?? [])->reject(fn (CsMessage $m) => $answered && $m->id === $last->id)->values();
        if ($burst->isEmpty()) {
            return null;
        }

        $recent = CsChatContext::recent($chat, $answers, $burst->first(), CsHandover::query()->where('chat_hash', $last->chat_hash)->whereNotNull('returned_at')->pluck('returned_at'));
        // "Dah sejam ni" is about the order named a moment ago.
        $orderNumbers = $burst->flatMap(fn (CsMessage $m) => $m->order_numbers ?? [])->unique()->values()->all() ?: $recent['order_numbers'];
        // Named none: their own open order, if they have one (2026-12-27 third addendum).
        $found = $orderNumbers === [] ? CsChatContext::openOrderOf($customer) : null;
        $orderNumbers = $found === null ? $orderNumbers : [$found];
        $burstData = [
            'first_message_id' => $burst->first()->id,
            'question' => $burst->map(fn (CsMessage $m) => filled($m->body) ? $m->body : "[{$m->type}]")->implode("\n"),
            'order_numbers' => $orderNumbers ?: null,
            'affiliate_id' => CsChatContext::brand($orderNumbers, $chat, $burst->first()),
            'asked_at' => $burst->first()->sent_at,
        ];

        $decision = match (true) {
            // Only what WhatsApp sent late, or a queue that stood still; the burst wait itself is not lateness.
            $settings->live() && $last->sent_at->lt(now()->subMinutes(self::TOO_LATE_MINUTES)->subSeconds($settings->burst_wait_seconds)) => self::handover('model_error'),
            $answers->where('created_at', '>=', now()->subHour())->count() >= self::REPLIES_PER_HOUR => self::handover('reply_cap'),
            default => $this->decide($settings, CsBurst::of($burst), $burstData, $recent, CsChatContext::isForeign($orderNumbers, $customer->phone), $found !== null),
        };

        if ($decision === null) {
            return null;
        }

        if ($settings->live() && $decision['action'] === 'reply' && ! $settings->answers($decision['category'])) {
            $decision = ['action' => 'handover', 'handover_reason' => 'category_off'] + $decision;
        }

        $draft = $this->keep($settings->live(), $last, $customer, $name, $decision + $burstData);
        if ($draft?->model !== null) {
            $this->alerts->answered($draft);
        }

        return $draft;
    }

    /** The job died before it could decide: the customer still reaches a person. */
    public function handOverUnanswered(int $lastMessageId, WhatsAppRecipient $customer, ?string $name): void
    {
        $last = CsMessage::query()->find($lastMessageId);
        if ($last === null || ! CsAssistantSettings::current()->live() || ! CsChatRule::isOurs($last)
            || CsBotDraft::query()->where('last_message_id', $last->id)->exists()) {
            return;
        }

        $this->keep(true, $last, $customer, $name, self::handover('model_error') + [
            'first_message_id' => $last->id,
            'question' => $last->body ?? "[{$last->type}]",
            'order_numbers' => $last->order_numbers,
            'asked_at' => $last->sent_at,
        ]);
    }

    /**
     * Decision 6: an answer that never reached WhatsApp within its lifetime
     * goes to staff. Read by the five-minute follow-up.
     */
    public function handOverUndelivered(): int
    {
        return CsBotDraft::query()
            ->whereNull('cs_handover_id')
            ->where('created_at', '>=', now()->subDay())
            ->whereHas('notification', fn ($q) => $q->whereIn('status', [CustomerNotification::STATUS_FAILED, CustomerNotification::STATUS_EXPIRED]))
            ->with('notification')
            ->get()
            ->filter(function (CsBotDraft $draft) {
                $last = CsMessage::query()->find($draft->last_message_id);
                if ($last === null || ! CsChatRule::isOurs($last)) {
                    return false;
                }

                $handover = $this->open($draft, new WhatsAppRecipient($draft->notification->phone, $draft->notification->chat_id), null, 'not_sent');
                $draft->update(['cs_handover_id' => $handover?->id]);

                return $handover !== null;
            })
            ->count();
    }

    /**
     * Code decides what it can (decisions 6, 11, 12 and 21); the model answers the rest.
     *
     * @param  array<string, mixed>  $burst
     * @param  array{lines: list<string>, order_numbers: list<string>, answered: bool}  $recent
     * @param  bool  $found  the order was looked up; the customer named none
     * @return array<string, mixed>|null null: nothing to answer
     */
    private function decide(CsAssistantSettings $settings, CsBurst $kind, array $burst, array $recent, bool $foreign, bool $found): ?array
    {
        $facts = CsChatContext::orderFacts($burst['order_numbers'] ?? []);
        $lookup = match (true) {
            $found => CsOrderLookup::FoundForThem,
            $facts === null && $burst['order_numbers'] !== null => CsOrderLookup::NoMatch,
            default => CsOrderLookup::Named,
        };
        $forced = match (true) {
            $facts !== null => CsOrderSituation::of($facts)->forcedHandover,
            // The "not found" reply asked them to check it; when we had asked for the number, a person looks.
            $lookup === CsOrderLookup::NoMatch && $recent['answered'] => CsOrderSituation::NOT_FOUND,
            default => null,
        };

        return match (true) {
            $kind === CsBurst::Nothing => null,
            // The status card answered it, unless we had just asked for it, or the order needs a person.
            $kind === CsBurst::OrderNumber && $forced !== null => self::handover($forced),
            $kind === CsBurst::OrderNumber && ! $recent['answered'] => null,
            $foreign => self::handover('foreign'),
            $kind === CsBurst::Voice => self::handover('unreadable'),
            // Asked for the number once; a picture after that, or about a known order, is for staff to look at.
            $kind === CsBurst::Picture => $burst['order_numbers'] !== null || $recent['answered']
                ? self::handover('unreadable')
                : ['action' => 'reply', 'reply' => $settings->picture_text, 'category' => null],
            default => $this->ask($settings, $burst, $facts, $recent['lines'], $lookup),
        };
    }

    /**
     * @param  array<string, mixed>  $burst
     * @param  array<string, mixed>|null  $facts
     * @param  list<string>  $recent
     * @return array<string, mixed>|null
     */
    private function ask(CsAssistantSettings $settings, array $burst, ?array $facts, array $recent, CsOrderLookup $lookup): ?array
    {
        $model = $settings->answer_model;
        // Decision 14: in Live the customer still reaches a person, without any AI.
        if (! $this->models->has($model) || ! $this->models->configured([$model])) {
            return $settings->live() ? self::handover('model_error') + ['model' => $model, 'error' => "No key is set on the server for {$model}."] : null;
        }
        if (! $this->spend->allow()) {
            return $settings->live() ? self::handover('model_error') : null;
        }

        $result = $this->answerer->draft($model, explode("\n", $burst['question']), $burst['affiliate_id'], $facts, $recent, $lookup);

        return [
            'model' => $model,
            'action' => $result['action'],
            'reply' => $result['reply'],
            'handover_reason' => $result['handover_reason'],
            'category' => $result['category'],
            'entry_ids' => $result['entry_ids'] ?: null,
            'violations' => $result['violations'] ?: null,
            'error' => $result['error'],
            'input_tokens' => $result['input_tokens'],
            'output_tokens' => $result['output_tokens'],
            'cost_usd_micros' => $this->models->costMicros($model, $result['input_tokens'], $result['output_tokens']),
        ];
    }

    /** @return array<string, mixed> */
    private static function handover(string $reason): array
    {
        return ['action' => 'handover', 'handover_reason' => $reason, 'reply' => null, 'category' => null];
    }

    /**
     * Keeps the decision and, in Live, acts on it, together: the draft's
     * unique `last_message_id` is what stops a second worker from answering
     * the same burst.
     *
     * @param  array<string, mixed>  $data
     */
    private function keep(bool $live, CsMessage $last, WhatsAppRecipient $customer, ?string $name, array $data): ?CsBotDraft
    {
        try {
            return DB::transaction(function () use ($live, $last, $customer, $name, $data) {
                $draft = CsBotDraft::query()->create($data + ['chat_hash' => $last->chat_hash, 'last_message_id' => $last->id]);

                // The model took a few seconds: staff or the customer may have written meanwhile.
                if (! $live || ! CsChatRule::isOurs($last)) {
                    return $draft;
                }

                $draft->update($draft->action === 'handover'
                    ? ['cs_handover_id' => $this->open($draft, $customer, $name, $draft->handover_reason)?->id]
                    : ['customer_notification_id' => $this->customers->supportAssistantReply($customer, "draft:{$draft->id}", $draft->reply)?->id]);

                return $draft;
            });
        } catch (UniqueConstraintViolationException) {
            return null; // another worker has this burst
        }
    }

    private function open(CsBotDraft $draft, WhatsAppRecipient $customer, ?string $name, string $reason): ?CsHandover
    {
        $orders = $draft->order_numbers ?? [];

        return $this->handovers->open(
            chatHash: $draft->chat_hash,
            customer: $customer,
            reason: $reason,
            messages: explode("\n", $draft->question),
            customerName: $name,
            orderNumber: end($orders) ?: null,
            affiliateId: $draft->affiliate_id,
            malaysian: ! CsChatContext::isForeign($orders, $customer->phone),
        );
    }
}
