<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Services\Payment\Chip\ChipGateway;
use App\Services\Payment\PaymentEventRouter;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\PaymentGatewayFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * ADR-022's 2026-08-03 addendum, decision 5 — the CHIP webhook entry
 * point, not behind auth:sanctum (the signature check IS the
 * authentication for this route).
 *
 * Thin by design (ADR-022 2026-12-04 addendum, decision 13): verify,
 * parse, then hand the event to the shared PaymentEventRouter with the
 * gateway this URL names. A webhook route's gateway is fixed by its URL,
 * never resolved per request.
 */
class ChipWebhookController extends Controller
{
    private const GATEWAY = ChipGateway::KEY;

    private readonly PaymentGateway $paymentGateway;

    public function __construct(
        PaymentGatewayFactory $gatewayFactory,
        private readonly PaymentEventRouter $router,
    ) {
        $this->paymentGateway = $gatewayFactory->make(self::GATEWAY);
    }

    public function handle(Request $request): JsonResponse
    {
        if (! $this->paymentGateway->verifyWebhookSignature($request)) {
            Log::warning('Rejected CHIP webhook: invalid signature');

            return response()->json(['message' => 'invalid signature'], 401);
        }

        return $this->router->route(self::GATEWAY, $this->paymentGateway->parseWebhookEvent($request->all()));
    }
}
