<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Shared outbound HTTP(S) proxy, used by any SupplierAdapter whose
    // supplier requires a whitelisted static IP — our local/dev machine
    // has no static IP of its own. Not tied to Gamevion specifically:
    // one proxy host covers every supplier that needs IP whitelisting,
    // since the whitelisted party only cares which IP the request came
    // from, not what else that IP is also used for. Only build a second
    // proxy if a future supplier demands an exclusive/region-specific IP.
    // SUPPLIER_PROXY_URL format: http://user:pass@host:port
    'proxy' => [
        'enabled' => (bool) env('SUPPLIER_PROXY_ENABLED', false),
        'url' => env('SUPPLIER_PROXY_URL'),
    ],

    // Credentials live in the `gamevion` Supplier row's encrypted
    // `api_config` (ADR-046, ADR-137); only the timeouts stay here.
    'gamevion' => [
        // createOrder() runs inside a DB row lock (OrderFulfillmentService)
        // — keep these short so a hung supplier response can't hold that
        // lock open indefinitely. See GamevionAdapter::client().
        'timeout' => (int) env('GAMEVION_TIMEOUT_SECONDS', 10),
        'connect_timeout' => (int) env('GAMEVION_CONNECT_TIMEOUT_SECONDS', 5),
    ],

    // ADR-030 — same temporary env-based stopgap as 'gamevion' above,
    // same reasoning (moves to encrypted Supplier.api_config once a
    // real Digiflazz account exists to configure through the UI).
    'digiflazz' => [
        'base_url' => env('DIGIFLAZZ_BASE_URL', 'https://api.digiflazz.com'),
        'username' => env('DIGIFLAZZ_USERNAME'),
        'api_key' => env('DIGIFLAZZ_API_KEY'),
        // ADR-030 decision 3 — sent per-request only when true, mirrors
        // GAMEVION_SANDBOX's own env-flag pattern.
        'testing' => env('DIGIFLAZZ_TESTING', true),
        // ADR-030 decision 5 — the exact MLBB customer_no format isn't
        // documented publicly; verified live at app:digiflazz-smoke-test
        // once the account/IP whitelist is confirmed. Best-guess default
        // mirrors GamevionAdapter's own playerId|serverId pipe convention.
        'customer_no_separator' => env('DIGIFLAZZ_CUSTOMER_NO_SEPARATOR', '|'),
        'timeout' => (int) env('DIGIFLAZZ_TIMEOUT_SECONDS', 10),
        'connect_timeout' => (int) env('DIGIFLAZZ_CONNECT_TIMEOUT_SECONDS', 5),
        // ADR-069 2026-10-15 addendum (item 99): the full price-list only.
        'price_list_timeout' => (int) env('DIGIFLAZZ_PRICE_LIST_TIMEOUT_SECONDS', 30),
        // ADR-069 decision 3 — the inbound-webhook IP allowlist, a
        // config-driven second gate behind the HMAC signature (which is
        // the primary auth). Digiflazz's API-setup docs name
        // 52.74.250.133; kept editable here so an added Digiflazz IP is
        // a config change, not a deploy. The daily reconcile poll is the
        // backstop if this ever goes stale. Comma-separated in env.
        'webhook_ips' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('DIGIFLAZZ_WEBHOOK_IPS', '52.74.250.133')),
        ))),
    ],

    // ADR-033 — keyless, no API key needed. CurrencyRateService reads
    // this directly (no per-currency-pair adapter, so no AppServiceProvider
    // binding needed the way gamevion/digiflazz's own adapters have one).
    'fx_api' => [
        'base_url' => env('FX_API_BASE_URL', 'https://open.er-api.com/v6/latest'),
        'source' => env('FX_API_SOURCE', 'open.er-api.com'),
        // ADR-033 decision 1 — ~12-24h: the free tier updates once
        // daily, and a same-day cache keeps a single sync run
        // deterministic (every package priced from the same fetch).
        'cache_ttl_seconds' => (int) env('FX_API_CACHE_TTL_SECONDS', 86400),
        'timeout' => (int) env('FX_API_TIMEOUT_SECONDS', 5),
    ],

    // ADR-019 addendum: per-supplier circuit breaker (App\Services\
    // CircuitBreaker\CircuitBreaker) - trips after this many consecutive
    // server-error (5xx) responses, stays open for the cooldown window.
    // Shared across every SupplierAdapter wrapped by
    // CircuitBreakingSupplierAdapter, not just Gamevion.
    'circuit_breaker' => [
        'failure_threshold' => (int) env('SUPPLIER_CIRCUIT_BREAKER_FAILURE_THRESHOLD', 3),
        'cooldown_seconds' => (int) env('SUPPLIER_CIRCUIT_BREAKER_COOLDOWN_SECONDS', 60),
    ],

    /**
     * ADR-022 — CHIP Collect (docs.chip-in.asia). No separate
     * sandbox base URL is documented; CHIP tests using the same
     * production endpoint with test-mode API keys (confirmed against
     * CHIP's own OpenAPI spec, 2026-08-03 — don't assume otherwise).
     * `webhook_public_key_ttl` controls how long ChipGateway caches
     * the RSA public key fetched from `GET /public_key/` before
     * re-fetching (webhook verification, ADR-022 decision 3).
     *
     * `callback_url` is the server-to-server `success_callback` CHIP
     * POSTs a signed Purchase to when a purchase is paid (ADR-022's
     * 2026-09-04 webhook-model addendum: per-purchase `success_callback`,
     * not a portal-registered webhook). Defaults to this app's own
     * `/api/webhooks/chip` route under `APP_URL`; the explicit override
     * exists only for pointing a local tunnel at it during go-live
     * testing without touching `APP_URL`.
     */
    'chip' => [
        'base_url' => env('CHIP_BASE_URL', 'https://gate.chip-in.asia/api/v1'),
        'secret_key' => env('CHIP_SECRET_KEY'),
        'brand_id' => env('CHIP_BRAND_ID'),
        'timeout' => (int) env('CHIP_TIMEOUT_SECONDS', 10),
        'connect_timeout' => (int) env('CHIP_CONNECT_TIMEOUT_SECONDS', 5),
        'webhook_public_key_ttl' => (int) env('CHIP_WEBHOOK_PUBLIC_KEY_TTL_SECONDS', 86400),
        'callback_url' => env('CHIP_CALLBACK_URL', rtrim((string) env('APP_URL'), '/').'/api/webhooks/chip'),
    ],

    // ADR-022 2026-12-04 addendum, decision 18: the `.env` fallback; the
    // Middleware Payment Gateways screen (`payment_gateways`) wins per field.
    'hitpay' => [
        'api_url' => env('HITPAY_API_URL', 'https://api.hit-pay.com'),
        'api_key' => env('HITPAY_API_KEY'),
        'salt' => env('HITPAY_SALT'),
        'timeout' => (int) env('HITPAY_TIMEOUT_SECONDS', 10),
        'connect_timeout' => (int) env('HITPAY_CONNECT_TIMEOUT_SECONDS', 5),
    ],

    // ADR-022 2026-12-11 Curlec addendum: Touch 'n Go, GrabPay and Boost through S2S Redirect.
    // The Middleware row wins per field (decision 20); these fill the rest.
    'curlec' => [
        'api_url' => env('CURLEC_API_URL', 'https://api.razorpay.com'),
        'key_id' => env('CURLEC_KEY_ID'),
        'key_secret' => env('CURLEC_KEY_SECRET'),
        'webhook_secret' => env('CURLEC_WEBHOOK_SECRET'),
        // Decision 7: the contact sent when the customer gave no phone (Membership, the Middleware Test).
        'default_contact' => env('CURLEC_DEFAULT_CONTACT'),
        'timeout' => (int) env('CURLEC_TIMEOUT_SECONDS', 15),
        'connect_timeout' => (int) env('CURLEC_CONNECT_TIMEOUT_SECONDS', 5),
    ],

    // ADR-022 2026-12-19 Fiuu addendum: Touch 'n Go and GrabPay through Seamless, run by our hand-off script.
    // The Middleware row wins per field (decision 20); these fill the rest.
    'fiuu' => [
        'api_url' => env('FIUU_API_URL', 'https://api.fiuu.com'),
        'merchant_id' => env('FIUU_MERCHANT_ID'),
        'verify_key' => env('FIUU_VERIFY_KEY'),
        'secret_key' => env('FIUU_SECRET_KEY'),
        // Decision 7: the contact sent when the customer gave no phone (Membership).
        'default_contact' => env('FIUU_DEFAULT_CONTACT'),
        'timeout' => (int) env('FIUU_TIMEOUT_SECONDS', 15),
        'connect_timeout' => (int) env('FIUU_CONNECT_TIMEOUT_SECONDS', 5),
    ],

    /**
     * ADR-087 — Admin Reports LLM Assistant. Gemini REST API
     * (generativelanguage.googleapis.com), Flash tier per decision 4
     * (reasoning risk on SQL-generation accuracy outweighs Flash-Lite's
     * marginal saving; Pro's cost premium is unjustified for this
     * workload). API key is `.env`-only for now (decision 10) — same
     * storage discipline as `chip.secret_key` above, tracked against
     * the same cross-cutting "payment gateway credential migration"
     * backlog item rather than duplicated here.
     */
    'gemini' => [
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-flash-latest'),
        'timeout' => (int) env('GEMINI_TIMEOUT_SECONDS', 30),
        'connect_timeout' => (int) env('GEMINI_CONNECT_TIMEOUT_SECONDS', 5),
    ],

    /**
     * ADR-136 decisions 12 and 28: the models the customer-support assistant
     * is tested on, with their list prices (US dollars per 1M tokens; output
     * includes thinking). Gemini prices from Google AI Studio's pricing page,
     * 2026-11-03; Claude Haiku 5.5's from Anthropic's list price (prompts up
     * to 100K tokens; ours are far smaller). Run #3 candidates (ADR-136
     * 2026-11-04 addendum): 3.8 Flash dropped, 3.5 Flash-Lite and Haiku added.
     * Gemini uses the key above (paid tier: no training on inputs); Claude
     * uses `anthropic.api_key` (the API does not train on inputs).
     */
    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
    ],

    'cs_assistant' => [
        'timeout' => (int) env('CS_ASSISTANT_TIMEOUT_SECONDS', 30),
        // Every model the assistant may call, with its price. `candidate` = asked in a model test run;
        // the judge (Sonnet, PR 3b) is priced here but never a test candidate.
        'models' => [
            'gemini-3.1-flash-lite' => ['provider' => 'gemini', 'input_usd_per_m' => 0.25, 'output_usd_per_m' => 1.50, 'candidate' => true],
            'gemini-3.5-flash-lite' => ['provider' => 'gemini', 'input_usd_per_m' => 0.30, 'output_usd_per_m' => 2.50, 'candidate' => true],
            'claude-haiku-5-5' => ['provider' => 'anthropic', 'input_usd_per_m' => 0.10, 'output_usd_per_m' => 0.50, 'candidate' => true],
            'claude-sonnet-5-5' => ['provider' => 'anthropic', 'input_usd_per_m' => 2.00, 'output_usd_per_m' => 10.00, 'candidate' => false],
        ],
        // USD to MYR for the daily cost cap only (decision 25); a cap, not accounting.
        'usd_to_myr' => (float) env('CS_ASSISTANT_USD_TO_MYR', 4.5),
    ],

    /**
     * ADR-071 PR2 — the storefront's Next.js `catalog` Data-Cache tag is
     * purged on any catalog/SEO/branding/hero/payment mutation by
     * POSTing to its `/api/revalidate` route (mirroring this backend's
     * own `forgetCache()` discipline one layer up). Both values unset =
     * no-op (local dev, CI, tests): the storefront still self-refreshes
     * on its 60s TTL. `revalidate_url` is the storefront origin +
     * `/api/revalidate`.
     */
    // ADR-140 2026-12-17 addendum (2), decision 8: blank = off. The key is
    // public by design (served at /indexnow-key.txt on the primary brand).
    'indexnow' => [
        'key' => env('INDEXNOW_KEY'),
        'endpoint' => env('INDEXNOW_ENDPOINT', 'https://api.indexnow.org/indexnow'),
    ],

    'next' => [
        'revalidate_url' => env('NEXT_REVALIDATE_URL'),
        'revalidate_secret' => env('NEXT_REVALIDATE_SECRET'),
        'revalidate_timeout' => (int) env('NEXT_REVALIDATE_TIMEOUT_SECONDS', 8),
    ],

    // ADR-151 decision 8: Meta Conversions API. Graph versions expire about
    // two years after release; bump this when Meta announces the end date.
    'meta_capi' => [
        'graph_version' => env('META_CAPI_GRAPH_VERSION', 'v24.0'),
    ],

    // TransactionalMailer (ADR-027 2026-12-19 addendum): Plunk first, Resend
    // as the fallback, one sender for both (decision 5: the ADR-116 link
    // rule reads the sending domain). The domain must be verified in both;
    // pekangame.com is.
    'mail_sender' => [
        'email' => env('MAIL_SENDER_EMAIL', 'noreply@pekangame.com'),
        'name' => env('MAIL_SENDER_NAME', 'PekanGame'),
    ],

    'plunk' => [
        'base_url' => env('PLUNK_BASE_URL', 'https://next-api.useplunk.com'),
        'api_key' => env('PLUNK_API_KEY'),
        'timeout' => (int) env('PLUNK_TIMEOUT_SECONDS', 10),
        'connect_timeout' => (int) env('PLUNK_CONNECT_TIMEOUT_SECONDS', 5),
    ],

    'resend' => [
        'base_url' => env('RESEND_BASE_URL', 'https://api.resend.com'),
        'api_key' => env('RESEND_API_KEY'),
        'timeout' => (int) env('RESEND_TIMEOUT_SECONDS', 10),
        'connect_timeout' => (int) env('RESEND_CONNECT_TIMEOUT_SECONDS', 5),
    ],

    // Unofficial third-party MLBB validators (ADR-005 and its 2026-10-16
    // addendum) — no API keys, since both are public unauthenticated
    // form/JSON endpoints. Short timeouts since
    // MlbbPlayerValidator tries them in sequence synchronously within
    // one storefront request; a slow/hung provider must fail fast so
    // the next one in the chain still gets a chance.
    'player_validators' => [
        // First in MLBB's chain (ADR-005 2026-11-16 addendum). ~0.13s
        // measured from the prod box, 2026-11-16. 3s (was 5s, ADR-005
        // 2026-12-01) so that when isan and UniPlay both time out, Synostore
        // still starts inside MlbbPlayerValidator's 8s deadline.
        'isan' => [
            'base_url' => env('ISAN_MLBB_BASE_URL', 'https://mlbb-api.isan.eu.org'),
            'timeout' => (int) env('ISAN_MLBB_TIMEOUT_SECONDS', 3),
        ],
        // Free Fire, Genshin, HSR, ZZZ only since ADR-005 2026-11-16 (it
        // left MLBB's chain). Typical: ~1.5s cold, ~0.15s repeat.
        'redxgame' => [
            'base_url' => env('REDXGAME_BASE_URL', 'https://redxgame.com'),
            // Games where Redx is the only provider (Free Fire, Genshin,
            // HSR, ZZZ): nothing to fall back to, and an unknown UID took
            // 6.6s on Redx's first lookup (2026-10-16), so a 5s cut-off
            // would turn a typo into "contact support".
            'standalone_timeout' => (int) env('REDXGAME_STANDALONE_TIMEOUT_SECONDS', 10),
        ],
        // MLBB fallback after isan. 3s (was 5s), same reason as isan's.
        'uniplay' => [
            'base_url' => env('UNIPLAY_BASE_URL', 'https://uniplay.id'),
            'timeout' => (int) env('UNIPLAY_TIMEOUT_SECONDS', 3),
        ],
        // Last in MLBB's chain (ADR-005 2026-12-01 addendum). A new ID took
        // ~3s from the prod box (2026-12-01), a repeat ~0.1s.
        'synostore' => [
            'base_url' => env('SYNOSTORE_BASE_URL', 'https://synostore.com'),
            'timeout' => (int) env('SYNOSTORE_TIMEOUT_SECONDS', 6),
        ],
    ],

    // How long a `player_validations` status=valid row (see
    // PlayerValidationController) stays acceptable proof for
    // CheckoutController's server-side re-check. Loose enough that a
    // customer moving through the storefront wizard at normal pace
    // never gets rejected for their own genuine validation going stale.
    // retention_days (ADR-021): a player_validations row is written on
    // every storefront validation attempt, not just completed orders, so
    // it accumulates PII faster than real order volume — 7 days, grilled
    // down from an initial 30-day proposal, is judged enough for a
    // realistic support/troubleshooting window. See
    // PrunePlayerValidationsCommand.
    'player_validation' => [
        'checkout_window_minutes' => (int) env('PLAYER_VALIDATION_CHECKOUT_WINDOW_MINUTES', 30),
        'retention_days' => (int) env('PLAYER_VALIDATION_RETENTION_DAYS', 7),
    ],

    // ADR-123 decision 7: the public Game ID Checker's own protection.
    // The hourly budget caps provider calls across every brand; a cache
    // hit spends none. Cooldown follows a provider failure on this path.
    'player_check' => [
        'hourly_budget' => (int) env('PLAYER_CHECK_HOURLY_BUDGET', 200),
        'cache_minutes' => (int) env('PLAYER_CHECK_CACHE_MINUTES', 10),
        'cooldown_seconds' => (int) env('PLAYER_CHECK_COOLDOWN_SECONDS', 120),
    ],

    // ADR-123 decision 7.2: Cloudflare Turnstile for the Game ID Checker.
    // No secret = the checker refuses every check (fails closed).
    'turnstile' => [
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
        'verify_url' => env('TURNSTILE_VERIFY_URL', 'https://challenges.cloudflare.com/turnstile/v0/siteverify'),
        'timeout' => (int) env('TURNSTILE_TIMEOUT', 5),
    ],

    // ADR-051 decision 7: `validate_player` rows carry the same
    // player-account nickname/ID category player_validation.retention_days
    // above already governs, so they follow that same 7-day window
    // rather than the blanket default — see
    // PruneSupplierRequestLogsCommand.
    'supplier_request_log' => [
        'retention_days' => (int) env('SUPPLIER_REQUEST_LOG_RETENTION_DAYS', 30),
        'validate_player_retention_days' => (int) env('SUPPLIER_REQUEST_LOG_VALIDATE_PLAYER_RETENTION_DAYS', 7),
    ],

    // Same STOREFRONT_URL env var cors.php already reads (may be
    // comma-separated when multiple origins are allowed) — first entry
    // is the canonical origin used to build the per-order redirect URL
    // CHIP sends the customer back to after hosted-page payment. See
    // CheckoutService::requestPayment().
    'storefront' => [
        'url' => explode(',', env('STOREFRONT_URL', 'http://localhost:3001'))[0],

        // ADR-060 (2026-09-06 addendum): the primary affiliate's own
        // storefront hostname(s), comma-separated, lower-case, no scheme
        // or port (e.g. `pekangame.space,www.pekangame.space`). Seeded
        // into `affiliate_domains` by the create-table migration so the
        // `Host` resolver treats our own brand exactly like any other.
        // Empty locally / in CI — the resolver falls back to
        // `Affiliate::primary()` whenever `X-Storefront-Host` is absent.
        'primary_hosts' => array_values(array_filter(array_map(
            fn ($h) => strtolower(trim($h)),
            explode(',', (string) env('STOREFRONT_PRIMARY_HOSTS', '')),
        ))),
    ],

    /*
     * ADR-060 (2026-09-06 "domain lifecycle" addendum, section B/C + J):
     * one `storefront/` Vercel project, many attached custom domains
     * (Pro plan — $0 per domain). `VercelDomainService` uses these to
     * call `projectsAddProjectDomain` / `…GetProjectDomain` /
     * `…VerifyProjectDomain` / `…RemoveProjectDomain`; Vercel issues and
     * auto-renews the per-domain certificate.
     *
     *  - `token` is scoped to the storefront project only (Vercel has no
     *    finer "Domains only" scope). Sits inert in Forge `.env` since
     *    2026-09-07 (wizard step J); this config key is what activates it.
     *  - `connect_cname` is the affiliate-facing CNAME target — a
     *    PLATFORM-owned alias (`connect.pekangame.space`, a DNS-only
     *    CNAME in our Cloudflare zone pointing at the project's Vercel
     *    target). The portal shows the affiliate THIS, never the raw
     *    Vercel target — provider opacity (addendum section C). A chained
     *    CNAME (`shop.acme.com` → `connect.pekangame.space` → Vercel)
     *    verifies fine.
     *  - `apex_a_record` is the ONLY case that leaks a provider signal:
     *    an apex domain on a DNS host with no ALIAS/flattening. `www.` /
     *    `shop.` is the recommended path and stays fully opaque.
     *  - Every value unset (local dev, CI, tests) ⇒ `VercelDomainService`
     *    is bound to a no-op fake (AppServiceProvider) — the lifecycle
     *    logic is still exercised, no network call is made.
     */
    'vercel' => [
        'token' => env('VERCEL_API_TOKEN'),
        'team_id' => env('VERCEL_TEAM_ID'),
        'storefront_project_id' => env('VERCEL_STOREFRONT_PROJECT_ID'),
        'base_url' => env('VERCEL_BASE_URL', 'https://api.vercel.com'),
        'connect_cname' => env('VERCEL_CONNECT_CNAME', 'connect.pekangame.space'),
        'apex_a_record' => env('VERCEL_APEX_A_RECORD', '76.76.21.21'),
        'timeout' => (int) env('VERCEL_TIMEOUT_SECONDS', 10),
        'connect_timeout' => (int) env('VERCEL_CONNECT_TIMEOUT_SECONDS', 5),
        // Stuck-`pending` domains older than this are torn down by
        // `app:sync-affiliate-domain-status` (addendum section G).
        'stuck_pending_days' => (int) env('VERCEL_STUCK_PENDING_DAYS', 14),
    ],

    // ADR-058 (58a) — canonical origin of the reseller portal (ADR-059),
    // used to build the absolute set-password invite link
    // (AffiliateInviteService). Distinct deploy target from the storefront.
    // Key/env var stay "reseller_portal"/RESELLER_PORTAL_URL post-ADR-072:
    // this is the shared reseller/ Next.js app itself (ADR-072 decision 3
    // — both Affiliate and, later, Reseller-wallet accounts log into the
    // same portal), not the renamed Affiliate entity.
    'reseller_portal' => [
        'url' => explode(',', env('RESELLER_PORTAL_URL', 'http://localhost:3002'))[0],
    ],

    // ADR-148 (PekanClip): the clipper site, a third host of the portal app. Links in clipper
    // emails point here.
    'clippers' => [
        'url' => env('CLIPPERS_URL', 'http://clippers.localhost:3002'),
        // ADR-148 G3: shown on the profile ("to close your account, email …") and in the rules.
        'support_email' => env('CLIPPERS_SUPPORT_EMAIL', 'business@pekangame.com'),
    ],

    // ADR-148 PR 7: TikTok Login Kit (the PekanGame Clippers app; Sandbox until App Review) and
    // Google sign-in for clippers. The redirect URIs must match the ones registered with each.
    'tiktok' => [
        'client_key' => env('TIKTOK_CLIENT_KEY'),
        'client_secret' => env('TIKTOK_CLIENT_SECRET'),
        'redirect_uri' => env('TIKTOK_REDIRECT_URI'),
    ],

    'google_signin' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect_uri' => env('GOOGLE_REDIRECT_URI'),
    ],

    // ADR-148 Y2: connecting a YouTube channel, on the same Google client as sign-in (one project
    // for both of Google's reviews). Its redirect URI is registered on that client too.
    'youtube' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect_uri' => env('YOUTUBE_REDIRECT_URI'),
    ],

    // ADR-133: the public reseller application (`/apply`, `/onboard/{token}`), served by the
    // portal app on its own host. Links in the applicant emails point here.
    'onboarding' => [
        'url' => env('ONBOARDING_URL', 'http://onboarding.localhost:3002'),
        'privacy_contact' => env('ONBOARDING_PRIVACY_CONTACT', 'business@pekangame.com'),
    ],

    // How long a customer has to pay when no payment method row says
    // otherwise. Each method sets its own window in Middleware
    // (`payment_methods.payable_minutes`, ADR-022 2026-12-14 second
    // addendum, decision 1); this is the fallback for a channel with no row
    // and for a record written before `payment_expires_at` existed.
    'payment' => [
        'payable_minutes' => (int) env('PAYMENT_PAYABLE_MINUTES', 30),
    ],

    // ADR-021 (PAY-3) — ReconcilePendingPaymentsCommand's own thresholds.
    // The sweep asks the gateway about a payment_status=pending order only
    // once its own `payment_expires_at` has passed (a checkout from 30 seconds
    // ago just hasn't had its webhook arrive yet — not a real gap).
    // flag_after_hours: the fallback safety-net cap — no terminal
    // answer from the gateway after this long means "flag for admin
    // review", never "assume failed", since the gateway state might still
    // be genuinely open (grilled explicitly in ADR-021, not decided by
    // elapsed time alone).
    'payment_reconciliation' => [
        'flag_after_hours' => (int) env('PAYMENT_RECONCILIATION_FLAG_AFTER_HOURS', 24),
    ],

    // ADR-068 decision 10 / S16 — the self-serve membership-subscription
    // equivalent of payment_reconciliation above. A pending
    // membership_checkout_attempts row past its `payment_expires_at`
    // is checked against the gateway; one still not paid after
    // `expire_after_hours` is marked `expired` (abandoned).
    'membership_reconciliation' => [
        'expire_after_hours' => (int) env('MEMBERSHIP_RECONCILIATION_EXPIRE_AFTER_HOURS', 24),
    ],

    // ADR-073 decision 3(a) / PR-G planning addendum decision 9 — the
    // self-serve wallet-top-up equivalent of payment_reconciliation
    // above. Unlike a membership attempt (soft expire_after_hours), a
    // WalletTopupAttempt already carries its own hard expires_at
    // (its payment method's window) — this command's own "expire" branch acts
    // on that column directly, no separate expire-after config needed.
    // pending_after_minutes is shorter than the payable window (a top-up
    // is polled inside its window, not only after it) — long enough
    // that a webhook genuinely just hasn't arrived yet isn't mistaken
    // for stuck.
    'wallet_topup_reconciliation' => [
        'pending_after_minutes' => (int) env('WALLET_TOPUP_RECONCILIATION_PENDING_AFTER_MINUTES', 5),
    ],

    // ADR-026 (ORD-10) — 15 minutes comfortably exceeds FulfillOrderJob's
    // own worst-case retry-exhaustion window (HTTP-layer + job-layer
    // retries combined), so anything still stuck past this point is
    // genuinely ambiguous, not just "still retrying".
    'delivery_reconciliation' => [
        'stale_after_minutes' => (int) env('DELIVERY_RECONCILIATION_STALE_AFTER_MINUTES', 15),

        // ADR-032 decision 6 — defaults for an async supplier's own
        // "don't re-check within N minutes" guard (Digiflazz docs:
        // don't re-call the same transaction within 1 minute).
        // Overridable per-supplier via Supplier.api_config['pending_stale_minutes'].
        'pending_stale_minutes' => (int) env('DELIVERY_RECONCILIATION_PENDING_STALE_MINUTES', 10),

        // Digiflazz docs: never re-submit a ref_id older than 90 days
        // — it creates a NEW transaction rather than checking the old
        // one. A Pending order this old is auto-flagged for manual
        // review instead of polled. Overridable per-supplier via
        // Supplier.api_config['max_reconcile_age_days'].
        'max_reconcile_age_days' => (int) env('DELIVERY_RECONCILIATION_MAX_RECONCILE_AGE_DAYS', 90),

        // ADR-102 addendum (2026-09-29): a Pending order that hasn't moved
        // (updated_at) in this many hours goes to NeedsReview instead of
        // polling for up to max_reconcile_age_days. Overridable per
        // supplier via Supplier.api_config['pending_max_hours'].
        'pending_max_hours' => (int) env('DELIVERY_RECONCILIATION_PENDING_MAX_HOURS', 2),
    ],

    // ADR-096 decision 8 — cooldown for the admin "Check from
    // Supplier"/"Check from Gateway" manual-poll buttons, a cache-based
    // throttle (not a DB column) set after every attempt (success,
    // terminal failure, or error/timeout alike) so a spammed click or a
    // supplier outage never triggers a rapid-fire retry loop. Default
    // matches Digiflazz's own documented "don't re-check within 1
    // minute" limit. Overridable per-supplier via
    // Supplier.api_config['manual_check_cooldown_seconds'] (supplier
    // side only — the gateway side has no override, ADR-096 decision 8).
    'manual_check' => [
        'cooldown_seconds' => (int) env('MANUAL_CHECK_COOLDOWN_SECONDS', 60),
    ],

    // ADR-075 / PR-F build addendum — self-hosted OpenWA (github.com/
    // rmyndharis/OpenWA), one shared WhatsApp session/number for every
    // Reseller Bot-channel account. `engine` is OpenWA's own deployment
    // config (ENGINE_TYPE env var on that process, not read by this app
    // at all) — recorded here only as a comment: baileys first (PR-F
    // build addendum decision 1), whatsapp-web.js later at the
    // founder's own manual review, no automated switch trigger.
    // `webhook_signature_header`/`_algo` confirmed against docs.open-wa.org
    // at actual OpenWA provisioning time, 2026-09-05 (was a best-guess
    // before then, per the same "confirmed once the real account exists"
    // posture `digiflazz.customer_no_separator` above still carries for
    // its own still-unconfirmed field). Real header is `X-OpenWA-Signature`
    // and the value carries an `{algo}=` prefix before the hex digest
    // (`OpenWaWebhookController` builds that same prefix when comparing).
    'openwa' => [
        'base_url' => env('OPENWA_BASE_URL', 'http://127.0.0.1:2785'),
        'session_id' => env('OPENWA_SESSION_ID'),
        'api_key' => env('OPENWA_API_KEY'),
        'webhook_secret' => env('OPENWA_WEBHOOK_SECRET'),
        'webhook_signature_header' => env('OPENWA_WEBHOOK_SIGNATURE_HEADER', 'X-OpenWA-Signature'),
        'webhook_signature_algo' => env('OPENWA_WEBHOOK_SIGNATURE_ALGO', 'sha256'),
        'timeout' => (int) env('OPENWA_TIMEOUT_SECONDS', 10),
        'connect_timeout' => (int) env('OPENWA_CONNECT_TIMEOUT_SECONDS', 5),

        // PR-F build addendum decision 3 — how long an unmatched
        // group's pending-link row survives before app:prune-reseller-
        // whatsapp-pending-links deletes it.
        'pending_link_ttl_hours' => (int) env('OPENWA_PENDING_LINK_TTL_HOURS', 24),

        // PR-F build addendum decision 2 — reseller_bot_command_logs
        // retention, matching player_validations' own PII-adjacent window.
        'command_log_retention_days' => (int) env('OPENWA_COMMAND_LOG_RETENTION_DAYS', 7),

        // ADR-116 — the second session: customer order notifications from
        // the general customer-support number. The key falls back to
        // OPENWA_API_KEY for when the founder widens that key's session
        // scope rather than issuing a second one.
        'cs_session_id' => env('OPENWA_CS_SESSION_ID'),
        'cs_api_key' => env('OPENWA_CS_API_KEY', env('OPENWA_API_KEY')),
        'cs_phone' => env('OPENWA_CS_PHONE'),

        // ADR-116 decision 7 — our side of the pacing (OpenWA's own
        // SEND_PACING is the daily/cold cap). Random gap between two
        // recipients, in seconds. Knobs, not constants: WhatsApp's real
        // thresholds are unpublished.
        'notification_gap_min_seconds' => (int) env('OPENWA_NOTIFICATION_GAP_MIN_SECONDS', 10),
        'notification_gap_max_seconds' => (int) env('OPENWA_NOTIFICATION_GAP_MAX_SECONDS', 30),
    ],

    // ADR-084 PR-4 decision 7 — the Starlight docs site. When set,
    // `/docs/api` + `/docs/api.json` 301-redirect here (RedirectApiDocsToSite).
    // Empty until the Vercel domain is verified — the Scramble UI stays live.
    'docs_site' => [
        'url' => env('DOCS_SITE_URL'),
    ],

];
