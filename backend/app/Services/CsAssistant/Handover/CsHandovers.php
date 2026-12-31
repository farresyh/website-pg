<?php

namespace App\Services\CsAssistant\Handover;

use App\Models\CsAssistantSettings;
use App\Models\CsHandover;
use App\Services\CsAssistant\CsOrderSituation;
use App\Services\CsAssistant\CsTakeover;
use App\Services\CsAssistant\CsTextRedactor;
use App\Services\Notification\CustomerNotificationService;
use App\Services\Notification\WhatsAppOutbox;
use App\Services\Notification\WhatsAppRecipient;
use App\Services\WhatsApp\WhatsAppGroupService;
use App\Support\BrandIdentity;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * ADR-136 2026-12-26 addendum, decision 8: the one writer of `cs_handovers`.
 *
 * The customer gets one fixed text and the CS Staff group one post. Staff
 * take the chat by replying in it: CsMessageRecorder reports every staff
 * message here. No reply within the reminder time (counted in staff hours):
 * one reminder. None in the give-up time: closed as not attended. Staff who
 * are done early give the chat back (2026-12-27 addendum).
 */
final class CsHandovers
{
    /** What the group reads for each of CsAnswerer's reasons, the model's and the code's. */
    private const REASONS = [
        'order_failed' => 'Order gagal',
        'late' => 'Order lewat',
        'not_received' => 'Item tak sampai',
        CsOrderSituation::PAYMENT_CLAIMED => 'Kata dah bayar, order belum dibayar',
        'no_knowledge' => 'Bot tiada jawapan',
        CsOrderSituation::NOT_FOUND => 'Nombor order tak jumpa',
        'wants_human' => 'Nak cakap dengan orang',
        'guard' => 'Jawapan bot ditahan',
        'model_error' => 'Bot tak dapat menjawab',
        'foreign' => 'Pelanggan luar Malaysia',
        'unreadable' => 'Pelanggan hantar gambar atau suara',
        'reply_cap' => 'Chat terlalu panjang untuk bot',
        'category_off' => 'Bot dimatikan untuk topik ini',
        'not_sent' => 'Jawapan bot tak sampai',
        'other' => 'Perlukan bantuan',
    ];

    private const SUMMARY_MAX = 300;

    public function __construct(
        private readonly CustomerNotificationService $customers,
        private readonly WhatsAppOutbox $outbox,
        private readonly WhatsAppGroupService $groups,
    ) {}

