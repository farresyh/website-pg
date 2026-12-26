<?php

namespace App\Services\CsAssistant;

use App\Models\CsAssistantSettings;
use App\Models\CsBotDraft;
use App\Support\MalaysiaTime;

/**
 * ADR-136 decision 25: the daily cost cap. Every answer the assistant asks a
 * model for outside a model test records its cost on its draft row; the Malaysia-day sum is compared with the cap.
 * Reaching it switches the mode Off. The test runs are founder-started and
 * not capped.
 */
final class CsSpend
{
    public function __construct(private readonly CsAlerts $alerts) {}

    /** Today's spend (Malaysia day) in sen, rounded up. */
    public function todaySen(): int
    {
        $today = now(MalaysiaTime::TIMEZONE)->toDateString();

        $micros = (int) CsBotDraft::query()->whereRaw(MalaysiaTime::dateSql('created_at').' = ?', [$today])->sum('cost_usd_micros');

        return (int) ceil($micros / 1_000_000 * (float) config('services.cs_assistant.usd_to_myr', 4.5) * 100);
    }

    /**
     * True when another call may be made. At the cap the mode goes Off once
     * (the admin page shows when), and nothing more is called today.
     */
    public function allow(): bool
    {
        $settings = CsAssistantSettings::current();
        if ($this->todaySen() < $settings->daily_cost_cap_sen) {
            return true;
        }

        // Conditional, so it is switched off and told once.
        $switchedOff = CsAssistantSettings::query()->where('mode', '!=', CsAssistantSettings::MODE_OFF)
            ->update(['mode' => CsAssistantSettings::MODE_OFF, 'cost_cap_tripped_at' => now()]);
        if ($switchedOff === 1) {
            $this->alerts->costCapReached($settings->daily_cost_cap_sen, $settings->live());
        }

        return false;
    }
}
