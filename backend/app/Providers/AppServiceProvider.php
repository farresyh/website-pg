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
use App\Models\PlatformSettings;
use App\Models\PriceSyncRun;
use App\Models\Supplier;
use App\Observers\AffiliateMembershipTierObserver;
use App\Observers\AffiliateSubscriptionObserver;
use App\Observers\BackupRunObserver;
use App\Observers\OrderObserver;
use App\Observers\PriceSyncRunObserver;
use App\Services\Affiliate\Domain\AffiliateDomainProvider;
use App\Services\Affiliate\Domain\NullDomainProvider;
use App\Services\Affiliate\Domain\VercelDomainProvider;
use App\Services\CircuitBreaker\CircuitBreaker;
use App\Services\Fraud\CheckoutVelocityGuard;
use App\Services\Llm\ChatModels;
use App\Services\Mail\PlunkProvider;
use App\Services\Mail\ResendProvider;
use App\Services\Mail\TransactionalMailer;
use App\Services\OpenWa\OpenWaClient;
use App\Services\Payment\Chip\ChipCredentialResolver;
use App\Services\Payment\Chip\ChipGateway;
use App\Services\Payment\Curlec\CurlecCredentials;
use App\Services\Payment\Curlec\CurlecGateway;
use App\Services\Payment\Curlec\CurlecPayoutSource;
use App\Services\Payment\Fake\FakePaymentGateway;
use App\Services\Payment\Fiuu\FiuuCredentials;
use App\Services\Payment\Fiuu\FiuuGateway;
use App\Services\Payment\HitPay\HitPayCredentials;
use App\Services\Payment\HitPay\HitPayGateway;
use App\Services\Payment\HitPay\HitPayPayoutSource;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\PaymentGatewayFactory;
use App\Services\PlayerValidation\MlbbPlayerValidator;
use App\Services\PlayerValidation\PlayerValidatorRegistry;
use App\Services\PlayerValidation\Providers\IsanMlbbValidator;
use App\Services\PlayerValidation\Providers\RedxGameValidator;
use App\Services\PlayerValidation\Providers\SynostoreMlbbValidator;
use App\Services\PlayerValidation\Providers\UniplayValidator;
use App\Services\ReportAssistant\Gemini\FakeGeminiClient;
use App\Services\ReportAssistant\Gemini\GeminiApiClient;
use App\Services\ReportAssistant\Gemini\GeminiClient;
use App\Services\Supplier\CircuitBreakingSupplierAdapter;
use App\Services\Supplier\Digiflazz\DigiflazzAdapter;
use App\Services\Supplier\FakeSupplierAdapter;
use App\Services\Supplier\Gamevion\GamevionAdapter;
use App\Services\Supplier\Manual\ManualSupplierAdapter;
use App\Services\Supplier\SupplierAdapter;
use App\Services\Supplier\SupplierAdapterFactory;
use App\Services\Supplier\SupplierConfigSchema;
use App\Services\Supplier\SupplierNotConfiguredException;
use App\Services\Tracking\Ga4MeasurementProtocol;
use App\Services\Tracking\MetaConversionsApi;
use App\Services\Tracking\TikTokEventsApi;
use App\Services\Tracking\TrackingDispatcher;
use App\Support\CurrentAffiliate;
use App\Support\ResellerApiOpenApi;
use App\Support\StorefrontBrand;
use App\Support\StorefrontRegion;
use Dedoc\Scramble\Scramble;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Intervention\Image\ImageManager;
use Laravel\Horizon\Events\LongWaitDetected;
use Laravel\Sanctum\Sanctum;
use Spatie\Backup\Events\BackupHasFailed;
use Spatie\Backup\Events\CleanupHasFailed;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * SupplierAdapter is resolved per-supplier via SupplierAdapterFactory
     * (ADR-031, mirrors PaymentGatewayFactory below) — OrderFulfillmentService
     * looks up the order's own `supplier_id` and asks the factory for
     * the right implementation, rather than one global binding.
     *

     * PaymentGateway is resolved per-channel via PaymentGatewayFactory
     * (see that class + the payment_methods migration's doc comment)
     * rather than one hardcoded binding — CheckoutController looks up
     * the matched PaymentMethod row's `gateway` column and asks the
     * factory for the right implementation. PaymentGateway::class
     * itself is bound to CHIP as the default (ADR-022's 2026-09-01
     * addendum — CHIP is the only gateway now); a webhook controller's
     * route is gateway-specific by URL, not resolved per-request, so
     * PaymentWebhookController still asks the factory for 'chip' explicitly
     * rather than leaning on this default.
     */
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

        // ADR-023 decision #6: the real checkout->fulfillment pipeline
        // runs against a real, separately-booted server process during
        // Playwright E2E (not an in-process PHPUnit `Http::fake()`,
        // which can't reach a different process's HTTP client at all)
        // — so faking Gamevion for E2E has to happen at this container-
        // binding level instead, gated to a dedicated `e2e` environment
        // only. Reuses ADR-018's own FakeSupplierAdapter (already a
        // real, tested SupplierAdapter implementation with zero network
        // calls) rather than inventing a second fake. Always-success:
        // E2E's job is exercising the real UI/pipeline wiring, not
        // supplier failure handling, which PHPUnit's OrderFulfillmentService
        // tests already cover.
        //
        // ADR-031: SupplierAdapter::class's single global binding is
        // replaced by per-supplier `supplier-adapter.<slug>` bindings,
        // resolved through SupplierAdapterFactory (mirrors
        // PaymentGatewayFactory on the payment side) — the e2e branch
        // keeps its original SupplierAdapter::class binding unchanged
        // (decision #3: "stays exactly as it is") and additionally
        // registers the same Fake under `supplier-adapter.e2e-fake-supplier`,
        // the slug E2ESeeder actually gives its Supplier row, since
        // that's the key OrderFulfillmentService now resolves by.
        // ADR-125 decision 1: one adapter for every manual supplier, in every
        // environment — it has no credentials and makes no network call.
        $this->app->bind('supplier-adapter.'.Supplier::DRIVER_MANUAL, fn () => new ManualSupplierAdapter);

        if ($this->app->environment('e2e')) {
            $this->app->bind(SupplierAdapter::class, fn () => new FakeSupplierAdapter(simulateSuccess: true));
            $this->app->bind('supplier-adapter.e2e-fake-supplier', fn () => new FakeSupplierAdapter(simulateSuccess: true));
        } else {
            // ADR-046 decision 2: credentials/mode come from the `gamevion`
            // Supplier row's api_config, not .env. timeout/connect_timeout
            // stay config-based (ADR-046 decision 3). Bound unwrapped too, for
            // the Middleware games picker (ADR-137 2026-11-05 decision 1),
            // which must not count against the order breaker.
            $this->app->bind(GamevionAdapter::class, function () {
                $apiConfig = $this->supplierApiConfig('gamevion');
                $config = config('services.gamevion');
                $proxy = config('services.proxy');

                return new GamevionAdapter(
                    baseUrl: $apiConfig['base_url'],
                    apiKey: (string) $apiConfig['api_key'],
                    proxyUrl: $proxy['enabled'] ? $proxy['url'] : null,
                    timeoutSeconds: $config['timeout'],
                    connectTimeoutSeconds: $config['connect_timeout'],
                    games: array_values((array) ($apiConfig['games'] ?? [])),
                );
            });

            $this->app->bind('supplier-adapter.gamevion', function () {
                $gamevion = $this->app->make(GamevionAdapter::class);

                // ADR-019 addendum, foundation-security.md §6, DASH-2 - a
                // decorator, not a change to GamevionAdapter itself, so any
                // future second supplier gets the same protection for free
                // just by being wrapped the same way at its own binding.
                // ADR-031 consequence ("breaker names must become
                // per-supplier"): satisfied structurally, not by
                // genericizing this closure — each supplier gets its own
                // `supplier-adapter.<slug>` binding with its own literal
                // breaker name matching that slug (see ADR-030's future
                // `supplier-adapter.digiflazz` binding for the second
                // instance of this same shape), so no two suppliers ever
                // share one breaker's failure count.
                $breakerConfig = config('services.circuit_breaker');

                return new CircuitBreakingSupplierAdapter(
                    inner: $gamevion,
                    breaker: new CircuitBreaker(
                        name: 'gamevion',
                        failureThreshold: $breakerConfig['failure_threshold'],
                        cooldownSeconds: $breakerConfig['cooldown_seconds'],
                    ),
                );
            });

            // ADR-030 — same CircuitBreakingSupplierAdapter wrapping
            // shape as 'gamevion' above, its own independent breaker
            // (name 'digiflazz', per ADR-031's consequence note this
            // comment predicted).
            $this->app->bind('supplier-adapter.digiflazz', function () {
                // ADR-046 decision 2 — same cutover as 'gamevion' above.
                $apiConfig = $this->supplierApiConfig('digiflazz');
                $config = config('services.digiflazz');
                $proxy = config('services.proxy');

                $digiflazz = new DigiflazzAdapter(
                    baseUrl: $apiConfig['base_url'],
                    username: (string) $apiConfig['username'],
                    apiKey: (string) $apiConfig['api_key'],
                    testing: (bool) $apiConfig['testing'],
                    customerNoSeparator: (string) $apiConfig['customer_no_separator'],
                    proxyUrl: $proxy['enabled'] ? $proxy['url'] : null,
                    timeoutSeconds: $config['timeout'],
                    connectTimeoutSeconds: $config['connect_timeout'],
                    priceListTimeoutSeconds: $config['price_list_timeout'],
                );

                $breakerConfig = config('services.circuit_breaker');

                return new CircuitBreakingSupplierAdapter(
                    inner: $digiflazz,
                    breaker: new CircuitBreaker(
                        name: 'digiflazz',
                        failureThreshold: $breakerConfig['failure_threshold'],
                        cooldownSeconds: $breakerConfig['cooldown_seconds'],
                    ),
                );
            });
        }

        $this->app->singleton(SupplierAdapterFactory::class);

        $this->app->bind('payment-gateway.chip', function ($app) {
            // ADR-023 decision #6 / ADR-022's 2026-09-01 addendum — the
            // payment layer is faked for e2e the same way the supplier
            // layer is above (CHIP verifies webhooks with an RSA
            // signature the checkout spec cannot forge). Bound under the
            // same key PaymentGatewayFactory and the default binding
            // resolve, so the whole pipeline runs unchanged.
            if ($app->environment('e2e')) {
                return new FakePaymentGateway;
            }

            $config = config('services.chip');

            // ADR-110 PR-C — credentials move to the encrypted
            // `payment_gateways` row; `ChipCredentialResolver` falls
            // back to `config('services.chip')` per-field only while
            // that row is still empty, so this deploy itself can never
            // break checkout regardless of whether the founder has
            // filled in the new `/middleware/payment-gateways` form
            // yet. Once `.env`'s CHIP_SECRET_KEY/CHIP_BRAND_ID are
            // actually removed (the founder's own manual cutover step),
            // this fallback naturally has nothing left to fall back to.
            // The two manual smoke-test commands resolve identically —
            // see `ChipCredentialResolver`'s own doc comment.
            $credentials = $app->make(ChipCredentialResolver::class)->resolve();

            return new ChipGateway(
                baseUrl: $credentials['base_url'],
                secretKey: $credentials['secret_key'],
                brandId: $credentials['brand_id'],
                timeoutSeconds: $config['timeout'],
                connectTimeoutSeconds: $config['connect_timeout'],
                webhookPublicKeyTtlSeconds: $config['webhook_public_key_ttl'],
                callbackUrl: $config['callback_url'] ?: null,
            );
        });

        // ADR-022 2026-12-04 addendum: HitPay (Touch 'n Go). Faked for e2e like CHIP.
        $this->app->bind('payment-gateway.hitpay', function ($app) {
            if ($app->environment('e2e')) {
                return new FakePaymentGateway;
            }

            $credentials = $app->make(HitPayCredentials::class)->resolve();

            return new HitPayGateway(
                apiUrl: $credentials['api_url'],
                apiKey: $credentials['api_key'],
                salt: $credentials['salt'],
                timeoutSeconds: config('services.hitpay.timeout'),
                connectTimeoutSeconds: config('services.hitpay.connect_timeout'),
            );
        });

        // ADR-022 2026-12-11 Curlec addendum: Touch 'n Go, GrabPay and Boost. Faked for e2e like the others (decision 22).
        $this->app->bind('payment-gateway.'.CurlecGateway::KEY, function ($app) {
            if ($app->environment('e2e')) {
                return new FakePaymentGateway;
            }

            $credentials = $app->make(CurlecCredentials::class)->resolve();

            return new CurlecGateway(
                apiUrl: $credentials['api_url'],
                keyId: $credentials['key_id'],
                keySecret: $credentials['key_secret'],
                webhookSecret: $credentials['webhook_secret'],
                defaultContact: $credentials['default_contact'],
                timeoutSeconds: config('services.curlec.timeout'),
                connectTimeoutSeconds: config('services.curlec.connect_timeout'),
            );
        });

        // ADR-022 2026-12-19 Fiuu addendum: Touch 'n Go and GrabPay through Seamless. Faked for e2e like the others (decision 22).
        $this->app->bind('payment-gateway.'.FiuuGateway::KEY, function ($app) {
            if ($app->environment('e2e')) {
                return new FakePaymentGateway;
            }

            $credentials = $app->make(FiuuCredentials::class)->resolve();

            return new FiuuGateway(
                apiUrl: $credentials['api_url'],
                merchantId: $credentials['merchant_id'],
                verifyKey: $credentials['verify_key'],
                secretKey: $credentials['secret_key'],
                defaultContact: $credentials['default_contact'],
                timeoutSeconds: config('services.fiuu.timeout'),
                connectTimeoutSeconds: config('services.fiuu.connect_timeout'),
            );
        });

        // ADR-022 2026-12-10 addendum: each "sync" gateway's payouts API, its settlement source. Not in e2e (no network).
        if (! $this->app->environment('e2e')) {
            $this->app->bind('payout-source.hitpay', HitPayPayoutSource::class);
            // ADR-022 2026-12-11 Curlec addendum, decision 17 (PR B): its settlements API.
            $this->app->bind('payout-source.curlec', CurlecPayoutSource::class);
        }

        $this->app->singleton(PaymentGatewayFactory::class);
        // ADR-022 2026-12-04 addendum, decision 18: each gateway's credential declaration.
        $this->app->tag([ChipCredentialResolver::class, HitPayCredentials::class, CurlecCredentials::class, FiuuCredentials::class], 'payment-gateway-credentials');
        // ADR-136 decision 33: one resolver, so a test's fake model sticks.
        $this->app->singleton(ChatModels::class);

        $this->app->bind(PaymentGateway::class, fn ($app) => $app->make('payment-gateway.chip'));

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

        // MLBB's validator chain — isan -> UniPlay -> Synostore (ADR-005 2026-11-16, 2026-12-01
        // addenda; RedxGame left the chain, it 403s our server). Bound under 'player-validator.mlbb'
        // so PlayerValidatorRegistry resolves it like any validator key; the
        // public Game ID Checker reuses it (ADR-123 2026-10-28 addendum).
        $mlbbChain = function () {
            $config = config('services.player_validators');

            return new MlbbPlayerValidator([
                new IsanMlbbValidator(
                    baseUrl: $config['isan']['base_url'],
                    timeoutSeconds: $config['isan']['timeout'],
                ),
                new UniplayValidator(
                    baseUrl: $config['uniplay']['base_url'],
                    timeoutSeconds: $config['uniplay']['timeout'],
                ),
                new SynostoreMlbbValidator(
                    baseUrl: $config['synostore']['base_url'],
                    timeoutSeconds: $config['synostore']['timeout'],
                ),
            ]);
        };
        $this->app->bind('player-validator.mlbb', $mlbbChain);
        // ADR-123 2026-10-28 addendum: the public Game ID Checker shares it.
        $this->app->bind('player-validator.public.mlbb', $mlbbChain);

        // A standalone RedxGame check: its "couldn't verify" is an invalid
        // ID the customer can correct, since no second provider decides.
        $standaloneRedx = function (string $redxGame, bool $regionIsServer) {
            $config = config('services.player_validators.redxgame');

            return new RedxGameValidator(
                baseUrl: $config['base_url'],
                timeoutSeconds: $config['standalone_timeout'],
                game: $redxGame,
                statusFalseMeansInvalid: true,
                regionIsServer: $regionIsServer,
            );
        };

        // Free Fire: RedxGame alone (isan and UniPlay are MLBB-only)
        // (ADR-005 2026-10-16 second addendum). Redx reports the Garena
        // server: Malaysian accounts come back "Singapore".
        // Genshin, HSR, ZZZ: Redx reports the UID's server, checked against
        // the chosen zone by ZoneCheck (ADR-005 2026-10-16 third addendum).
        $redxGames = [
            'freefire' => ['free-fire', false],
            'genshin' => ['genshin-impact', true],
            'hsr' => ['honkai-star-rail', true],
            'zzz' => ['zenless-zone-zero', true],
        ];

        foreach ($redxGames as $key => [$redxGame, $regionIsServer]) {
            $this->app->bind("player-validator.{$key}", fn () => $standaloneRedx($redxGame, $regionIsServer));

            // ADR-123 decision 6: the public Game ID Checker calls RedxGame
            // alone for these. Bound explicitly per key; a key with no
            // public binding has no public family.
            $this->app->bind("player-validator.public.{$key}", fn () => $standaloneRedx($redxGame, $regionIsServer));
        }

        $this->app->singleton(PlayerValidatorRegistry::class);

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

    /**
     * ADR-046 decision 2: the single place both supplier-adapter
     * bindings above read their credentials/mode from — the
     * `Supplier` row's encrypted api_config, replacing the old
     * config('services.<slug>') stopgap. Throws rather than
     * constructing an adapter with null/missing credentials, since
     * that would otherwise fail as an uncaught "Undefined array key"
     * deep inside a real API call (found live, 2026-08-28 — a
     * partially-filled api_config, e.g. only `base_url` saved before
     * `bearer_token`, passed this guard's old empty()-only check and
     * crashed raw instead of surfacing this exception) instead of a
     * clean, catchable failure at resolve-time.
     */
    private function supplierApiConfig(string $slug): array
    {
        $supplier = Supplier::query()->where('slug', $slug)->first();

        if ($supplier === null || empty($supplier->api_config)) {
            throw new SupplierNotConfiguredException(
                "Supplier '{$slug}' has no api_config configured — set it via the Supplier Management screen.",
            );
        }

        $missing = SupplierConfigSchema::missingKeys($slug, $supplier->api_config);

        if ($missing !== []) {
            throw new SupplierNotConfiguredException(
                "Supplier '{$slug}' is missing required config field(s): ".implode(', ', $missing).' — set them via the Supplier Management screen.',
            );
        }

        return $supplier->api_config;
    }

    /**
     * Bootstrap any application services.
     */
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

        // ADR-116 2026-11-03 addendum: OpenWA @lid lookups are WhatsApp contact
        // queries; a steady 20 a minute keeps a burst from looking like a scrape.
        RateLimiter::for('whatsapp-lookup', fn () => Limit::perMinute(20));
        // ADR-022 multi-gateway review, decision 10: one bucket per gateway and IP, as the two routes had.
        RateLimiter::for('payment-webhook', fn (Request $request) => Limit::perMinute(600)->by('webhook-'.$request->route('gateway').'|'.$request->ip()));

        // ADR-027's 2026-08-29 addendum, decision 26: OTP requests are
        // rate-limited per email address (not just per IP, unlike every
        // other `throttle:` route in this app — the abuse case here is
        // spamming one target inbox, which an IP-only bucket wouldn't
        // catch from multiple source IPs).
        // Wave 3 PR-B: plus 10/hour per IP — the email bucket alone let one
        // IP mail-bomb unlimited different inboxes, 3 each.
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

        RateLimiter::for('otp-request', function (Request $request) {
            return [
                Limit::perHour(3)->by('email:'.$request->input('email')),
                Limit::perHour(10)->by('ip:'.$request->ip()),
            ];
        });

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
        RateLimiter::for('reseller-api-orders', fn (Request $request) => Limit::perMinute(60)->by(self::resellerApiBucket($request)));
        RateLimiter::for('reseller-api-reads', fn (Request $request) => Limit::perMinute(120)->by(self::resellerApiBucket($request)));

        // ADR-124 decision 5: reveals of a customer's game login, per admin,
        // limit set in Settings → Customer Login Policy.
        RateLimiter::for('credential-reveal', fn (Request $request) => Limit::perHour(PlatformSettings::current()->credential_reveal_limit_per_hour)
            ->by('admin:'.$request->user()->id));
    }

    private static function resellerApiBucket(Request $request): string
    {
        $reseller = $request->attributes->get('reseller')
            ?? throw new \LogicException('Reseller API limiter ran before EnsureResellerApiKey.');

        return 'reseller:'.$reseller->id;
    }
}
