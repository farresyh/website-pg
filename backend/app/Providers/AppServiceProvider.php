<?php

namespace App\Providers;

use App\Events\OrderStatusUpdated;
use App\Listeners\Backup\LogAndAlertBackupFailure;
use App\Listeners\Broadcasting\LogFailedBroadcastJob;
use App\Listeners\Horizon\AlertOnLongQueueWait;
use App\Listeners\Logging\AddRequestLogContext;
use App\Listeners\Reseller\DispatchResellerOrderWebhook;
use App\Listeners\Reseller\SendResellerBotOrderNotification;
use App\Listeners\Scheduling\RecordScheduledTaskHeartbeat;
use App\Listeners\Tracking\DispatchTrackingPurchase;
use App\Models\AdminUser;
use App\Models\AffiliateMembershipTier;
use App\Models\AffiliateSubscription;
use App\Models\BackupRun;
use App\Models\Order;
use App\Models\PriceSyncRun;
use App\Observers\AffiliateMembershipTierObserver;
use App\Observers\AffiliateSubscriptionObserver;
use App\Observers\BackupRunObserver;
use App\Observers\OrderObserver;
use App\Observers\PriceSyncRunObserver;
use App\Services\Affiliate\Domain\AffiliateDomainProvider;
use App\Services\Affiliate\Domain\NullDomainProvider;
use App\Services\Affiliate\Domain\VercelDomainProvider;
use App\Services\Auth\PortalSignIn;
use App\Services\Fraud\CheckoutVelocityGuard;
use App\Services\Llm\ChatModels;
use App\Services\Mail\PlunkProvider;
use App\Services\Mail\ResendProvider;
use App\Services\Mail\TransactionalMailer;
use App\Services\OpenWa\OpenWaClient;
use App\Services\ReportAssistant\Gemini\FakeGeminiClient;
use App\Services\ReportAssistant\Gemini\GeminiApiClient;
use App\Services\ReportAssistant\Gemini\GeminiClient;
use App\Services\Tracking\Ga4MeasurementProtocol;
use App\Services\Tracking\MetaConversionsApi;
use App\Services\Tracking\TikTokEventsApi;
use App\Services\Tracking\TrackingDispatcher;
use App\Support\CurrentAffiliate;
use App\Support\ResellerApiOpenApi;
use App\Support\StorefrontBrand;
use App\Support\StorefrontRegion;
use Dedoc\Scramble\Scramble;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Intervention\Image\ImageManager;
use Laravel\Horizon\Events\LongWaitDetected;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Laravel\Sanctum\Sanctum;
use Spatie\Backup\Events\BackupHasFailed;
use Spatie\Backup\Events\CleanupHasFailed;

/**
 * What has no area of its own. Suppliers, payments, player validation and rate limits each have
 * their own provider beside this one (bootstrap/providers.php).
 */
