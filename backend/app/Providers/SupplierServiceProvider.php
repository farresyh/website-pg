<?php

namespace App\Providers;

use App\Models\Supplier;
use App\Services\CircuitBreaker\CircuitBreaker;
use App\Services\Supplier\CircuitBreakingSupplierAdapter;
use App\Services\Supplier\Digiflazz\DigiflazzAdapter;
use App\Services\Supplier\Digiflazz\DigiflazzTestOrders;
use App\Services\Supplier\FakeSupplierAdapter;
use App\Services\Supplier\Gamevion\GamevionAdapter;
use App\Services\Supplier\Manual\ManualSupplierAdapter;
use App\Services\Supplier\SupplierAdapter;
use App\Services\Supplier\SupplierAdapterFactory;
use App\Services\Supplier\SupplierConfigSchema;
use App\Services\Supplier\SupplierNotConfiguredException;
use Illuminate\Support\ServiceProvider;

/**
 * The supplier adapters.
 *
 * SupplierAdapter is resolved per-supplier via SupplierAdapterFactory
 * (ADR-031, mirrors PaymentGatewayFactory) — OrderFulfillmentService
 * looks up the order's own `supplier_id` and asks the factory for
 * the right implementation, rather than one global binding.
 */
class SupplierServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // ADR-125 decision 1: one adapter for every manual supplier, in every
        // environment — it has no credentials and makes no network call.
        $this->app->bind('supplier-adapter.'.Supplier::DRIVER_MANUAL, fn () => new ManualSupplierAdapter);

        // ADR-023 decision #6: the real checkout->fulfillment pipeline
        // runs against a real, separately-booted server process during
        // Playwright E2E (not an in-process PHPUnit `Http::fake()`,
        // which can't reach a different process's HTTP client at all)
        // — so faking Gamevion for E2E has to happen at this container-
        // binding level instead, gated to a dedicated `e2e` environment
        // only: FakeSupplierAdapter, zero network calls. Always-success:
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
        if ($this->app->environment('e2e')) {
            $this->app->bind(SupplierAdapter::class, fn () => new FakeSupplierAdapter);
            $this->app->bind('supplier-adapter.e2e-fake-supplier', fn () => new FakeSupplierAdapter);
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
                $breakerConfig = config('services.circuit_breaker');

                return new CircuitBreakingSupplierAdapter(
                    inner: $this->digiflazzAdapter(),
                    breaker: new CircuitBreaker(
                        name: 'digiflazz',
                        failureThreshold: $breakerConfig['failure_threshold'],
                        cooldownSeconds: $breakerConfig['cooldown_seconds'],
                    ),
                );
            });
        }

        // ADR-054 2026-12-28 addenda: always in testing mode, signed with the
        // development key, and unwrapped, so a test order never counts against
        // the order breaker.
        $this->app->bind(DigiflazzTestOrders::class, function () {
            $testKey = (string) ($this->supplierApiConfig('digiflazz')['test_api_key'] ?? '');

            return new DigiflazzTestOrders($testKey === '' ? null : $this->digiflazzAdapter($testKey));
        });

        $this->app->singleton(SupplierAdapterFactory::class);
    }

    /** ADR-046 decision 2: from the Supplier row. A `$testKey` replaces the real key and forces testing mode. */
    private function digiflazzAdapter(?string $testKey = null): DigiflazzAdapter
    {
        $apiConfig = $this->supplierApiConfig('digiflazz');
        $config = config('services.digiflazz');
        $proxy = config('services.proxy');

        return new DigiflazzAdapter(
            baseUrl: $apiConfig['base_url'],
            username: (string) $apiConfig['username'],
            apiKey: $testKey ?? (string) $apiConfig['api_key'],
            testing: $testKey !== null || (bool) $apiConfig['testing'],
            customerNoSeparator: (string) $apiConfig['customer_no_separator'],
            proxyUrl: $proxy['enabled'] ? $proxy['url'] : null,
            timeoutSeconds: $config['timeout'],
            connectTimeoutSeconds: $config['connect_timeout'],
            priceListTimeoutSeconds: $config['price_list_timeout'],
        );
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
}
