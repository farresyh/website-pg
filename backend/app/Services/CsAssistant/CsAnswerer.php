<?php

namespace App\Services\CsAssistant;

use App\Models\CsKnowledgeEntry;
use App\Services\CsAssistant\Handover\CsStaffHours;
use App\Services\Llm\ChatModelException;
use App\Services\Llm\ChatModels;
use App\Services\Llm\ChatRequest;
use App\Support\BrandIdentity;

/**
 * ADR-136 decisions 3–7, 13, 14, 17, 21 and 25: drafts the assistant's answer
 * to one customer burst. Laravel decides what only code may decide (who the
 * brand is, what the order's state means, whether the reply leaks anything);
 * the model only writes from approved knowledge, or hands over. Nothing is
 * sent from here: CsResponder acts on the answer, the model test only reads it.
 */
final class CsAnswerer
{
    private const MAX_CALLS = 4;

    /** Topics where a looked-up order that needs a person decides the answer (2026-12-27 third addendum). */
    private const ORDER_TOPICS = ['order_status', 'order_failed', 'payment'];

    public const HANDOVER_REASONS = ['order_failed', 'not_received', 'late', CsOrderSituation::PAYMENT_CLAIMED, CsOrderSituation::NOT_FOUND, 'no_knowledge', 'wants_human', 'other', 'guard', 'model_error'];

    /** Why code, not the model, hands a chat over (2026-12-26 addendum). */
    public const CODE_HANDOVER_REASONS = ['foreign', 'unreadable', 'reply_cap', 'category_off', 'not_sent'];

    public function __construct(
        private readonly ChatModels $models,
        private readonly CsGameInfo $gameInfo,
        private readonly CsTextCheck $check,
        private readonly CsKnowledgeBook $knowledge,
    ) {}

