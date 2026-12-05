<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\HitPay\HitPayGateway;
use App\Services\Payment\PaymentEventRouter;
use App\Services\Payment\PaymentGatewayFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * HitPay's registered event webhook (ADR-022 2026-12-04 addendum,
 * decision 10): verify, parse, route, like CHIP's. It acts on a paid
 * payment request or a succeeded charge only; anything else answers 200
 * "ignored" (failures come from the 15-minute poll).
 */
class HitPayWebhookController extends Controller
{
    public function __construct(
        private readonly PaymentGatewayFactory $gateways,
        private readonly PaymentEventRouter $router,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $gateway = $this->gateways->make(HitPayGateway::KEY);

        if (! $gateway->verifyWebhookSignature($request)) {
            Log::warning('Rejected HitPay webhook: invalid signature', ['object' => $request->header('Hitpay-Event-Object')]);

            return response()->json(['message' => 'invalid signature'], 401);
        }

        $event = $gateway->parseWebhookEvent($request->json()->all());

        if ($event->status !== PaymentStatus::Paid) {
            return response()->json(['message' => 'ignored']);
        }

        return $this->router->route(HitPayGateway::KEY, $event);
    }
}
