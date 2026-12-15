<?php

namespace App\Services\Currency;

use App\Models\FxQuote;
use App\Models\RegionSetting;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Cache\NextRevalidation;
use App\Services\Payment\HitPay\HitPayGateway;
use App\Services\Region\Region;
use App\Support\MalaysiaTime;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * ADR-154 2026-12-13 quote addendum, decisions 2, 4–6: publishes each foreign
 * currency's daily selling quote. Run every 15 minutes by `fx-quote-publish`;
 * every run is idempotent.
 *
 * - HitPay keeps one rate from 06:00 SGT (= MYT) for its whole day, so a
 *   quote is valid from publication until the next 06:00, plus one run
 *   (`HANDOVER_MINUTES`) so the morning probe's own duration never leaves a
 *   moment with no quote; the newer quote takes over the moment it is
 *   published (`FxQuote::current()` picks the latest `valid_from`).
 * - A source or buffer changed in Middleware is published on the next run.
 * - Probed on every run from 06:00 to 08:00 (HitPay's refresh may land late),
 *   once at 14:00 as a check, and on any run while the day has no quote.
 *   A new row is written only when the rate changed or the day has none.
 * - A HitPay rate more than 2% from open.er-api is not published. With
 *   open.er-api down it is published unless it moved more than 3% from the
 *   previous quote. Nothing published = that region's checkout is closed.
 */
final class FxQuotePublisher
{
    private const CROSS_CHECK_MAX = 0.02;

    private const PREVIOUS_MAX = 0.03;

    /** One run of `fx-quote-publish` (every 15 minutes). */
    private const HANDOVER_MINUTES = 15;

    public function __construct(
        private readonly CurrencyRateService $rates,
        private readonly BackupFailureAlerter $alerter,
    ) {}

    /** @return bool false when a currency could not be published */
    public function run(CarbonImmutable $now): bool
    {
        $now = $now->setTimezone(MalaysiaTime::TIMEZONE);
        $ok = true;

        foreach (RegionSetting::query()->where('quote_source', '!=', RegionSetting::SOURCE_OFF)->get() as $setting) {
            $currency = Region::from($setting->region)->currency();
            try {
                $this->publish($currency, $setting, $now);
            } catch (RuntimeException $e) {
                $ok = false;
                $this->alertOnce($currency, 'failed', $now, "{$currency} selling quote not published", $e->getMessage().' Checkout in this currency stays closed until a quote is published; the next run retries in 15 minutes.');
            }
        }

        return $ok;
    }

    private function publish(string $currency, RegionSetting $setting, CarbonImmutable $now): void
    {
        $dayStart = self::dayStart($now);
        $current = FxQuote::current($currency, $now);
        $hasToday = $current !== null && $current->valid_from->greaterThanOrEqualTo($dayStart);
        $minute = $now->hour * 60 + $now->minute;
        $morning = $minute >= 6 * 60 && $minute < 8 * 60;
        $midday = $minute >= 14 * 60 && $minute < 14 * 60 + 15;

        $settingChanged = $hasToday && ($current->source !== $setting->quote_source || $current->buffer_bps !== $setting->buffer_bps);

        if ($hasToday && ! $morning && ! $midday && ! $settingChanged) {
            return;
        }

        $rate = $this->read($currency, $setting->quote_source);
        $check = $setting->quote_source === RegionSetting::SOURCE_HITPAY_PROBE ? $this->rates->liveRate('MYR', $currency) : null;
        $this->guard($currency, $rate, $check);

        $changed = ! $hasToday || $settingChanged || ! self::same($current->local_per_myr, $rate);
        if ($changed) {
            FxQuote::query()->create([
                'currency' => $currency,
                'local_per_myr' => $rate,
                'source' => $setting->quote_source,
                'cross_check_rate' => $check === null ? null : sprintf('%.10F', $check),
                'buffer_bps' => $setting->buffer_bps,
                'valid_from' => $now->utc(),
                'valid_until' => $dayStart->addDay()->addMinutes(self::HANDOVER_MINUTES)->utc(),
            ]);
            // ADR-154 2026-12-14 4c addendum, decision 1: the storefront's cached prices follow the new quote.
            NextRevalidation::purge();

            if ($hasToday && $midday) {
                $this->alertOnce($currency, 'midday', $now, "{$currency} rate changed during the day", "HitPay's {$currency} rate moved from {$current->local_per_myr} to {$rate} after the morning. The new rate is published; HitPay is meant to keep one rate all day.");
            }
        }

        // Still yesterday's rate at the end of the morning on a weekday: HitPay may not have refreshed.
        if ($minute >= 7 * 60 + 45 && $minute < 8 * 60 && $now->isWeekday()) {
            $yesterday = FxQuote::query()->where('currency', $currency)->where('valid_from', '<', $dayStart->utc())->orderByDesc('valid_from')->first();
            if ($yesterday !== null && self::same($yesterday->local_per_myr, $rate)) {
                $this->alertOnce($currency, 'stale', $now, "{$currency} rate not refreshed", "HitPay's {$currency} rate is still {$rate}, the same as yesterday, at 07:45. It is published, since it is what HitPay settles at; check HitPay if it repeats.");
            }
        }
    }

    private function read(string $currency, string $source): string
    {
        if ($source === RegionSetting::SOURCE_OPEN_ER_API) {
            $live = $this->rates->liveRate('MYR', $currency) ?? throw new RuntimeException('open.er-api gave no rate.');

            return sprintf('%.10F', $live);
        }

        $gateway = app('payment-gateway.'.HitPayGateway::KEY);
        if (! $gateway instanceof HitPayGateway) {
            throw new RuntimeException('HitPay is not available in this environment.');
        }

        return $gateway->dailyRate($currency);
    }

    private function guard(string $currency, string $rate, ?float $check): void
    {
        if ($check !== null) {
            if (abs((float) $rate / $check - 1) > self::CROSS_CHECK_MAX) {
                throw new RuntimeException("{$currency} rate {$rate} is more than 2% from open.er-api's {$check}.");
            }

            return;
        }

        $previous = FxQuote::query()->where('currency', $currency)->orderByDesc('valid_from')->first();
        if ($previous !== null && abs((float) $rate / (float) $previous->local_per_myr - 1) > self::PREVIOUS_MAX) {
            throw new RuntimeException("{$currency} rate {$rate} moved more than 3% from the previous quote ({$previous->local_per_myr}) with no cross-check available.");
        }
    }

    private function alertOnce(string $currency, string $kind, CarbonImmutable $now, string $context, string $message): void
    {
        if (Cache::add("fx_quote_alert:{$currency}:{$kind}:".self::dayStart($now)->toDateString(), true, 86400)) {
            $this->alerter->alert($context, $message, 'FX');
        }
    }

    /** HitPay's day starts at 06:00 MYT. */
    private static function dayStart(CarbonImmutable $now): CarbonImmutable
    {
        $start = $now->setTime(6, 0);

        return $now->lessThan($start) ? $start->subDay() : $start;
    }

    private static function same(string $a, string $b): bool
    {
        return BigDecimal::of($a)->isEqualTo($b);
    }
}