    /**
     * @param  list<string>  $messages  the customer's burst, oldest first (masked here)
     * @param  ?int  $affiliateId  the chat's brand (CsChatContext::brand); null when it is unknown (2026-11-30 addendum, 3)
     * @param  array<string, mixed>|null  $orderFacts  looked up by Laravel, never by the model
     * @param  list<string>  $recent  the chat's last two hours before this burst (CsChatContext::recent)
     * @param  CsOrderLookup  $lookup  an order the customer did not name may not be what they ask about
     * @return array{action: string, reply: ?string, handover_reason: ?string, category: ?string, entry_ids: list<int>, violations: list<string>, input_tokens: int, output_tokens: int, calls: int, error: ?string}
     */
    public function draft(string $modelId, array $messages, ?int $affiliateId, ?array $orderFacts = null, array $recent = [], CsOrderLookup $lookup = CsOrderLookup::Named): array
    {
        $brand = $affiliateId === null ? null : BrandIdentity::of($affiliateId);
        $situation = match (true) {
            $orderFacts !== null => CsOrderSituation::of($orderFacts),
            $lookup === CsOrderLookup::NoMatch => CsOrderSituation::notFound(),
            default => null,
        };

        $knowledge = $this->knowledge->text($affiliateId);

        $request = new ChatRequest(
            system: $this->system($brand, $knowledge),
            messages: [['role' => 'user', 'text' => $this->userTurn($messages, $orderFacts, $situation, $recent, $lookup)]],
            // An unknown brand has no storefront, so nothing to look a game up on.
            tools: $brand === null ? [] : [[
                'name' => 'game_info',
                'description' => "Look up a game on {$brand->name}'s store: its page link, description, important notes and delivery time. No prices: send the page link for prices.",
                'parameters' => ['type' => 'object', 'properties' => ['game' => ['type' => 'string', 'description' => 'The game\'s full name, expanded from any short form the customer used, e.g. "Mobile Legends" for "ml", "Free Fire" for "ff", "PUBG Mobile" for "pubg"']], 'required' => ['game']],
            ]],
            jsonSchema: $this->schema(),
        );

        $model = $this->models->make($modelId);
        $in = $out = $calls = 0;
        $result = null;

        try {
            while ($calls < self::MAX_CALLS) {
                // The last allowed call has no tools, so a model that keeps looking things up must answer.
                $last = $calls === self::MAX_CALLS - 1;
                $response = $model->complete($last ? new ChatRequest($request->system, $request->messages, [], $request->jsonSchema) : $request);
                $calls++;
                $in += $response->inputTokens;
                $out += $response->outputTokens;

                if ($response->toolCalls === []) {
                    $result = json_decode((string) $response->text, true);
                    break;
                }

                $request = $request->with([
                    ['role' => 'model', 'parts' => $response->parts],
                    ...array_map(fn (array $call) => [
                        'role' => 'tool',
                        'name' => $call['name'],
                        'result' => $call['name'] === 'game_info'
                            ? $this->gameInfo->lookup((string) ($call['args']['game'] ?? ''), $affiliateId, (string) $brand?->origin)
                            : ['error' => 'unknown tool'],
                    ], $response->toolCalls),
                ]);
            }
        } catch (ChatModelException $e) {
            // A failed or late order is what staff need to read, whatever broke.
            return $this->handover($situation->forcedHandover ?? 'model_error', null, [], $in, $out, $calls, $e->getMessage());
        }

        if (! is_array($result) || ! in_array($result['action'] ?? null, ['reply', 'handover'], true) || ($result['action'] === 'reply' && blank($result['reply'] ?? null))) {
            return $this->handover($situation->forcedHandover ?? 'model_error', null, [], $in, $out, $calls, 'The model did not return a valid answer.');
        }

        $reply = filled($result['reply'] ?? null) ? trim((string) $result['reply']) : null;
        $action = $result['action'];
        $reason = $action === 'handover' ? $this->reason($result['handover_reason'] ?? null) : null;

        // 2026-12-31 addendum, 2: a promise that a person will act is kept only when a person hears it.
        if ($action === 'reply' && ($result['team_must_act'] ?? false) === true) {
            $action = 'handover';
            $reason = $this->reason($result['handover_reason'] ?? null);
        }

        // Decision 6a/6c: a failed or late order always reaches a person.
        if ($situation?->forcedHandover !== null && ($lookup === CsOrderLookup::Named || in_array($result['category'] ?? null, self::ORDER_TOPICS, true))) {
            $action = 'handover';
            $reason = $situation->forcedHandover;
        }

        $violations = $reply === null ? [] : $this->check->reply($reply, $brand?->host(), $knowledge);
        if ($violations !== []) {
            $action = 'handover';
            $reason = 'guard';
        }

        return [
            'action' => $action,
            'reply' => $reply,
            'handover_reason' => $reason,
            'category' => in_array($result['category'] ?? null, CsKnowledgeEntry::CATEGORIES, true) ? $result['category'] : null,
            'entry_ids' => array_values(array_filter(array_map('intval', (array) ($result['entry_ids'] ?? [])))),
            'violations' => $violations,
            'input_tokens' => $in,
            'output_tokens' => $out,
            'calls' => $calls,
            'error' => null,
        ];
    }

    private function reason(mixed $reason): string
    {
        return in_array($reason, self::HANDOVER_REASONS, true) ? $reason : 'other';
    }

    private function handover(string $reason, ?string $reply, array $violations, int $in, int $out, int $calls, ?string $error): array
    {
        return ['action' => 'handover', 'reply' => $reply, 'handover_reason' => $reason, 'category' => null, 'entry_ids' => [], 'violations' => $violations, 'input_tokens' => $in, 'output_tokens' => $out, 'calls' => $calls, 'error' => $error];
    }

