<?php

namespace App\Services\CsAssistant\Handover;

use App\Models\CsAssistantSettings;
use App\Models\CsHandover;
use App\Services\Notification\WhatsAppOutbox;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * ADR-136 2026-12-27 addendum: what the support team may type in its own
 * group. Being in the linked group is the permission, as for a supplier's
 * group (ADR-125). Nothing here writes to a customer.
 */
final class CsStaffCommands
{
    private const LIST_LIMIT = 20;

    public function __construct(
        private readonly CsHandovers $handovers,
        private readonly WhatsAppOutbox $outbox,
    ) {}

    public function handle(string $groupId, string $rawText, ?string $sender, string $whatsappMessageId): void
    {
        $text = trim($rawText);

        // The team's ordinary chat stays unanswered, "..." included.
        if (preg_match('/^\.[a-z]/i', $text) !== 1) {
            return;
        }

        $reply = RateLimiter::attempt('cs-staff-commands', 60, fn () => $this->answer($text, $sender), 60);

        $ref = substr(hash('sha256', $groupId."\n".$whatsappMessageId), 0, 32);
        $this->outbox->reply(
            WhatsAppOutbox::EVENT_CS_STAFF_POST,
            "cs_staff_reply:{$ref}",
            $groupId,
            is_string($reply) ? $reply : 'Terlalu banyak permintaan. Sila cuba sebentar lagi.',
        );
    }

    private function answer(string $text, ?string $sender): string
    {
        $parts = preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return match (strtolower($parts[0])) {
            '.bot' => $this->giveBack($parts[1] ?? '', $sender),
            '.senarai' => $this->list(),
            default => self::help(),
        };
    }

    private function giveBack(string $number, ?string $sender): string
    {
        if (preg_match('/^#?(\d{1,9})$/', $number, $match) !== 1) {
            return "Sila beri nombor serahan. Contoh: .bot 12\nTaip .senarai untuk lihat nombornya.";
        }

        $handover = CsHandover::query()->find((int) $match[1]);
        if ($handover === null) {
            return "Serahan #{$match[1]} tak dijumpai. Taip .senarai untuk lihat senarai.";
        }

        $chat = $this->handovers->describe($handover);
        if (! $this->handovers->giveBack($handover)) {
            return "Chat ini memang dah dengan bot.\n{$chat}";
        }

        Log::info('CS chat given back to the assistant', ['cs_handover_id' => $handover->id, 'by' => 'wa:'.($sender ?? 'unknown')]);

        return "✅ Dipulangkan kepada bot.\n{$chat}\n".(CsAssistantSettings::current()->live()
            ? 'Bot akan jawab mesej pelanggan yang seterusnya.'
            : 'Tapi bot sedang dimatikan, jadi ia belum menjawab sesiapa.');
    }

    private function list(): string
    {
        $sections = array_filter([
            $this->section('Menunggu staff', CsHandover::query()->open()->oldest('opened_at')),
            $this->section('Dengan staff, bot senyap', $this->handovers->withStaff()->latest('id')),
        ]);

        return $sections === []
            ? 'Tiada chat dengan staff. Semua dengan bot. 👍'
            : implode("\n\n", $sections)."\n\nPulangkan kepada bot: .bot nombor";
    }

    /** @param  Builder<CsHandover>  $query */
    private function section(string $title, Builder $query): ?string
    {
        $total = $query->count();
        if ($total === 0) {
            return null;
        }

        $lines = $query->limit(self::LIST_LIMIT)->get()->map(fn (CsHandover $h) => '• '.$this->handovers->describe($h));
        if ($total > self::LIST_LIMIT) {
            $lines->push('… dan '.($total - self::LIST_LIMIT).' lagi di Admin');
        }

        return "*{$title} ({$total})*\n".$lines->implode("\n");
    }

    private static function help(): string
    {
        return "Arahan:\n.bot 12 — pulangkan chat #12 kepada bot\n.senarai — chat yang dengan staff sekarang\n.bantu — senarai arahan ini";
    }
}
