<?php

namespace App\Http\Controllers\Middleware;

use App\Http\Controllers\Controller;
use App\Http\Requests\Middleware\UpdatePaymentGatewayRequest;
use App\Http\Requests\Middleware\UpdatePaymentGatewaySettlementAlertRequest;
use App\Models\PaymentGateway;
use App\Services\Payment\PaymentGatewayCredentials;
use Illuminate\Http\JsonResponse;

/**
 * ADR-110 PR-C — gateway credentials in the encrypted `payment_gateways`
 * row. ADR-022 2026-12-04 addendum, decision 18: each gateway's adapter
 * declares its fields, which are secret, and its connection probe
 * (PaymentGatewayCredentials); this controller only calls them. No
 * create/delete: the gateway set is the tagged declarations, not
 * admin-defined. A gateway key with none answers 404.
 */
class PaymentGatewayController extends Controller
{
    /** One entry per declared gateway, saved or not, so a new gateway's form exists before its first save. */
    public function index(): JsonResponse
    {
        $rows = PaymentGateway::query()->get()->keyBy('gateway_key');

        $gateways = collect($this->declarations())
            ->sortKeys()
            ->map(fn (PaymentGatewayCredentials $declared, string $key) => $this->present($declared, $rows->get($key) ?? new PaymentGateway(['gateway_key' => $key])))
            ->values();

        return response()->json($gateways);
    }

    /**
     * Upsert semantics: the first save creates the row; every save after
     * merges onto the existing `api_config`, so a blank/omitted secret is
     * never read as "clear it" (ADR-046 decision 3). Only declared fields
     * are stored.
     */
    public function update(UpdatePaymentGatewayRequest $request, string $gatewayKey): JsonResponse
    {
        $declared = $this->declarations()[$gatewayKey] ?? abort(404);
        $fieldKeys = array_column($declared->fields(), 'key');

        $gateway = PaymentGateway::query()->firstOrNew(['gateway_key' => $gatewayKey]);
        $incoming = array_intersect_key($request->validated('api_config'), array_flip($fieldKeys));
        $gateway->api_config = array_merge($gateway->api_config ?? [], $incoming);
        $gateway->save();

        $payload = $this->present($declared, $gateway);
        $payload['connection_probe'] = $declared->probe($gateway->api_config ?? []);

        return response()->json($payload);
    }

    public function updateSettlementAlert(UpdatePaymentGatewaySettlementAlertRequest $request, string $gatewayKey): JsonResponse
    {
        $declared = $this->declarations()[$gatewayKey] ?? abort(404);

        $gateway = PaymentGateway::query()->firstOrNew(['gateway_key' => $gatewayKey]);
        $gateway->api_config ??= [];
        $gateway->settlement_alert_days = $request->integer('settlement_alert_days');
        $gateway->save();

        return response()->json($this->present($declared, $gateway));
    }

    /** @return array<string, PaymentGatewayCredentials> */
    private function declarations(): array
    {
        $declarations = [];
        foreach (app()->tagged('payment-gateway-credentials') as $declared) {
            $declarations[$declared->gatewayKey()] = $declared;
        }

        return $declarations;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(PaymentGatewayCredentials $declared, PaymentGateway $gateway): array
    {
        $config = $gateway->api_config ?? [];
        $fields = $declared->fields();
        $secretKeys = array_column(array_filter($fields, fn (array $f) => $f['secret']), 'key');

        return [
            'gateway_key' => $declared->gatewayKey(),
            'fields' => $fields,
            'has_credentials' => $config !== [],
            'configured_secret_keys' => array_values(array_filter($secretKeys, fn (string $key) => ! empty($config[$key] ?? null))),
            'visible_config' => array_diff_key($config, array_flip($secretKeys)),
            'updated_at' => $gateway->updated_at?->toISOString(),
            'settlement_alert_days' => $gateway->settlement_alert_days ?? PaymentGateway::DEFAULT_SETTLEMENT_ALERT_DAYS,
        ];
    }
}
