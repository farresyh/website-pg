<?php

namespace App\Services\Supplier;

use App\Jobs\LogSupplierRequestJob;
use App\Services\CircuitBreaker\CircuitBreaker;
use Illuminate\Http\Client\ConnectionException;

/**
 * Wraps a real SupplierAdapter (e.g. GamevionAdapter) with a
 * per-supplier circuit breaker (ADR-019 addendum,
 * foundation-security.md §6, DASH-2). A decorator, not a change to
 * GamevionAdapter itself, so any current/future SupplierAdapter
 * implementation gets the same protection for free (ADAPT-3).
 *
 * validatePlayer() is deliberately NOT guarded: on this project's one
 * real adapter it throws ValidationNotSupportedException synchronously,
 * with no network call made at all (ADR-005) - there is no "supplier
 * down" failure mode to trip on, so wrapping it would only add a
 * confusing extra branch for no protective value.
 */
final class CircuitBreakingSupplierAdapter implements SupplierAdapter
{
    public function __construct(
        private readonly SupplierAdapter $inner,
        private readonly CircuitBreaker $breaker,
    ) {}

    public function checkBalance(): SupplierResponse
    {
        return $this->guarded(fn () => $this->inner->checkBalance(), 'checkBalance');
    }

    public function listProducts(): SupplierResponse
    {
        return $this->guarded(fn () => $this->inner->listProducts(), 'listProducts');
    }

    public function createOrder(SupplierOrderRequest $request): SupplierResponse
    {
        return $this->guarded(fn () => $this->inner->createOrder($request), 'createOrder', $request->orderId);
    }

    public function checkStatus(SupplierStatusCheckRequest $request): SupplierResponse
    {
        return $this->guarded(fn () => $this->inner->checkStatus($request), 'checkStatus', $request->orderId);
    }

    public function validatePlayer(string $playerId, ?string $serverId): SupplierResponse
    {
        return $this->inner->validatePlayer($playerId, $serverId);
    }

    /**
     * Only a genuine server error (isServerError - HTTP 5xx, "the
     * supplier itself is failing") trips the breaker. A definitive
     * business rejection (4xx - invalid product, insufficient balance,
     * a duplicate-reference 409) is treated as a health signal too:
     * the supplier is clearly up and gave a coherent answer, so it
     * resets the failure count exactly like a real success would.
     * Without this split, three ordinary "insufficient balance" orders
     * in a row would wrongly block every other order/game on a
     * perfectly healthy supplier.
     */
    private function guarded(callable $call, string $callType, ?int $orderId = null): SupplierResponse
    {
        if ($this->breaker->isOpen()) {
            // ADR-051 decision 3 — a synthetic row, not a real HTTP
            // transfer, so this bypasses SupplierRequestLogger's
            // on_stats hook entirely (there's no request to attach it
            // to) and dispatches the write job directly.
            LogSupplierRequestJob::dispatch([
                'slug' => $this->breaker->name(),
                'call_type' => $callType,
                'order_id' => $orderId,
                'method' => null,
                'url' => null,
                'status_code' => null,
                'outcome' => 'skipped_breaker_open',
                'duration_ms' => null,
                'request_payload' => null,
                'response_payload' => null,
                'error_message' => 'Circuit breaker open — call was never sent.',
            ]);

            return SupplierResponse::failure(
                'CIRCUIT_OPEN',
                'Supplier circuit breaker is open - too many recent failures, calls are paused for a cooldown window.',
                // 2026-09-28 audit finding M-3: the call was never
                // sent, so we genuinely don't know what would have
                // happened — resendUnsafeWithSameReference: true (never
                // outcomeConfirmedFailed) routes this to NeedsReview
                // instead of a confirmed Failed at every call site that
                // branches on these two flags.
                resendUnsafeWithSameReference: true,
            );
        }

        // 2026-09-29 audit K-3: a timeout/refused connection is thrown,
        // never returned as an isServerError response — count it too, or
        // a supplier that only hangs never trips the breaker. Rethrown
        // unchanged: callers (M-1's reference persistence) rely on it.
        // listProducts excluded: the heavy catalog pull times out routinely
        // (prod: 109 Digiflazz timeouts by 2026-09-29, clustered by
        // SyncSupplierPricesJob's own retries) without the order path
        // being down — counting it would pause real orders for nothing.
        //
        // Item 130 (ADR-069 2026-10-23 addendum): checkBalance is a read
        // outside any order, so it gets the failure as a response instead.
        // Every caller (daily refresh, Refresh Balance, credential probe,
        // Developer Tools) already handles a failed response; a throw aborted
        // the daily sweep and 500'd the admin actions.
        //
        // ADR-083 2026-12-04 addendum, decision 11: checkBalance never moves
        // the breaker, failed or successful. Read hourly outside any order,
        // a success would reset a breaker that order calls are tripping.
        try {
            $response = $call();
        } catch (ConnectionException $e) {
            if ($callType === 'checkBalance') {
                return SupplierResponse::failure('CONNECTION_FAILED', $e->getMessage(), isServerError: true);
            }

            if ($callType !== 'listProducts') {
                $this->breaker->recordFailure();
            }

            throw $e;
        }

        if ($callType === 'checkBalance') {
            return $response;
        }

        if ($response->isServerError) {
            $this->breaker->recordFailure();
        } else {
            $this->breaker->recordSuccess();
        }

        return $response;
    }
}
