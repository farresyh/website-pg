<?php

namespace App\Services\Supplier;

use App\Models\Order;
use App\Models\Supplier;
use App\Services\Sandbox\SandboxSupplierAdapter;
use App\Services\Supplier\Digiflazz\DigiflazzAdapter;
use Illuminate\Contracts\Container\Container;

/**
 * Resolves a SupplierAdapter implementation by supplier **driver** — the
 * supplier-side mirror of PaymentGatewayFactory (ADR-031). ADR-125
 * decision 1: the binding key is `supplier-adapter.<driver>`; an API
 * supplier's driver equals its slug, and every manual supplier shares
 * `manual`. An unbound driver throws rather than silently falling back,
 * since that would misroute a real order to the wrong supplier.
 *
 * Resolves through the container rather than constructing adapters
 * directly, so tests can rebind a single fake per driver and have this
 * factory pick it up uniformly (see PaymentGatewayFactoryTest's own
 * precedent).
 */
final class SupplierAdapterFactory
{
    /** Where the sandbox puts the simulated supplier its test orders are sent to. */
    public const SANDBOX_BINDING = 'sandbox-supplier-adapter';

    public function __construct(private readonly Container $container) {}

    public function for(Supplier $supplier): SupplierAdapter
    {
        return $this->make($supplier->driver);
    }

    /**
     * The adapter an ORDER is sent or checked with: the one place that keeps
     * a test order away from a real supplier (ADR-018 2026-12-27 addendum).
     * It gets the simulated supplier of its stored scenario (ADR-160), the
     * same one in every process, or an exception when it has none.
     * Delivery code asks here, never for().
     */
    public function forOrder(Order $order, Supplier $supplier): SupplierAdapter
    {
        if (! $order->is_test) {
            return $this->for($supplier);
        }

        if ($this->container->bound(self::SANDBOX_BINDING)) {
            return $this->container->make(self::SANDBOX_BINDING);
        }

        $scenario = $order->sandbox?->scenario
            ?? throw new UnsupportedSupplierException("Order #{$order->id} is a test order with no scenario: it is never sent to a real supplier.");

        return new SandboxSupplierAdapter($order, $scenario);
    }

    public function make(string $driver): SupplierAdapter
    {
        $key = "supplier-adapter.{$driver}";

        if (! $this->container->bound($key)) {
            throw new UnsupportedSupplierException(
                "No SupplierAdapter implementation for driver: {$driver}",
            );
        }

        return $this->container->make($key);
    }

    /**
     * ADR-102 addendum (2026-09-29): suppliers whose re-submit of the SAME
     * reference replays the stored outcome instead of creating a second
     * transaction — Digiflazz's own checkStatus() *is* that re-submit;
     * Gamevion's reads `GET /api/orders/{client_ref}` first and posts the
     * same `client_ref` only on a 404 (ADR-137 decision 13). For these, an
     * ambiguous outcome is safely auto-polled (Pending) rather than handed
     * to an admin (NeedsReview). A protocol fact per supplier, not a
     * business setting.
     */
    private const RESUBMIT_REPLAYS_OUTCOME = ['digiflazz', 'gamevion'];

    public static function resubmitReplaysOutcome(?Supplier $supplier): bool
    {
        return $supplier !== null && in_array($supplier->driver, self::RESUBMIT_REPLAYS_OUTCOME, true);
    }

    /**
     * Whether an unknown outcome of this order may be polled. Never for a
     * test order: no supplier holds its reference, so the poll would be a
     * first submit, a real purchase (ADR-018 2026-12-27 addendum).
     */
    public static function canPollOutcome(Order $order, ?Supplier $supplier): bool
    {
        return ! $order->is_test && self::resubmitReplaysOutcome($supplier);
    }

    /**
     * ADR-147 decision 9: a confirmed Gagal whose code means "this seller or
     * product is unavailable", so another package of the same item may still
     * deliver. Digiflazz only: another supplier's error code is its own
     * string and could collide with these numbers.
     */
    public static function failsOverOn(?Supplier $supplier, ?string $errorCode): bool
    {
        return $supplier?->driver === 'digiflazz'
            && in_array($errorCode, DigiflazzAdapter::SELLER_UNAVAILABLE_RC_CODES, true);
    }

    /** ADR-147 decision 14: Digiflazz's "Sedang Cut Off", the one code a paid order is held for. */
    public static function isScheduledCutoff(?Supplier $supplier, ?string $errorCode): bool
    {
        return $supplier?->driver === 'digiflazz' && $errorCode === DigiflazzAdapter::CUTOFF_RC;
    }

    /**
     * ADR-046 decision 4: the Supplier Management screen's driver
     * dropdown reads this rather than a hardcoded list, so it stays
     * accurate the moment a new supplier gets its own container
     * binding — no separate list to keep in sync (and keeps this
     * factory, not the admin-CRUD layer, as the one place that knows
     * which drivers actually have an implementation).
     *
     * @return list<string>
     */
    public function registeredDrivers(): array
    {
        return collect(array_keys($this->container->getBindings()))
            ->filter(fn (string $key) => str_starts_with($key, 'supplier-adapter.'))
            ->map(fn (string $key) => substr($key, strlen('supplier-adapter.')))
            ->values()
            ->all();
    }
}
