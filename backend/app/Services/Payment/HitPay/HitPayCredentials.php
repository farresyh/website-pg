<?php

namespace App\Services\Payment\HitPay;

use App\Models\PaymentGateway;
use App\Services\Payment\PaymentGatewayCredentials;
use App\Services\Pricing\FeeRounding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

/**
 * HitPay's declaration for the Middleware credentials screen and its
 * resolver (ADR-022 2026-12-04 addendum, decision 18): the
 * `payment_gateways` row wins per field, `config('services.hitpay')`
 * (`.env`) fills the rest.
 */
final class HitPayCredentials implements PaymentGatewayCredentials
{
    public function gatewayKey(): string
    {
        return HitPayGateway::KEY;
    }

    public function displayName(): string
    {
        return 'HitPay';
    }

    public function settlementSource(): string
    {
        return 'sync';
    }

    /** HitPay ends a request at its `expires_after` and reports it. */
    public function reportsExpiry(): bool
    {
        return true;
    }

    public function webhookActsOnPaidOnly(): bool
    {
        return true;
    }

    public function webhookDisablesAfterFailures(): bool
    {
        return false;
    }

    /** HitPay: 130 of 130 Touch 'n Go fees on prod (to 2026-12-11) are 1.9% rounded down. */
    public function feeRounding(): FeeRounding
    {
        return FeeRounding::Down;
    }

    public function acknowledge(Request $request, JsonResponse $answer): Response
    {
        return $answer;
    }

    public function fields(): array
    {
        return [
            ['key' => 'api_key', 'label' => 'API Key', 'secret' => true, 'placeholder' => "Use the field's copy button: the field itself shows asterisks"],
            ['key' => 'salt', 'label' => 'Webhook Salt', 'secret' => true, 'placeholder' => 'From Developers → Webhook Endpoints'],
            ['key' => 'api_url', 'label' => 'API URL', 'secret' => false, 'placeholder' => 'https://api.hit-pay.com'],
        ];
    }

    /** `GET /v1/balances`: read-only, and proves the key. */
    public function probe(array $apiConfig): array
    {
        $resolved = $this->resolve($apiConfig);

        if ($resolved['api_key'] === '') {
            return ['connection_ok' => false, 'error' => 'No api_key configured.'];
        }

        $response = Http::baseUrl(rtrim($resolved['api_url'], '/'))
            ->withHeaders(['X-BUSINESS-API-KEY' => $resolved['api_key'], 'X-Requested-With' => 'XMLHttpRequest'])
            ->acceptJson()->timeout(10)->get('/v1/balances');

        return [
            'connection_ok' => $response->successful(),
            'error' => $response->successful() ? null : "HTTP {$response->status()}",
        ];
    }

    /**
     * @param  array<string, string>|null  $apiConfig  a config just saved; null reads the stored row
     * @return array{api_url: string, api_key: string, salt: string}
     */
    public function resolve(?array $apiConfig = null): array
    {
        $config = config('services.hitpay');
        $db = $apiConfig ?? PaymentGateway::query()->where('gateway_key', HitPayGateway::KEY)->first()?->api_config ?? [];

        return [
            'api_url' => (string) (($db['api_url'] ?? null) ?: $config['api_url']),
            'api_key' => (string) (($db['api_key'] ?? null) ?: $config['api_key']),
            'salt' => (string) (($db['salt'] ?? null) ?: $config['salt']),
        ];
    }
}