class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // ADR-151 decision 8: the three server-side tracking vendors.
        $this->app->singleton(TrackingDispatcher::class, fn () => new TrackingDispatcher([
            new Ga4MeasurementProtocol,
            new MetaConversionsApi,
            new TikTokEventsApi,
        ]));

        // ADR-057: the affiliate-tenant resolver AffiliateScope reads.
        // `scoped`, not `singleton` — reset between HTTP requests and
        // between queue jobs so one request's tenant never leaks into
        // the next. Populated by the affiliate-guard middleware (ADR-058);
        // inert (no tenant context) everywhere else.
        $this->app->scoped(CurrentAffiliate::class);

        // ADR-060 (2026-09-06 addendum): the resolved storefront brand for
        // a public `Host`-routed request. Same `scoped` reasoning — set
        // once by ResolveStorefrontBrand middleware, lazily falls back to
        // Affiliate::primary() everywhere it was not set.
        $this->app->scoped(StorefrontBrand::class);
        // ADR-154 2026-12-16 PR 7 addendum, point 1: its region, set beside it.
        $this->app->scoped(StorefrontRegion::class);

        // ADR-136 decision 33: one resolver, so a test's fake model sticks.
        $this->app->singleton(ChatModels::class);

        // ADR-027's 2026-08-29 addendum, decision 27/29; its 2026-12-19
        // addendum: Plunk first, Resend as the fallback, both behind the
        // one mailer (the order is fixed, so no factory slot).
        $this->app->bind(TransactionalMailer::class, function () {
            $provider = fn (string $class, array $c) => new $class(
                baseUrl: $c['base_url'],
                apiKey: (string) $c['api_key'],
                timeoutSeconds: $c['timeout'],
                connectTimeoutSeconds: $c['connect_timeout'],
            );

            return new TransactionalMailer(
                primary: $provider(PlunkProvider::class, config('services.plunk')),
                fallback: $provider(ResendProvider::class, config('services.resend')),
                fromEmail: config('services.mail_sender.email'),
                fromName: config('services.mail_sender.name'),
            );
        });

        // ADR-087 decision 4 — same single-vendor direct-class-binding
        // pattern as TransactionalMailer above. Faked for testing/e2e: a
        // text-to-SQL model call can't be asserted against, and must
        // never make a real, billed API call from the test suite.
        $this->app->bind(GeminiClient::class, function ($app) {
            if ($app->environment(['testing', 'e2e'])) {
                return new FakeGeminiClient;
            }

            $config = config('services.gemini');

            return new GeminiApiClient(
                baseUrl: $config['base_url'],
                apiKey: (string) $config['api_key'],
                model: $config['model'],
                timeoutSeconds: $config['timeout'],
                connectTimeoutSeconds: $config['connect_timeout'],
            );
        });

        // ADR-060 (2026-09-06 "domain lifecycle" addendum, section B) —
        // the one seam to the frontend host that serves an affiliate
        // custom domain's certificate + routing. Bound to the real
        // Vercel implementation only when `services.vercel` is fully
        // configured (Forge prod); everywhere else (local dev, CI, the
        // fast/e2e suites) it's the no-op NullDomainProvider so the whole
        // lifecycle runs without a network call.
        $this->app->bind(AffiliateDomainProvider::class, function () {
            $config = config('services.vercel');

            if (empty($config['token']) || empty($config['team_id']) || empty($config['storefront_project_id'])) {
                return new NullDomainProvider;
            }

            return new VercelDomainProvider(
                token: (string) $config['token'],
                teamId: (string) $config['team_id'],
                projectId: (string) $config['storefront_project_id'],
                baseUrl: $config['base_url'],
                timeoutSeconds: $config['timeout'],
                connectTimeoutSeconds: $config['connect_timeout'],
            );
        });

        // ADR-075 / PR-F build addendum — the Reseller Bot channel's
        // one seam to the self-hosted OpenWA gateway.
        $this->app->bind(OpenWaClient::class, function () {
            $config = config('services.openwa');

            return new OpenWaClient(
                baseUrl: $config['base_url'],
                sessionId: $config['session_id'],
                apiKey: $config['api_key'],
                timeoutSeconds: $config['timeout'],
                connectTimeoutSeconds: $config['connect_timeout'],
            );
        });

        // ADR-060 PR-6 — the GD-driver image manager ImageIngestService
        // uses to re-encode affiliate logo/hero uploads to WebP. GD (not
        // Imagick) matches the gallery's existing footprint; swap here if
        // Imagick's quantizer is ever wanted.
        $this->app->singleton(ImageManager::class, fn () => ImageManager::gd());

        // ADR-007 / FRAUD-4
        $this->app->bind(CheckoutVelocityGuard::class, function () {
            $config = config('fraud.velocity');

            return new CheckoutVelocityGuard(
                threshold: $config['threshold'],
                windowMinutes: $config['window_minutes'],
            );
        });
    }

    public function boot(): void
    {
        // ADR-121: an admin is authenticated by the `web` cookie session
        // only, never a bearer token, so a leftover or stolen admin token
        // can't skip MFA. ADR-148 2026-12-07 addendum: a token without its
        // own `expires_at` lives `sanctum.default_token_minutes` (12 h); one
        // with it (a clipper's 30 days, an impersonation's hour) is judged
        // by it, which Sanctum's `$isValid` already checks.
        Sanctum::authenticateAccessTokensUsing(
            fn ($token, bool $isValid) => $isValid
                && ! $token->tokenable instanceof AdminUser
                && ($token->expires_at !== null || $token->created_at->gt(now()->subMinutes(config('sanctum.default_token_minutes')))),
        );

        // ADR-159 decision 1: a portal sign-in lasts while it is used.
        Event::listen(TokenAuthenticated::class, fn (TokenAuthenticated $event) => PortalSignIn::renew($event->token));

        // ADR-039 decision 7: listens to spatie/laravel-backup's own raw
        // domain events (config/backup.php disables its built-in
        // notification channels) so alerting reaches every current
        // `admin_users` row rather than one static config address.
        Event::listen(BackupHasFailed::class, [LogAndAlertBackupFailure::class, 'handleBackupHasFailed']);
        Event::listen(CleanupHasFailed::class, [LogAndAlertBackupFailure::class, 'handleCleanupHasFailed']);
        // ADR-048 addendum (2026-09-29): Horizon long-wait → email alert,
        // since Horizon's own mail notification can't reach anyone in prod.
        Event::listen(LongWaitDetected::class, [AlertOnLongQueueWait::class, 'handle']);
        // ADR-076 decision 5 — message 2 of the Bot channel's two-stage
        // order messaging. `broadcast()` (OrderObserver) dispatches
        // through the normal event dispatcher too, so this listener
        // fires alongside the Reverb broadcast, not instead of it.
        Event::listen(OrderStatusUpdated::class, [SendResellerBotOrderNotification::class, 'handle']);
        // ADR-084 PR-3 decision 4 — the wallet-order delivery webhook's
        // `order.delivered` / `order.failed` fire from the same seam. Like
        // the Bot listener above, this runs alongside the Reverb broadcast,
        // not instead of it; `ResellerWebhookDispatcher` no-ops unless the
        // order is wallet-owned and its reseller has an active endpoint.
        Event::listen(OrderStatusUpdated::class, [DispatchResellerOrderWebhook::class, 'handle']);
        // ADR-151 decision 8: server-side purchase for owned brands, from the
        // same seam; the dispatcher no-ops for an Affiliate or an unconfigured brand.
        Event::listen(OrderStatusUpdated::class, [DispatchTrackingPurchase::class, 'handle']);

        // ADR-047 decision 1 — broadcasts OrderStatusUpdated whenever
        // payment_status/delivery_status actually changes, replacing
        // storefront's OrderStatusTracker poll. See OrderObserver's own
        // doc comment for why this is a model observer, not a call added
        // to every individual writer.
        Order::observe(OrderObserver::class);
        PriceSyncRun::observe(PriceSyncRunObserver::class);
        BackupRun::observe(BackupRunObserver::class);
        AffiliateSubscription::observe(AffiliateSubscriptionObserver::class);
        AffiliateMembershipTier::observe(AffiliateMembershipTierObserver::class);

        // ADR-156 decision 1: ip, method and route pattern on every request's log lines.
        Event::listen(RouteMatched::class, [AddRequestLogContext::class, 'handle']);

        // ADR-122 — per-task scheduler heartbeat, read by /api/health.
        Event::listen(ScheduledTaskFinished::class, [RecordScheduledTaskHeartbeat::class, 'handleFinished']);
        Event::listen(ScheduledBackgroundTaskFinished::class, [RecordScheduledTaskHeartbeat::class, 'handleBackgroundFinished']);
        Event::listen(ScheduledTaskFailed::class, [RecordScheduledTaskHeartbeat::class, 'handleFailed']);

        // ADR-047 2026-09-28 addendum — see LogFailedBroadcastJob's own
        // doc comment for why this exists.
        Event::listen(JobFailed::class, [LogFailedBroadcastJob::class, 'handle']);

        // ADR-048 addendum: same `web`-session/super_admin gate as
        // HorizonServiceProvider::gate() — Pulse doesn't generate its own
        // service provider, so this is the one place Laravel\Pulse\Http\
        // Middleware\Authorize's `viewPulse` gate can be defined.
        Gate::define('viewPulse', function ($user = null) {
            return $user !== null && $user->is_active && $user->role === 'super_admin';
        });

        // ADR-074 decision 3: the Reseller API docs page is deliberately
        // public — it's meant to be handed to an external reseller's own
        // dev team (same posture as Stripe/GitHub's own API docs), and
        // Scramble's own `api_path` scoping already confines what it
        // documents to `api/reseller/*` — no admin/internal route shape
        // is ever exposed through it.
        //
        // The `$user = null` parameter is load-bearing, not decoration:
        // Scramble's `RestrictedDocsAccess` calls `Gate::allows('viewApiDocs')`
        // with no authenticated user, and Laravel's `callbackAllowsGuests()`
        // returns false for a zero-parameter closure (`! isset($parameters[0])`),
        // so `fn () => true` would 403 every guest — the exact opposite of
        // "public". A nullable/defaulted first param opts the gate into
        // guest evaluation. Same shape as the `viewPulse` gate above.
        Gate::define('viewApiDocs', fn ($user = null) => true);

        // The public Reseller API spec's post-inference adjustments: security
        // scheme, internal-wording scrub, response headers.
        Scramble::extendOpenApi(new ResellerApiOpenApi);
    }
}
