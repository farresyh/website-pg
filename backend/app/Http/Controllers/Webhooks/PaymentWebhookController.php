<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\PaymentGateway as PaymentGatewayRecord;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\PaymentEventRouter;
use App\Services\Payment\PaymentGatewayFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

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
        private readonly BackupFailureAlerter $alerter,
    ) {}

    public function handle(Request $request, string $gateway): Response
    {
        return $this->gateways->acknowledge($gateway, $request, $this->answer($request, $gateway));
    }

    private function answer(Request $request, string $gateway): JsonResponse
    {
        $adapter = $this->gateways->make($gateway);

        if (! $adapter->verifyWebhookSignature($request)) {
            Log::warning('Rejected payment webhook: invalid signature', ['gateway' => $gateway]);

            return response()->json(['message' => 'invalid signature'], 401);
        }

        // Fiuu addendum, decision 13: Fiuu posts form fields, every other gateway JSON.
        $event = $adapter->parseWebhookEvent($request->isJson() ? $request->json()->all() : $request->request->all());

        if ($event->status !== PaymentStatus::Paid && $this->gateways->webhookActsOnPaidOnly($gateway)) {
            return response()->json(['message' => 'ignored']);
        }

        $response = $this->router->route($gateway, $event);

        if ($event->status === PaymentStatus::Paid && $response->isSuccessful()) {
            // ADR-022 2026-12-11 Curlec addendum, decision 15: the webhook-silence watch reads this.
            // firstOrCreate, never updateOrCreate: an existing row's credentials are not touched.
            PaymentGatewayRecord::query()->firstOrCreate(['gateway_key' => $gateway], ['api_config' => []])
                ->update(['last_paid_webhook_at' => now()]);
        }

        // Decision 14: a gateway that switches its webhook off after failures never sees one
        // for an event that was genuine but matched nothing (or not its amount): we alert instead.
        if (! $response->isSuccessful() && $this->gateways->webhookDisablesAfterFailures($gateway)) {
            $this->alerter->alert(
                'Payment webhook not applied',
                sprintf('A signed %s %s event was not applied (%s): our reference "%s", payment id "%s". Find it in the gateway dashboard: a Middleware Test payment, a payment we did not create, or an amount mismatch to review.', $this->gateways->displayName($gateway), $event->eventType, $response->getData(true)['message'] ?? $response->getStatusCode(), $event->referenceId, $event->paymentRequestId),
                'Payments',
            );

            return response()->json(['message' => 'acknowledged, not applied']);
        }

        return $response;
    }
}