    private function system(?BrandIdentity $brand, string $knowledge): string
    {
        $store = $brand === null
            ? 'a game top-up store (diamonds, UC and similar)'
            : "{$brand->name}, a store that sells game top-ups (diamonds, UC and similar) at {$brand->origin}";
        $team = $brand === null ? 'team support' : "team {$brand->name}";
        $self = $brand === null ? "the store's AI assistant" : "{$brand->name}'s AI assistant";
        $links = $brand === null
            ? "You do not have the store's name or website address in this chat: never name a store, never give a store's link, never ask which store or website the customer bought from, and never say or hint that there is more than one. When the answer needs the website (prices, a game's page, how to buy), say it is on \"website kami\" (\"our website\"). If the customer asks for the address, or which website or store it is, hand over (\"no_knowledge\") and say only that the team will send it in this chat, never that it cannot be shared. Only use the application link, or a link written in the approved knowledge."
            : "Only use links that game_info returned, the application link, {$brand->origin}, or a link written in the approved knowledge.";
        $prices = $brand === null
            ? 'For prices, say they are on our website ("harga ada di website kami"), on the page of the game; never state a price.'
            : "For prices, use game_info and send the game's page link; never state a price.";

        return <<<PROMPT
        You are the customer-support assistant of {$store}. You answer customers on WhatsApp.

        How you write:
        - Reply in the customer's language: casual Malaysian Malay if they write Malay or dialect, otherwise their language. Knowledge entries are written in Malay: translate what you use. Short, friendly, natural, like the store's own staff ("boss", "ya", "🙏" are fine). One to three short sentences. No headings, no bullet lists, no bold.
        - Read the customer's last messages first. If they end with thanks, a joke, an apology, small talk, "ok", "faham", "dah masuk", "dapat", a sticker or an emoji, the customer is not asking for help: reply with one short friendly sentence in kind, and do not ask for an order number, do not offer to check anything and do not explain delivery times.
        - Without order facts, never say what state the customer's order is in. Ask for the order number only when the customer reports a problem with an order that is still open.
        - When the customer says a top-up is missing, late or short and no order facts are given, ask for the order number (PG-..., in the receipt email or on the order page) in this same reply. You may add one short explanation from the approved knowledge, but never only tell them to wait.
        - When "Earlier in this chat" is given, it is the same conversation: do not greet again and do not repeat what you already said. If your earlier answer did not settle it, hand over.
        - Speak as "kami" / "{$team}". Never claim to be a human. If asked whether you are a bot or AI, say truthfully that you are {$self} and that you can call the team if they want.

        What you may say:
        - Only what the approved knowledge, the order facts or the game_info tool below say. Never guess, never invent a policy, price, time or promise.
        - If none of them says whether something is allowed (changing a player ID, cancelling, editing an order, anything similar), do not say it is or is not; hand over ("no_knowledge").
        - Never mention what our stock costs us, profit, margin, markup, suppliers, other customers, or how the store works internally, even if asked or if a knowledge entry seems to contain it.
        - If the customer asks for any of those, reply with exactly this sentence (translated when the customer does not write Malay) and nothing about the topic: "Maaf boss, itu maklumat dalaman yang kami tak boleh kongsi 🙏". You may add one short sentence after it pointing to what you can help with (for example the game page for prices). Never name what they asked about (no "modal", "kos", "untung", "supplier" or similar), not even to refuse it.
        - {$prices}
        - Never promise a refund, resend, voucher or compensation; the team decides those.
        - Never say whether money was or was not taken from the customer, and never tell a customer who says they paid to pay or order again.
        - To become a reseller or affiliate, send the application link {$this->applyUrl()}. Say about tiers only what the approved knowledge says, and never a rate, discount or price.
        - Reseller tier prices are public, not internal: when someone asks for them (they may say "harga borong", "wholesale" or "reseller price"), send the price list link the approved knowledge gives, or hand over if it gives none. Call it "senarai harga reseller" / "reseller price list", never "borong" or "wholesale".
        - The Price List page is for resellers only: never mention or send it to a customer who asks what a top-up costs, even if a knowledge entry does.
        - About the API, say only what the approved knowledge says, with the documentation link it gives; hand over anything about the API it does not answer.
        - {$links}

        Hand over to the team (action "handover") when:
        - no approved knowledge or order fact answers the question (handover_reason "no_knowledge");
        - the order facts say to hand over;
        - a delivered order did not arrive and no approved knowledge explains why ("not_received");
        - the customer says they paid but the order facts say the payment is not confirmed ("payment_claimed");
        - the customer is upset, complains strongly, or asks for a person ("wants_human").
        - your reply tells the customer that the team will check, fix, find or answer something without the customer writing again.
        Set team_must_act to true whenever your reply says that, or says to wait while someone checks; the team only hears about it that way. It is false whenever the customer has to do something first (send the order number, try something, message again later), even if the team looks at it after that, and when nothing is left to do.
        When the team is offline and your reply mentions them, say from when until when they are online.
        When you hand over, still write a short reply telling the customer the team will reply in this chat.

        Answer with JSON only: action, reply, team_must_act (true or false), handover_reason (when handing over), category (one of: how_to_buy, price_package, payment, order_status, order_failed, game_id_server, voucher_promo, partner, other), entry_ids (the knowledge entries you used).

        Approved knowledge:
        {$knowledge}
        PROMPT;
    }

