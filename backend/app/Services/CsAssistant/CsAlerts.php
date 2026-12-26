<?php

namespace App\Services\CsAssistant;

use App\Models\CsAssistantSettings;
use App\Models\CsBotDraft;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Notification\WhatsAppOutbox;
use App\Services\WhatsApp\WhatsAppGroupService;

/**
 * ADR-136 decision 25 and the 2026-12-26 addendum, decision 14: tells people
 * once when the assistant stops answering: the ops alert emails always, the
 * CS Staff group when it was Live, because the chats are now theirs. In
 * December 2026 the credit ran out and 411 drafts failed with nobody told.
 */
final class CsAlerts
{
    public const FAILURES_IN_A_ROW = 3;

    public function __construct(
        private readonly BackupFailureAlerter $alerter,
        private readonly WhatsAppOutbox $outbox,
        private readonly WhatsAppGroupService $groups,
    ) {}

    /** After every answer a model was asked for. The Dashboard shows `failing_since` until one succeeds. */
    public function answered(CsBotDraft $draft): void
    {
        if ($draft->error === null) {
            CsAssistantSettings::query()->whereNotNull('failing_since')->update(['failing_since' => null]);

            return;
        }

        $last = CsBotDraft::query()->whereNotNull('model')->latest('id')->limit(self::FAILURES_IN_A_ROW)->pluck('error');
        if ($last->count() < self::FAILURES_IN_A_ROW || $last->contains(null)) {
            return;
        }

        // The conditional update is what makes it one alert, whoever gets here first.
        if (CsAssistantSettings::query()->whereNull('failing_since')->update(['failing_since' => now()]) === 1) {
            $this->tell(
                'The support assistant cannot answer',
                self::FAILURES_IN_A_ROW.' answers in a row failed. The last error: '.mb_substr($draft->error, 0, 500),
                CsAssistantSettings::current()->live() ? "⚠️ *Bot tak dapat menjawab*\nSemua soalan pelanggan akan diserahkan ke sini sampai bot pulih." : null,
                "failing:{$draft->id}",
            );
        }
    }

    /** The daily cap switched the assistant Off (CsSpend). */
    public function costCapReached(int $capSen, bool $wasLive): void
    {
        $this->tell(
            'The support assistant was switched Off by its daily cost cap',
            'It spent the RM'.number_format($capSen / 100, 2).' allowed for today. Switch it back on in CS Knowledge → Settings; raise the cap there if the spend was expected.',
            $wasLive ? "⚠️ *Bot dimatikan: had kos harian dicapai*\nSila balas semua chat pelanggan sendiri sampai bot dihidupkan semula." : null,
            'cap:'.now()->getTimestamp(),
        );
    }

    private function tell(string $subject, string $email, ?string $post, string $key): void
    {
        $group = $post === null ? null : $this->groups->activeCsStaffGroup();
        if ($group !== null) {
            $this->outbox->reply(WhatsAppOutbox::EVENT_CS_STAFF_POST, "cs_alert:{$key}", $group->whatsapp_group_id, $post);
        }

        $this->alerter->alert($subject, $email, 'Support assistant');
    }
}
