<?php

namespace App\Http\Controllers\ResellerPortal;

use App\Http\Requests\ResellerPortal\OrderQuoteRequest;
use App\Http\Requests\ResellerPortal\PlaceOrderRequest;
use App\Services\Reseller\PortalOrdering;
use App\Services\Reseller\PortalOrderRefusedException;
use App\Services\Reseller\ResellerPriceList;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** ADR-159 decisions 10 to 17: ordering in the reseller portal. */
class OrderingController extends Controller
{
    public function __construct(
        private readonly PortalOrdering $ordering,
        private readonly ResellerPriceList $priceList,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['open' => PortalOrdering::isOpenFor($this->reseller($request))]);
    }

    /** The same priced list as the Reseller API's; empty for an account with no tier yet. */
    public function catalog(Request $request): JsonResponse
    {
        $reseller = $this->reseller($request);
        abort_unless(PortalOrdering::isOpenFor($reseller), 403);

        return response()->json(['games' => $reseller->reseller_tier_id === null
            ? []
            : $this->priceList->forTier($reseller->reseller_tier_id, (float) $reseller->tier->markup_percent)]);
    }

    public function quote(OrderQuoteRequest $request): JsonResponse
    {
        $data = $request->validated();

        return $this->answer(fn () => response()->json(
            $this->ordering->quote($this->reseller($request), $data['product_code'], $data['player_id'], $data['server_id'] ?? null)
        ));
    }

    public function store(PlaceOrderRequest $request): JsonResponse
    {
        $data = $request->validated();

        return $this->answer(function () use ($request, $data): JsonResponse {
            $result = $this->ordering->place(
                $this->reseller($request),
                $data['product_code'],
                $data['player_id'],
                $data['server_id'] ?? null,
                (int) $data['max_price_sen'],
                $data['idempotency_key'],
                $request->boolean('accept_repeat'),
            );

            return response()->json(['order_number' => $result->order->order_number], $result->wasReplay ? 200 : 201);
        });
    }

    /** @param  Closure(): JsonResponse  $action */
    private function answer(Closure $action): JsonResponse
    {
        try {
            return $action();
        } catch (PortalOrderRefusedException $e) {
            return response()->json(array_filter([
                'code' => $e->errorCode,
                'message' => $e->getMessage(),
                'errors' => $e->field !== null ? [$e->field => [$e->getMessage()]] : null,
                'details' => $e->details ?: null,
            ]), $e->status);
        }
    }
}
