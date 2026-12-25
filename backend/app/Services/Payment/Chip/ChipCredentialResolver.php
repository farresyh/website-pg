<?php

namespace App\Services\Payment\Chip;

use App\Models\PaymentGateway;
use App\Services\Payment\PaymentGatewayCredentials;
use App\Services\Pricing\FeeRounding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-110 PR-C — the one place that reads `payment_gateways` (DB,
 * founder-editable via `/middleware/payment-gateways`) with a
 * `config('services.chip')` (`.env`) fallback per-field. Originally
 * inlined into `PaymentServiceProvider`'s `payment-gateway.chip` binding;
 * extracted so the two manual smoke-test commands
 * (`app:chip-smoke-test`, `app:chip-webhook-smoke-test`) resolve
 * credentials identically to real production traffic instead of
 * reading `config('services.chip')` directly — found live: those two
 * commands would have silently broken (empty secret_key) the moment
 * `.env`'s `CHIP_SECRET_KEY`/`CHIP_BRAND_ID` are removed as part of
 * this ADR's own cutover, even though the real checkout/webhook path
 * was already safe.
 *
 * Also CHIP's declaration for the Middleware credentials screen (ADR-022
 * 2026-12-04 addendum, decision 18): its fields and its connection probe.
 */
final class ChipCredentialResolver implements PaymentGatewayCredentials
{
    public function gatewayKey(): string
    {
        return 'chip';
    }

    public function displayName(): string
    {
        return 'CHIP';
    }

    public function settlementSource(): string
    {
        return 'upload';
    }

    /** CHIP ends a purchase at its `due` and reports it. */
    public function reportsExpiry(): bool
    {
        return true;
    }

    public function webhookActsOnPaidOnly(): bool
    {
        return false;
    }

    public function webhookDisablesAfterFailures(): bool
    {
        return false;
    }

    /** CHIP: 840 of 840 DuitNow fees on prod (2026-11-15 to 2026-12-11) are 1% rounded half up. */
    public function feeRounding(): FeeRounding
    {
        return FeeRounding::HalfUp;
    }

    public function acknowledge(Request $request, JsonResponse $answer): Response
    {
        return $answer;
    }

    public function fields(): array
    {
        return [
            ['key' => 'secret_key', 'label' => 'Secret Key', 'secret' => true, 'placeholder' => null],
            ['key' => 'brand_id', 'label' => 'Brand ID', 'secret' => false, 'placeholder' => 'UUID, from portal.chip-in.asia/collect/developers/brands'],
            ['key' => 'base_url', 'label' => 'Base URL', 'secret' => false, 'placeholder' => 'https://gate.chip-in.asia/api/v1'],
        ];
    }

    /**
     * `GET /public_key/`, the endpoint `ChipGateway::fetchPublicKey()` uses
     * for webhook verification, against the config just saved.
     */
    public function probe(array $apiConfig): array
    {
        $baseUrl = $apiConfig['base_url'] ?? config('services.chip.base_url');
        $secretKey = $apiConfig['secret_key'] ?? null;

        if (empty($secretKey)) {
            return ['connection_ok' => false, 'error' => 'No secret_key configured.'];
        }

        $response = Http::baseUrl($baseUrl)->withToken($secretKey)->acceptJson()->timeout(10)->get('/public_key/');

        return [
            'connection_ok' => $response->successful(),
            'error' => $response->successful() ? null : "HTTP {$response->status()}",
        ];
    }

    /**
     * @return array{base_url: string, secret_key: string, brand_id: string}
     */
    public function resolve(): array
    {
        $config = config('services.chip');
        $dbConfig = PaymentGateway::query()->where('gateway_key', 'chip')->first()?->api_config ?? [];

        return [
            'base_url' => $dbConfig['base_url'] ?? $config['base_url'],
            'secret_key' => (string) ($dbConfig['secret_key'] ?? $config['secret_key']),
            'brand_id' => (string) ($dbConfig['brand_id'] ?? $config['brand_id']),
        ];
    }
}
