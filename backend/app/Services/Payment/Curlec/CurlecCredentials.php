<?php

namespace App\Services\Payment\Curlec;

use App\Models\PaymentGateway;
use App\Services\Payment\PaymentGatewayCredentials;
use App\Services\Pricing\FeeRounding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

/**
 * Curlec's declaration for the Middleware credentials screen and its
 * resolver (ADR-022 2026-12-11 Curlec addendum, decision 20): the
 * `payment_gateways` row wins per field, `config('services.curlec')`
 * (`.env`) fills the rest.
 */
final class CurlecCredentials implements PaymentGatewayCredentials
{
    public function gatewayKey(): string
    {
        return CurlecGateway::KEY;
    }

    public function displayName(): string
    {
        return 'Curlec';
    }

    /** Decision 17: its settlements API (PR B); until then decision 19 blocks a close over its payments. */
    public function settlementSource(): string
    {
        return 'sync';
    }

    /** Decision 10: Curlec never reports an expiry; the payment window decides it. */
    public function reportsExpiry(): bool
    {
        return false;
    }

    public function webhookActsOnPaidOnly(): bool
    {
        return true;
    }

    /** Decision 14: Curlec disables the webhook for the whole account after 24 hours of non-2xx. */
    public function webhookDisablesAfterFailures(): bool
    {
        return true;
    }

    /** Curlec: its first 4 Touch 'n Go fees on prod (2026-12-11) are 1.5% rounded up. */
    public function feeRounding(): FeeRounding
    {
        return FeeRounding::Up;
    }

    public function acknowledge(Request $request, JsonResponse $answer): Response
    {
        return $answer;
    }

    public function fields(): array
    {
        return [
            ['key' => 'key_id', 'label' => 'Key ID', 'secret' => false, 'placeholder' => 'rzp_live_…'],
            ['key' => 'key_secret', 'label' => 'Key Secret', 'secret' => true, 'placeholder' => 'Shown once when the key is generated'],
            ['key' => 'webhook_secret', 'label' => 'Webhook Secret', 'secret' => true, 'placeholder' => 'The secret typed when the webhook was added (not the Key Secret)'],
            ['key' => 'default_contact', 'label' => 'Contact for payments without a phone', 'secret' => false, 'placeholder' => 'The company number, e.g. 60123456789 (Membership has no phone field)'],
            ['key' => 'api_url', 'label' => 'API URL', 'secret' => false, 'placeholder' => 'https://api.razorpay.com'],
        ];
    }

    /** `GET /v1/orders?count=1`: read-only, and proves the Key ID and Key Secret together. */
    public function probe(array $apiConfig): array
    {
        $resolved = $this->resolve($apiConfig);

        if ($resolved['key_id'] === '' || $resolved['key_secret'] === '') {
            return ['connection_ok' => false, 'error' => 'Key ID and Key Secret are required.'];
        }

        $response = Http::baseUrl(rtrim($resolved['api_url'], '/'))
            ->withBasicAuth($resolved['key_id'], $resolved['key_secret'])
            ->acceptJson()->timeout(10)->get('/v1/orders', ['count' => 1]);

        return [
            'connection_ok' => $response->successful(),
            'error' => $response->successful() ? null : "HTTP {$response->status()}",
        ];
    }

    /**
     * @param  array<string, string>|null  $apiConfig  a config just saved; null reads the stored row
     * @return array{api_url: string, key_id: string, key_secret: string, webhook_secret: string, default_contact: string}
     */
    public function resolve(?array $apiConfig = null): array
    {
        $config = config('services.curlec');
        $db = $apiConfig ?? PaymentGateway::query()->where('gateway_key', CurlecGateway::KEY)->first()?->api_config ?? [];
        $pick = fn (string $key) => (string) (($db[$key] ?? null) ?: ($config[$key] ?? ''));

        return [
            'api_url' => $pick('api_url'),
            'key_id' => $pick('key_id'),
            'key_secret' => $pick('key_secret'),
            'webhook_secret' => $pick('webhook_secret'),
            'default_contact' => $pick('default_contact'),
        ];
    }
}
