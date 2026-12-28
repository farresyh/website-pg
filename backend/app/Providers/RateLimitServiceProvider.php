<?php

namespace App\Providers;

use App\Models\PlatformSettings;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Every named rate limiter (`throttle:<name>` in the API route files).
 */
class RateLimitServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // ADR-116 2026-11-03 addendum: OpenWA @lid lookups are WhatsApp contact
        // queries; a steady 20 a minute keeps a burst from looking like a scrape.
        RateLimiter::for('whatsapp-lookup', fn () => Limit::perMinute(20));
        // ADR-022 multi-gateway review, decision 10: one bucket per gateway and IP, as the two routes had.
        RateLimiter::for('payment-webhook', fn (Request $request) => Limit::perMinute(600)->by('webhook-'.$request->route('gateway').'|'.$request->ip()));

        // ADR-014 addendum (2026-09-29, PR-D): checkout was 10/min per IP,
        // but mobile carriers put many customers behind one CGNAT address —
        // during a promo, strangers sharing an IP throttled each other.
        // 10/min per customer (IP + email) keeps one person from flooding;
        // 60/min per IP still caps a single source.
        RateLimiter::for('checkout', function (Request $request) {
            return [
                Limit::perMinute(10)->by('customer:'.$request->ip().'|'.strtolower((string) $request->input('customer_email'))),
                Limit::perMinute(60)->by('ip:'.$request->ip()),
            ];
        });

        // ADR-027's 2026-08-29 addendum, decision 26: OTP requests are
        // rate-limited per email address (not just per IP, unlike every
        // other `throttle:` route in this app — the abuse case here is
        // spamming one target inbox, which an IP-only bucket wouldn't
        // catch from multiple source IPs).
        // Wave 3 PR-B: plus 10/hour per IP — the email bucket alone let one
        // IP mail-bomb unlimited different inboxes, 3 each.
        RateLimiter::for('otp-request', function (Request $request) {
            return [
                Limit::perHour(3)->by('email:'.$request->input('email')),
                Limit::perHour(10)->by('ip:'.$request->ip()),
            ];
        });

        // ADR-123 decision 7.1: the public Game ID Checker, per IP.
        RateLimiter::for('player-check', fn (Request $request) => [
            Limit::perMinute(5)->by('player-check-min:'.$request->ip()),
            Limit::perHour(30)->by('player-check-hour:'.$request->ip()),
        ]);

        // ADR-133: the public reseller application. Stage 1 sends an email, so it is tight.
        RateLimiter::for('onboarding-apply', fn (Request $request) => [
            Limit::perMinute(3)->by('onboarding-apply-min:'.$request->ip()),
            Limit::perHour(10)->by('onboarding-apply-hour:'.$request->ip()),
        ]);
        RateLimiter::for('onboarding', fn (Request $request) => Limit::perMinute(60)->by('onboarding:'.$request->ip()));
        // ADR-148 S6: PekanClip sign-up, per IP (Turnstile is the other half).
        RateLimiter::for('clipper-register', fn (Request $request) => [
            Limit::perMinute(3)->by('clipper-register-min:'.$request->ip()),
            Limit::perHour(10)->by('clipper-register-hour:'.$request->ip()),
        ]);

        // ADR-068 S18 — the self-serve subscribe endpoint, keyed on the
        // member's session token (one bucket per member, not per IP —
        // members behind one NAT must not starve each other). 10/min is
        // ample for a human clicking "Subscribe"; it only exists to cap a
        // script hammering CHIP-purchase creation.
        RateLimiter::for('membership-subscribe', function (Request $request) {
            return Limit::perMinute(10)->by((string) ($request->bearerToken() ?? $request->ip()));
        });

        // ADR-074 decision 4 + its 2026-10-13 addendum — the Reseller API
        // is limited per Reseller account (every key shares it, so a new
        // key never buys more), never per IP (a reseller may sit behind
        // shared infrastructure). Two buckets so read polling can't
        // starve order placement. These run after EnsureResellerApiKey
        // (pinned in bootstrap/app.php); invalid keys are limited there,
        // per IP. Public numbers: docs-site/src/content/docs/rate-limits.md.
        RateLimiter::for('reseller-api-orders', fn (Request $request) => self::isTestKey($request) ? [
            // ADR-161 decision 5: its own buckets, so tests never use up live capacity.
            // The minute comes last: the X-RateLimit headers show the last limit.
            Limit::perDay(500)->by('day:'.self::resellerApiBucket($request)),
            Limit::perMinute(20)->by(self::resellerApiBucket($request)),
        ] : Limit::perMinute(60)->by(self::resellerApiBucket($request)));
        RateLimiter::for('reseller-api-reads', fn (Request $request) => Limit::perMinute(self::isTestKey($request) ? 60 : 120)->by(self::resellerApiBucket($request)));

        // ADR-124 decision 5: reveals of a customer's game login, per admin,
        // limit set in Settings → Customer Login Policy.
        RateLimiter::for('credential-reveal', fn (Request $request) => Limit::perHour(PlatformSettings::current()->credential_reveal_limit_per_hour)
            ->by('admin:'.$request->user()->id));
    }

    private static function resellerApiBucket(Request $request): string
    {
        $reseller = $request->attributes->get('reseller')
            ?? throw new \LogicException('Reseller API limiter ran before EnsureResellerApiKey.');

        return (self::isTestKey($request) ? 'reseller-test:' : 'reseller:').$reseller->id;
    }

    private static function isTestKey(Request $request): bool
    {
        return (bool) $request->attributes->get('reseller_api_key')?->is_test;
    }
}