    /**
     * Opens a handover and tells the customer and the group. Null when this
     * chat already has one open: staff were told, so nobody is told again.
     *
     * @param  list<string>  $messages  the customer's words this hands over
     */
    public function open(
        string $chatHash,
        WhatsAppRecipient $customer,
        string $reason,
        array $messages,
        ?string $customerName = null,
        ?string $orderNumber = null,
        ?int $affiliateId = null,
        bool $malaysian = true,
    ): ?CsHandover {
        try {
            return DB::transaction(function () use ($chatHash, $customer, $reason, $messages, $customerName, $orderNumber, $affiliateId, $malaysian) {
                $handover = CsHandover::query()->create([
                    'chat_hash' => $chatHash,
                    'open_key' => $chatHash,
                    'reason' => $reason,
                    'order_number' => $orderNumber,
                    'affiliate_id' => $affiliateId,
                    'customer_name' => $this->line($customerName, 100),
                    'phone_last4' => $customer->phone === null ? null : substr($customer->phone, -4),
                    'summary' => (string) $this->line(CsTextRedactor::redact(implode(' / ', $messages)), self::SUMMARY_MAX),
                    'opened_at' => now(),
                ]);

                $this->customers->supportAssistantReply($customer, "handover:{$handover->id}", $this->customerText($reason, $malaysian));
                $this->post("cs_handover:{$handover->id}:group", $this->groupText($handover));

                return $handover;
            });
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /** Staff wrote in this chat: it is theirs (CsTakeover keeps the assistant out from here). */
    public function staffReplied(string $chatHash, CarbonInterface $at): void
    {
        // A late or redelivered event about an older message answers nothing new.
        $this->close(CsHandover::query()->where('open_key', $chatHash)->where('opened_at', '<=', $at), CsHandover::CLOSED_BY_STAFF);
    }

    /**
     * Staff are done with this chat: the assistant answers the customer's next
     * message, until staff write in it again. False when the assistant already
     * has it. Always acts on the chat's newest handover, so an old number in
     * the group cannot leave a newer one open.
     */
    public function giveBack(CsHandover $handover): bool
    {
        return DB::transaction(function () use ($handover) {
            $chat = $handover->chat_hash;
            $waiting = $this->close(CsHandover::query()->where('open_key', $chat), CsHandover::CLOSED_RETURNED);

            if ($waiting === 0 && ! CsTakeover::at($chat, now())) {
                return false;
            }

            CsHandover::query()->where('chat_hash', $chat)->latest('id')->firstOrFail()->update(['returned_at' => now()]);

            return true;
        });
    }

    /**
     * The chats staff have answered and still hold, one row each: the newest handover.
     *
     * @return Builder<CsHandover>
     */
    public function withStaff(): Builder
    {
        return CsHandover::query()
            ->whereNotNull('closed_at')
            ->whereIn('id', CsHandover::query()->selectRaw('max(id)')->groupBy('chat_hash'))
            ->whereIn('chat_hash', CsTakeover::chats());
    }

    /** One line for the group: the number staff type, who, why and which order. */
    public function describe(CsHandover $handover): string
    {
        return "#{$handover->id} · ".$this->customer($handover).' · '.$this->reason($handover).' · '.($handover->order_number ?? $this->brand($handover));
    }

    /**
     * Reminds once about each handover nobody has answered. Time offline does
     * not count: one opened at night is due the moment the shift starts.
     */
    public function remind(): int
    {
        $settings = CsAssistantSettings::current();
        $now = CarbonImmutable::now();
        $shift = CsStaffHours::current()->shiftStart($now);
        if ($shift === null) {
            return 0;
        }

        $waitingSince = $now->subMinutes($settings->handover_remind_minutes);
        $due = CsHandover::query()->open()->whereNull('reminded_at')
            ->where(fn ($q) => $q->where('opened_at', '<=', $waitingSince)->orWhere('opened_at', '<', $shift->utc()))
            ->orderBy('id')
            ->get()
            // Claimed one by one, so a staff reply or a second run in between wins.
            ->filter(fn (CsHandover $h) => CsHandover::query()->whereKey($h->id)->open()->whereNull('reminded_at')->update(['reminded_at' => $now]) === 1)
            ->values();

        if ($due->isNotEmpty()) {
            $this->post("cs_handover_reminder:{$due->first()->id}-{$due->last()->id}", $this->reminderText($due));
        }

        return $due->count();
    }

    /** Nobody answered in time: the assistant may answer the customer's next message. */
    public function giveUp(): int
    {
        $before = now()->subHours(CsAssistantSettings::current()->handover_give_up_hours);

        return $this->close(CsHandover::query()->open()->where('opened_at', '<=', $before), CsHandover::CLOSED_NOT_ATTENDED);
    }

    /** @param  Builder<CsHandover>  $query */
    private function close($query, string $by): int
    {
        return $query->update(['open_key' => null, 'closed_at' => now(), 'closed_by' => $by]);
    }

    /** Whatever the panel's text says, a customer whose payment is in doubt must not pay twice meanwhile. */
    private function customerText(string $reason, bool $malaysian): string
    {
        $text = $this->teamWillReply($malaysian);

        return match (true) {
            $reason !== CsOrderSituation::PAYMENT_CLAIMED => $text,
            $malaysian => $text."\n\nJangan bayar semula dulu ya, takut terbayar dua kali.",
            default => $text."\n\nPlease don't pay again until they reply.",
        };
    }

    private function teamWillReply(bool $malaysian): string
    {
        $settings = CsAssistantSettings::current();
        $hours = CsStaffHours::current();

        // The panel's texts are Malay; the store's other regions read English.
        if (! $malaysian) {
            return $hours->isOpen(now())
                ? 'Thanks for your message! Our team will check and reply to you in this chat 🙏'
                : "Thanks for your message! Our team is online from {$hours->inEnglish()} (Malaysia time) and will check and reply to you in this chat 🙏";
        }

        return $hours->isOpen(now())
            ? $settings->handover_text_open
            : strtr($settings->handover_text_closed, ['{opens}' => $hours->opensInWords(), '{closes}' => $hours->closesInWords()]);
    }

    private function groupText(CsHandover $handover): string
    {
        return implode("\n", array_filter([
            '🔔 *'.$this->reason($handover).'* · '.$this->brand($handover)." · #{$handover->id}",
            $handover->order_number === null ? null : "Order: {$handover->order_number}",
            'Pelanggan: '.$this->customer($handover),
            $handover->summary === '' ? null : "\"{$handover->summary}\"",
            '',
            "Balas terus dalam chat pelanggan untuk ambil alih. Dah selesai: .bot {$handover->id}",
        ], fn (?string $line) => $line !== null));
    }

    /** @param  Collection<int, CsHandover>  $due */
    private function reminderText(Collection $due): string
    {
        return implode("\n", [
            "⏰ *Belum dibalas ({$due->count()})*",
            ...$due->map(fn (CsHandover $h) => '• '.$this->describe($h)),
        ]);
    }

    private function reason(CsHandover $handover): string
    {
        return self::REASONS[$handover->reason] ?? self::REASONS['other'];
    }

    private function brand(CsHandover $handover): string
    {
        return $handover->affiliate_id === null ? 'Kedai tak diketahui' : BrandIdentity::of($handover->affiliate_id)->name;
    }

    private function customer(CsHandover $handover): string
    {
        return ($handover->customer_name ?? 'Tiada nama').($handover->phone_last4 === null ? ' (nombor disembunyikan)' : " (hujung {$handover->phone_last4})");
    }

    private function post(string $dedupeKey, string $text): void
    {
        $group = $this->groups->activeCsStaffGroup();
        if ($group === null) {
            // The admin list still shows it.
            Log::warning('CS handover: no active CS Staff WhatsApp group', ['dedupe_key' => $dedupeKey]);

            return;
        }

        $this->outbox->reply(WhatsAppOutbox::EVENT_CS_STAFF_POST, $dedupeKey, $group->whatsapp_group_id, $text);
    }

    /** One line, no WhatsApp bold, so a customer's text cannot imitate the post's own layout. */
    private function line(?string $text, int $max): ?string
    {
        $line = trim((string) preg_replace('/[\s*]+/u', ' ', (string) $text));

        return $line === '' ? ($text === null ? null : '') : Str::limit($line, $max - 1, '…');
    }
}
