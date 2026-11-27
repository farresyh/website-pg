<?php

namespace App\Console\Commands\NightMarket;

use App\Services\NightMarket\NightMarketAlerts;
use App\Services\NightMarket\NightMarketWeek;
use Illuminate\Console\Command;

/**
 * ADR-141 decision 26: Friday 20:00 Malaysia, the one "Night Market is
 * open" message to everyone who asked for it (email, WhatsApp), on every
 * brand with Night Market on. Does nothing outside the window, and a rerun
 * the same week sends nothing new (NightMarketAlerts::notifyOpen).
 */
final class NightMarketOpenNotifyCommand extends Command
{
    protected $signature = 'app:night-market-open-notify';

    protected $description = 'Tell everyone who opted in that Night Market is open (Friday 8 pm Malaysia)';

    public function handle(NightMarketAlerts $alerts): int
    {
        $week = NightMarketWeek::openKey(now());

        if ($week === null) {
            $this->info('Night Market is not open now; nothing sent.');

            return self::SUCCESS;
        }

        $counts = $alerts->notifyOpen($week);
        $this->info(sprintf('Night Market week of %s: %d email(s) queued, %d WhatsApp message(s) queued.', $week, $counts['emails'], $counts['whatsapp']));

        return self::SUCCESS;
    }
}