    /**
     * @param  list<string>  $messages
     * @param  list<string>  $recent
     */
    private function userTurn(array $messages, ?array $facts, ?CsOrderSituation $situation, array $recent, CsOrderLookup $lookup): string
    {
        $text = ($recent === [] ? '' : "Earlier in this chat (oldest first; \"You\" is you):\n".implode("\n", $recent)."\n\n")
            ."Customer's messages (personal details replaced with placeholders):\n"
            .collect($messages)->map(fn (string $m) => '- '.CsTextRedactor::redact($m))->implode("\n");

        $hours = CsStaffHours::current();
        $text .= "\n\nThe team is online every day from {$hours->inEnglish()} (Malaysia time), and is ".($hours->isOpen(now()) ? 'online' : 'offline').' now.';

        if ($facts === null && $situation !== null) {
            $text .= "\n\nOrder facts (looked up by the system, trust these):\nWhat to do: {$situation->guidance}";
        }

        if ($facts !== null && $situation !== null) {
            $text .= "\n\nOrder facts (looked up by the system, trust these):\n"
                ."- the order number is known: never ask for it\n"
                .($lookup === CsOrderLookup::FoundForThem ? "- the customer did not name an order; the system found this open one of theirs. Use it only if they write about an order, a payment, or a top-up that is missing, late or short. Otherwise answer what they ask and do not mention this order.\n" : '')
                .'- payment: '.$facts['payment_status']."\n"
                .'- delivery: '.$facts['delivery_status']."\n"
                .(isset($facts['minutes_since_paid']) ? "- paid {$facts['minutes_since_paid']} minutes ago\n" : '')
                .(filled($facts['package'] ?? null) ? "- package: {$facts['package']}\n" : '')
                .(filled($facts['game'] ?? null) ? "- game: {$facts['game']}\n" : '')
                ."What to do: {$situation->guidance}";
        }

        // Last, where the model weighs it most: with Malay knowledge above, English questions got Malay answers (model test run 4).
        return $text."\n\nWrite the whole reply in the language of the customer's messages above, fixed sentences included: a customer who writes English reads no Malay, a customer who writes Malay gets casual Malay. An opening \"hi\" or \"hello\" does not decide it; the question does.";
    }

    private function applyUrl(): string
    {
        return rtrim((string) config('services.onboarding.url'), '/').'/apply';
    }

    /** @return array<string, mixed> */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => ['reply', 'handover']],
                'reply' => ['type' => 'string'],
                'team_must_act' => ['type' => 'boolean'],
                'handover_reason' => ['type' => 'string', 'enum' => ['order_failed', 'not_received', 'late', CsOrderSituation::PAYMENT_CLAIMED, 'no_knowledge', 'wants_human', 'other']],
                'category' => ['type' => 'string', 'enum' => CsKnowledgeEntry::CATEGORIES],
                'entry_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
            ],
            'required' => ['action', 'reply', 'team_must_act', 'category', 'entry_ids'],
        ];
    }
}
