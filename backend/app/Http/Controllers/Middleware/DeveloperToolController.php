<?php

namespace App\Http\Controllers\Middleware;

use App\Http\Controllers\Controller;
use App\Http\Requests\Middleware\RunSupplierTestRequest;
use App\Models\Supplier;
use App\Services\Supplier\Digiflazz\DigiflazzTestCase;
use App\Services\Supplier\Digiflazz\DigiflazzTestOrderRefused;
use App\Services\Supplier\Digiflazz\DigiflazzTestOrderResult;
use App\Services\Supplier\Digiflazz\DigiflazzTestOrders;
use App\Services\Supplier\RequestLog\DeveloperTestContext;
use App\Services\Supplier\RequestLog\SupplierRequestPayloadRedactor;
use App\Services\Supplier\SupplierAdapterFactory;
use App\Services\Supplier\SupplierCatalogItem;
use App\Services\Supplier\SupplierConfigSchema;
use App\Services\Supplier\SupplierResponse;
use App\Services\Supplier\UnsupportedSupplierException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * The API tester (ADR-054, 2026-12-28 addendum): is a supplier's connection
 * working, and what does it answer. Super Admin only. It can read, and send
 * Digiflazz's own test order; no call here can place a real one. Every call
 * goes through the real adapter and is in Request Logs as `dev_test_…`.
 */
class DeveloperToolController extends Controller
{
    private const MAX_PRODUCTS = 20;

    /** The suppliers with an API, and what can be tried on each. */
    public function index(): JsonResponse
    {
        return response()->json(['data' => Supplier::query()->apiBacked()->orderBy('name')->get()->map(fn (Supplier $supplier) => [
            'id' => $supplier->id,
            'name' => $supplier->name,
            'is_active' => $supplier->is_active,
            'is_configured' => $this->missingKeys($supplier) === [],
            'has_test_order' => $supplier->driver === 'digiflazz',
        ])]);
    }

    public function run(RunSupplierTestRequest $request, SupplierAdapterFactory $adapters): JsonResponse
    {
        $supplier = Supplier::query()->findOrFail($request->validated('supplier_id'));
        $this->assertTestable($supplier);

        $startedAt = hrtime(true);
        $reference = null;

        try {
            if ($request->validated('call') === 'test_order') {
                $result = $this->testOrder($request, $supplier);
                $reference = $result->reference;
                $response = $result->response;
            } else {
                $adapter = $adapters->for($supplier);
                $response = DeveloperTestContext::runIn(fn () => $request->validated('call') === 'balance' ? $adapter->checkBalance() : $adapter->listProducts());
            }
        } catch (UnsupportedSupplierException $e) {
            throw ValidationException::withMessages(['supplier' => [$e->getMessage()]]);
        } catch (ConnectionException) {
            $response = SupplierResponse::failure('no_answer', 'The supplier did not answer in time.');
        }

        return response()->json([
            'outcome' => $response->outcome->value,
            'duration_ms' => intdiv(hrtime(true) - $startedAt, 1_000_000),
            'reference' => $reference,
            'data' => $this->redact($supplier, $request->validated('call') === 'products' && $response->success
                ? $this->products($response->data ?? [], trim((string) $request->validated('search')))
                : $response->data),
            'error_code' => $response->errorCode,
            'error_message' => $response->errorMessage,
        ]);
    }

    private function testOrder(RunSupplierTestRequest $request, Supplier $supplier): DigiflazzTestOrderResult
    {
        if ($supplier->driver !== 'digiflazz') {
            throw ValidationException::withMessages(['call' => ["{$supplier->name} has no test order."]]);
        }

        try {
            return app(DigiflazzTestOrders::class)->send(DigiflazzTestCase::from($request->validated('case')), $request->validated('reference'));
        } catch (DigiflazzTestOrderRefused $e) {
            throw ValidationException::withMessages(['call' => [$e->getMessage()]]);
        }
    }

    private function assertTestable(Supplier $supplier): void
    {
        $refusal = match (true) {
            // ADR-125 decision 2.
            ! $supplier->isApiBacked() => 'A manual supplier has no API to test.',
            ($missing = $this->missingKeys($supplier)) !== [] => 'This supplier is not fully set up. Missing: '.implode(', ', $missing).'.',
            default => null,
        };

        if ($refusal !== null) {
            throw ValidationException::withMessages(['supplier' => [$refusal]]);
        }
    }

    /** @return list<string> */
    private function missingKeys(Supplier $supplier): array
    {
        return SupplierConfigSchema::missingKeys($supplier->driver, $supplier->api_config ?? []);
    }

    /**
     * A catalog has thousands of rows; the screen gets the matches.
     *
     * @param  list<SupplierCatalogItem>  $items
     * @return array{total: int, matches: int, shown: list<array<string, mixed>>}
     */
    private function products(array $items, string $search): array
    {
        $matches = $search === '' ? $items : array_values(array_filter(
            $items,
            fn (SupplierCatalogItem $item) => mb_stripos("{$item->productRef} {$item->name} {$item->groupLabel}", $search) !== false,
        ));

        return [
            'total' => count($items),
            'matches' => count($matches),
            'shown' => array_map(fn (SupplierCatalogItem $item) => get_object_vars($item), array_slice($matches, 0, self::MAX_PRODUCTS)),
        ];
    }

    /** ADR-054 decision 8: the same masking as the request log. */
    private function redact(Supplier $supplier, mixed $value): mixed
    {
        return is_array($value) ? SupplierRequestPayloadRedactor::redactBody($supplier->driver, $value) : $value;
    }
}
