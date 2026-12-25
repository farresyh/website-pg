<?php

namespace App\Providers;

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
use Illuminate\Support\ServiceProvider;

/**
 * The payment gateways, their payout sources and credential declarations.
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
class PaymentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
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

        $this->app->bind(PaymentGateway::class, fn ($app) => $app->make('payment-gateway.chip'));
    }
}
