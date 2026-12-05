<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\PaymentEventRouter;
use App\Services\Payment\PaymentGatewayFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * ADR-022 multi-gateway review addendum, decision 10: every payment
 * gateway's webhook, `POST /webhooks/{gateway}`, limited by the route to the
 * factory's declared keys. Not behind auth:sanctum: the gateway's own
 * signature check is the authentication (PAY-1).
 *
 * Thin by design (2026-12-04 addendum, decision 13): verify, parse, then
 * hand the event to the shared PaymentEventRouter with the gateway the URL
 * names. A gateway whose webhook acts on paid events only (HitPay) answers
 * anything else 200 "ignored"; its failures come from the status poll.
 */
class PaymentWebhookController extends Controller
{
    public function __construct(
        private readonly PaymentGatewayFactory $gateways,
        private readonly PaymentEventRouter $router,
    ) {}

    public function handle(Request $request, string $gateway): JsonResponse
    {
        $adapter = $this->gateways->make($gateway);

        if (! $adapter->verifyWebhookSignature($request)) {
            Log::warning('Rejected payment webhook: invalid signature', ['gateway' => $gateway]);

            return response()->json(['message' => 'invalid signature'], 401);
        }

        $event = $adapter->parseWebhookEvent($request->json()->all());

        if ($event->status !== PaymentStatus::Paid && $this->gateways->webhookActsOnPaidOnly($gateway)) {
            return response()->json(['message' => 'ignored']);
        }

        return $this->router->route($gateway, $event);
    }
}
