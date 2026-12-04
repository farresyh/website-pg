<?php

namespace Tests\Feature\Services\Supplier;

use App\Jobs\LogSupplierRequestJob;
use App\Services\CircuitBreaker\CircuitBreaker;
use App\Services\Supplier\CircuitBreakingSupplierAdapter;
use App\Services\Supplier\SupplierAdapter;
use App\Services\Supplier\SupplierOrderRequest;
use App\Services\Supplier\SupplierResponse;
use App\Services\Supplier\SupplierStatusCheckRequest;
use App\Services\Supplier\ValidationNotSupportedException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CircuitBreakingSupplierAdapterTest extends TestCase
{
    /**
     * ADR-051: an open breaker now dispatches LogSupplierRequestJob
     * (ShouldQueue) directly — see GamevionAdapterTest's own copy of
     * this note for why Queue::fake() is needed here.
     */
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    /**
     * Real in-test fake, not a mock - same convention as
     * OrderFulfillmentServiceTest/CheckoutControllerTest: queues up
     * canned responses, records how many times it was actually called.
     */
    private function fakeInner(array $responses): SupplierAdapter
    {
        return new class($responses) implements SupplierAdapter
        {
            public int $calls = 0;

            public function __construct(private array $responses) {}

            public function checkBalance(): SupplierResponse
            {
                $this->calls++;
                $next = array_shift($this->responses);

                if ($next instanceof \Throwable) {
                    throw $next;
                }

                return $next;
            }

            public function listProducts(): SupplierResponse
            {
                return $this->checkBalance();
            }

            public function createOrder(SupplierOrderRequest $request): SupplierResponse
            {
                return $this->checkBalance();
            }

            public function checkStatus(SupplierStatusCheckRequest $request): SupplierResponse
            {
                return $this->checkBalance();
            }

            public function validatePlayer(string $playerId, ?string $serverId): SupplierResponse
            {
                throw new ValidationNotSupportedException('no validator');
            }
        };
    }

    public function test_passes_through_a_successful_call_and_the_circuit_stays_closed(): void
    {
        $inner = $this->fakeInner([SupplierResponse::success(['ok' => true])]);
        $breaker = new CircuitBreaker('test-'.uniqid(), failureThreshold: 3, cooldownSeconds: 60);
        $adapter = new CircuitBreakingSupplierAdapter($inner, $breaker);

        $response = $adapter->checkStatus(new SupplierStatusCheckRequest('REF-1'));

        $this->assertTrue($response->success);
        $this->assertFalse($breaker->isOpen());
    }

    public function test_a_business_rejection_does_not_trip_the_breaker(): void
    {
        $inner = $this->fakeInner([
            SupplierResponse::failure('422', 'invalid product code'),
            SupplierResponse::failure('422', 'invalid product code'),
            SupplierResponse::failure('422', 'invalid product code'),
        ]);
        $breaker = new CircuitBreaker('test-'.uniqid(), failureThreshold: 3, cooldownSeconds: 60);
        $adapter = new CircuitBreakingSupplierAdapter($inner, $breaker);

        $adapter->checkStatus(new SupplierStatusCheckRequest('REF-1'));
        $adapter->checkStatus(new SupplierStatusCheckRequest('REF-1'));
        $adapter->checkStatus(new SupplierStatusCheckRequest('REF-1'));

        $this->assertFalse($breaker->isOpen());
    }

    public function test_repeated_server_errors_trip_the_breaker(): void
    {
        $inner = $this->fakeInner([
            SupplierResponse::failure('500', 'server error', isServerError: true),
            SupplierResponse::failure('500', 'server error', isServerError: true),
            SupplierResponse::failure('500', 'server error', isServerError: true),
        ]);
        $breaker = new CircuitBreaker('test-'.uniqid(), failureThreshold: 3, cooldownSeconds: 60);
        $adapter = new CircuitBreakingSupplierAdapter($inner, $breaker);

        $adapter->checkStatus(new SupplierStatusCheckRequest('REF-1'));
        $adapter->checkStatus(new SupplierStatusCheckRequest('REF-1'));
        $adapter->checkStatus(new SupplierStatusCheckRequest('REF-1'));

        $this->assertTrue($breaker->isOpen());
    }

    /**
     * 2026-09-29 audit K-3: a timeout surfaces as a thrown
     * ConnectionException, never a returned isServerError response — it
     * must count as a failure too, or a supplier that only hangs never
     * trips the breaker.
     */
    public function test_repeated_connection_timeouts_trip_the_breaker(): void
    {
        $inner = $this->fakeInner([
            new ConnectionException('cURL error 28: timed out'),
            new ConnectionException('cURL error 28: timed out'),
            new ConnectionException('cURL error 28: timed out'),
        ]);
        $breaker = new CircuitBreaker('test-'.uniqid(), failureThreshold: 3, cooldownSeconds: 60);
        $adapter = new CircuitBreakingSupplierAdapter($inner, $breaker);

        $calls = [
            fn () => $adapter->createOrder(new SupplierOrderRequest('P1', 'REF-1', '123')),
            fn () => $adapter->checkStatus(new SupplierStatusCheckRequest('REF-1')),
            fn () => $adapter->checkStatus(new SupplierStatusCheckRequest('REF-2')),
        ];

        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('ConnectionException should propagate from an order-path call');
            } catch (ConnectionException) {
            }
        }

        $this->assertTrue($breaker->isOpen());
    }

    /**
     * Item 130 (ADR-069 2026-10-23 addendum): a balance read is never part
     * of an order, so a refused connection comes back as a failed response
     * instead of a throw. ADR-083 2026-12-04 addendum, decision 11: it never
     * moves the breaker either, failed or successful.
     */
    public function test_a_balance_check_connection_failure_is_returned_and_never_counted(): void
    {
        $inner = $this->fakeInner([
            new ConnectionException('cURL error 7: Failed to connect'),
            new ConnectionException('cURL error 7: Failed to connect'),
        ]);
        $breaker = new CircuitBreaker('test-'.uniqid(), failureThreshold: 2, cooldownSeconds: 60);
        $adapter = new CircuitBreakingSupplierAdapter($inner, $breaker);

        $response = $adapter->checkBalance();
        $adapter->checkBalance();

        $this->assertFalse($response->success);
        $this->assertSame('CONNECTION_FAILED', $response->errorCode);
        $this->assertStringContainsString('cURL error 7', $response->errorMessage);
        $this->assertFalse($breaker->isOpen());
    }

    /** Decision 11: an hourly successful balance read must not heal a breaker that order calls are tripping. */
    public function test_a_successful_balance_check_does_not_reset_order_failures(): void
    {
        $inner = $this->fakeInner([
            SupplierResponse::failure('500', 'server error', isServerError: true),
            SupplierResponse::success(['balance' => 100]),
            SupplierResponse::failure('500', 'server error', isServerError: true),
        ]);
        $breaker = new CircuitBreaker('test-'.uniqid(), failureThreshold: 2, cooldownSeconds: 60);
        $adapter = new CircuitBreakingSupplierAdapter($inner, $breaker);

        $adapter->checkStatus(new SupplierStatusCheckRequest('REF-1'));
        $adapter->checkBalance();
        $adapter->checkStatus(new SupplierStatusCheckRequest('REF-2'));

        $this->assertTrue($breaker->isOpen());
    }

    /** Decision 11: repeated server errors on balance reads never open the breaker that pauses orders. */
    public function test_balance_check_server_errors_do_not_trip_the_breaker(): void
    {
        $inner = $this->fakeInner(array_fill(0, 3, SupplierResponse::failure('500', 'server error', isServerError: true)));
        $breaker = new CircuitBreaker('test-'.uniqid(), failureThreshold: 2, cooldownSeconds: 60);
        $adapter = new CircuitBreakingSupplierAdapter($inner, $breaker);

        foreach (range(1, 3) as $_) {
            $adapter->checkBalance();
        }

        $this->assertFalse($breaker->isOpen());
    }

    /**
     * Prod data (2026-09-29): listProducts (the heavy catalog pull) times
     * out routinely and clusters under SyncSupplierPricesJob's own retries
     * — counting it would pause real order calls for no order-path reason.
     */
    public function test_catalog_timeouts_do_not_trip_the_breaker(): void
    {
        $inner = $this->fakeInner(array_fill(0, 3, new ConnectionException('cURL error 28: timed out')));
        $breaker = new CircuitBreaker('test-'.uniqid(), failureThreshold: 3, cooldownSeconds: 60);
        $adapter = new CircuitBreakingSupplierAdapter($inner, $breaker);

        foreach (range(1, 3) as $_) {
            try {
                $adapter->listProducts();
            } catch (ConnectionException) {
            }
        }

        $this->assertFalse($breaker->isOpen());
    }

    public function test_an_open_circuit_short_circuits_without_calling_the_inner_adapter(): void
    {
        $inner = $this->fakeInner([
            SupplierResponse::failure('500', 'server error', isServerError: true),
            SupplierResponse::success(['ok' => true]),
        ]);
        $breaker = new CircuitBreaker('test-'.uniqid(), failureThreshold: 1, cooldownSeconds: 60);
        $adapter = new CircuitBreakingSupplierAdapter($inner, $breaker);

        $adapter->checkStatus(new SupplierStatusCheckRequest('REF-1'));
        $this->assertTrue($breaker->isOpen());

        $response = $adapter->checkStatus(new SupplierStatusCheckRequest('REF-1'));

        $this->assertFalse($response->success);
        $this->assertSame('CIRCUIT_OPEN', $response->errorCode);
        $this->assertSame(1, $inner->calls);

        // 2026-09-28 audit finding M-3: the call was never sent, so
        // whatever the caller was trying to do (create/check an order)
        // is genuinely unknown, never a confirmed rejection — must
        // route to NeedsReview, not a confirmed Failed.
        $this->assertTrue($response->resendUnsafeWithSameReference);
        $this->assertFalse($response->outcomeConfirmedFailed);

        // ADR-051 decision 3 — the skipped call still gets a synthetic
        // request-log row, distinct from a real HTTP failure.
        Queue::assertPushed(LogSupplierRequestJob::class, fn ($job) => $job->entry()['slug'] === $breaker->name()
            && $job->entry()['call_type'] === 'checkStatus'
            && $job->entry()['outcome'] === 'skipped_breaker_open');
    }

    public function test_recovers_after_the_cooldown_elapses(): void
    {
        $inner = $this->fakeInner([
            SupplierResponse::failure('500', 'server error', isServerError: true),
            SupplierResponse::success(['ok' => true]),
        ]);
        $breaker = new CircuitBreaker('test-'.uniqid(), failureThreshold: 1, cooldownSeconds: 30);
        $adapter = new CircuitBreakingSupplierAdapter($inner, $breaker);

        $adapter->checkStatus(new SupplierStatusCheckRequest('REF-1'));
        $this->assertTrue($breaker->isOpen());

        $this->travel(31)->seconds();

        $response = $adapter->checkStatus(new SupplierStatusCheckRequest('REF-1'));

        $this->assertTrue($response->success);
        $this->assertFalse($breaker->isOpen());
    }

    public function test_validate_player_is_never_guarded_by_the_breaker(): void
    {
        $inner = $this->fakeInner([]);
        $breaker = new CircuitBreaker('test-'.uniqid(), failureThreshold: 1, cooldownSeconds: 60);
        $adapter = new CircuitBreakingSupplierAdapter($inner, $breaker);

        $this->expectException(ValidationNotSupportedException::class);

        $adapter->validatePlayer('123', null);
    }
}
