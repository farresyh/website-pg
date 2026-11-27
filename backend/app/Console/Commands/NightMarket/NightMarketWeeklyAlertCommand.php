<?php

namespace App\Console\Commands\NightMarket;

use App\Models\NightMarketCard;
use App\Models\Order;
use App\Models\PlatformSettings;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\NightMarket\NightMarketWeek;
use App\Services\Pricing\PricingBasis;
use App\Support\MalaysiaTime;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * ADR-141 decision 18: no weekly budget, so instead, on Monday 08:00
 * Malaysia, every admin is emailed when the weekend's total Night Market
 * saving passed the panel threshold (Settings → Night Market). It informs;
 * it never stops a sale. The saving is each paid order's Standard
 * counterfactual minus its card price (`normal_selling_price − selling_price`).
 */
final class NightMarketWeeklyAlertCommand extends Command
{
    protected $signature = 'app:night-market-weekly-alert';

    protected $description = "Email admins when last weekend's Night Market saving passed the alert threshold";

    public function handle(BackupFailureAlerter $alerter): int
    {
        // The window that closed last: its Friday is three days before this Monday (Malaysia).
        $week = CarbonImmutable::now(MalaysiaTime::TIMEZONE)->startOfWeek()->subDays(3)->toDateString();
        $opens = CarbonImmutable::parse($week, MalaysiaTime::TIMEZONE)->setTime(20, 0);
        $closes = NightMarketWeek::closesAt($week);

        $orders = Order::query()
            ->paidAndReal()
            ->where('pricing_basis', PricingBasis::NightMarket->value)
            ->where('created_at', '>=', $opens->utc())
            ->where('created_at', '<', $closes->utc())
            ->get(['id', 'affiliate_id', 'customer_email', 'selling_price', 'normal_selling_price', 'platform_profit']);

        $savingSen = (int) $orders->sum(fn (Order $o) => max(0, (int) $o->normal_selling_price - $o->selling_price));
        $thresholdSen = (int) PlatformSettings::current()->night_market_alert_saving_sen;

        if ($savingSen <= $thresholdSen) {
            $this->info(sprintf('Night Market week of %s: saving %s, under the %s alert.', $week, self::rm($savingSen), self::rm($thresholdSen)));

            return self::SUCCESS;
        }

        $cards = NightMarketCard::query()->whereDate('week_key', $week);
        $body = implode("\n", [
            sprintf('Total saving given: %s (alert above %s, Settings → Night Market).', self::rm($savingSen), self::rm($thresholdSen)),
            sprintf('Paid orders: %d, from %d customers.', $orders->count(), $orders->pluck('customer_email')->map(fn ($e) => mb_strtolower((string) $e))->unique()->count()),
            sprintf('Expected profit on them: %s.', self::rm((int) $orders->sum('platform_profit'))),
            sprintf('Cards dealt: %d to %d emails; bought: %d.', (clone $cards)->where('status', '!=', NightMarketCard::STATUS_REPLACED)->count(), (clone $cards)->distinct()->count('email'), (clone $cards)->where('status', NightMarketCard::STATUS_BOUGHT)->count()),
            '',
            'This only informs: Night Market keeps selling. To stop it, turn the switch off in Settings → Night Market.',
        ]);

        $alerter->alert(sprintf('Night Market saving %s on the weekend of %s', self::rm($savingSen), $opens->format('j M Y')), $body, 'Night Market');

        return self::SUCCESS;
    }

    private static function rm(int $sen): string
    {
        return 'RM'.number_format($sen / 100, 2);
    }
}
