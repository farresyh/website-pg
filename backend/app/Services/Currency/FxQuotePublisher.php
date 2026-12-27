<?php

namespace App\Services\Currency;

use App\Models\FxQuote;
use App\Models\PaymentMethod;
use App\Models\RegionSetting;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Cache\NextRevalidation;
use App\Services\Payment\HitPay\HitPayGateway;
use App\Services\Payment\HitPay\HitPayRateUnavailable;
use App\Services\Payment\PaymentSurface;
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
 *   quote is valid from publication until the next 06:00, plus two runs
 *   (`HANDOVER_MINUTES`) so the morning probe and one retry never leave a
 *   moment with no quote; the newer quote takes over the moment it is
 *   published (`FxQuote::current()` picks the latest `valid_from`).
 * - A source or buffer changed in Middleware is published on the next run.
 * - Probed twice a day (ADR-154 2026-12-17 pre-launch addendum, point 3, on
 *   HitPay's answer that once a day is enough): from 06:05, on every run until
 *   the day has a quote, and once at 14:00 as a check. Each probe leaves an
 *   unpaid charge at HitPay, so no other run probes.
 *   A new row is written only when the rate changed or the day has none.
 * - A HitPay rate more than 2% from open.er-api is not published. With
 *   open.er-api down it is published unless it moved more than 3% from a
 *   quote of the last 48 hours (point 2: an older one says nothing about
 *   today, and comparing with it could close the region for good).
 *   Nothing published = that region's checkout is closed.
 * - HitPay gives no rate at all, but a method there still works: today's quote
 *   stays, or open.er-api's rate is published until a probe works again
 *   (2026-12-27 addendum, decision 6). Every run then probes.
 */
final class FxQuotePublisher
{
    private const CROSS_CHECK_MAX = 0.02;

    private const PREVIOUS_MAX = 0.03;

    /** Two runs of `fx-quote-publish` (every 15 minutes, from :05): the morning probe and one retry. */
    private const HANDOVER_MINUTES = 30;

    /** HitPay refreshes at 06:00; the morning probe waits five minutes for it. */
    private const MORNING_PROBE_MINUTE = 6 * 60 + 5;

    private const PREVIOUS_FRESH_HOURS = 48;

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
        $midday = $minute >= 14 * 60 && $minute < 14 * 60 + 15;

        $settingChanged = $hasToday && ($current->source !== $setting->quote_source || $current->buffer_bps !== $setting->buffer_bps);

        if ($hasToday ? ! $midday && ! $settingChanged : $minute >= 6 * 60 && $minute < self::MORNING_PROBE_MINUTE) {
            return;
        }

        $source = $setting->quote_source;
        $noRate = null;
        try {
            $rate = $this->read($currency, $source);
        } catch (HitPayRateUnavailable $e) {
            if ($hasToday) {
                return;
            }
            if (! PaymentMethod::query()->offered(PaymentSurface::Storefront, $currency)->exists()) {
                throw $e;
            }
            $noRate = $e->getMessage();
            $source = RegionSetting::SOURCE_OPEN_ER_API;
            $rate = $this->read($currency, $source);
        }
        $check = $source === RegionSetting::SOURCE_HITPAY_PROBE ? $this->rates->liveRate('MYR', $currency) : null;
        $this->guard($currency, $rate, $check, $now);

        $changed = ! $hasToday || $settingChanged || ! self::same($current->local_per_myr, $rate);
        if ($changed) {
            FxQuote::query()->create([
                'currency' => $currency,
                'local_per_myr' => $rate,
                'source' => $source,
                'cross_check_rate' => $check === null ? null : sprintf('%.10F', $check),
                'buffer_bps' => $setting->buffer_bps,
                'valid_from' => $now->utc(),
                'valid_until' => $dayStart->addDay()->addMinutes(self::HANDOVER_MINUTES)->utc(),
            ]);
            // ADR-154 2026-12-14 4c addendum, decision 1: the storefront's cached prices follow the new quote.
            NextRevalidation::purge();

            if ($noRate !== null) {
                $this->alertOnce($currency, 'fallback', $now, "{$currency} priced at the market rate", $noRate.' A payment method there still works, so checkout stays open at open.er-api\'s rate. HitPay is asked again every 15 minutes and its rate takes over.');
            }

            if ($hasToday && $midday) {
                $this->alertOnce($currency, 'midday', $now, "{$currency} rate changed during the day", "HitPay's {$currency} rate moved from {$current->local_per_myr} to {$rate} after the morning. The new rate is published; HitPay is meant to keep one rate all day.");
            }
        }

        // The day's first rate still equal to yesterday's on a weekday: HitPay may not have refreshed.
        if (! $hasToday && $now->isWeekday()) {
            $yesterday = FxQuote::query()->where('currency', $currency)->where('valid_from', '<', $dayStart->utc())->orderByDesc('valid_from')->first();
            if ($yesterday !== null && self::same($yesterday->local_per_myr, $rate)) {
                $this->alertOnce($currency, 'stale', $now, "{$currency} rate not refreshed", "HitPay's {$currency} rate is still {$rate}, the same as yesterday, at {$now->format('H:i')}. It is published, since it is what HitPay settles at; the 14:00 check publishes HitPay's refresh if it lands later.");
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

    private function guard(string $currency, string $rate, ?float $check, CarbonImmutable $now): void
    {
        if ($check !== null) {
            if (abs((float) $rate / $check - 1) > self::CROSS_CHECK_MAX) {
                throw new RuntimeException("{$currency} rate {$rate} is more than 2% from open.er-api's {$check}.");
            }

            return;
        }

        $previous = FxQuote::query()->where('currency', $currency)
            ->where('valid_from', '>=', $now->subHours(self::PREVIOUS_FRESH_HOURS)->utc())
            ->orderByDesc('valid_from')->first();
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
