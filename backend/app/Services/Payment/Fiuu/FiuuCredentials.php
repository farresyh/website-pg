<?php

namespace App\Services\Payment\Fiuu;

use App\Models\PaymentGateway;
use App\Services\Payment\PaymentGatewayCredentials;
use App\Services\Pricing\FeeRounding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fiuu's declaration for the Middleware credentials screen and its resolver
 * (ADR-022 2026-12-19 Fiuu addendum, decision 20): the `payment_gateways`
 * row wins per field, `config('services.fiuu')` (`.env`) fills the rest.
 */
final class FiuuCredentials implements PaymentGatewayCredentials
{
    public function gatewayKey(): string
    {
        return FiuuGateway::KEY;
    }

    public function displayName(): string
    {
        return 'Fiuu';
    }

    /** Decision 17: its Settlement Report API (PR B); until then the close guard blocks a close over its payments. */
    public function settlementSource(): string
    {
        return 'sync';
    }

    /** Decision 9: Fiuu never reports an expiry; the payment window decides it. */
    public function reportsExpiry(): bool
    {
        return false;
    }

    public function webhookActsOnPaidOnly(): bool
    {
        return true;
    }

    /** Decision 15: Fiuu's retry rule is unconfirmed, so it is treated as one that gives up. */
    public function webhookDisablesAfterFailures(): bool
    {
        return true;
    }

    /** Decision 16: until the first settlement shows Fiuu's rule. */
    public function feeRounding(): FeeRounding
    {
        return FeeRounding::Up;
    }

    /** Decision 14: the callback (`nbcb=1`) must be answered with Fiuu's token, as plain text. */
    public function acknowledge(Request $request, JsonResponse $answer): Response
    {
        return $request->input('nbcb') === '1' && $answer->isSuccessful()
            ? response('CBTOKEN:MPSTATOK', 200, ['Content-Type' => 'text/plain'])
            : $answer;
    }

    public function fields(): array
    {
        return [
            ['key' => 'merchant_id', 'label' => 'Merchant ID', 'secret' => false, 'placeholder' => 'pekangame'],
            ['key' => 'verify_key', 'label' => 'Verify Key', 'secret' => true, 'placeholder' => 'Merchant portal → Transactions → Settings'],
            ['key' => 'secret_key', 'label' => 'Secret Key', 'secret' => true, 'placeholder' => 'The Secret Key, not the Verify Key'],
            ['key' => 'default_contact', 'label' => 'Contact for payments without a phone', 'secret' => false, 'placeholder' => 'The company number, e.g. 60123456789 (Membership has no phone field)'],
            ['key' => 'api_url', 'label' => 'API URL', 'secret' => false, 'placeholder' => 'https://api.fiuu.com'],
        ];
    }

    /** A status query for a made-up order: "not found" proves the Merchant ID and Verify Key together. */
    public function probe(array $apiConfig): array
    {
        $resolved = $this->resolve($apiConfig);

        if ($resolved['merchant_id'] === '' || $resolved['verify_key'] === '' || $resolved['secret_key'] === '') {
            return ['connection_ok' => false, 'error' => 'Merchant ID, Verify Key and Secret Key are required.'];
        }

        $answer = (new FiuuGateway($resolved['api_url'], $resolved['merchant_id'], $resolved['verify_key'], $resolved['secret_key']))->getPayment('channel-test-'.bin2hex(random_bytes(6)));

        return ['connection_ok' => $answer->success, 'error' => $answer->success ? null : "[{$answer->errorCode}] {$answer->errorMessage}"];
    }

    /**
     * @param  array<string, string>|null  $apiConfig  a config just saved; null reads the stored row
     * @return array{api_url: string, merchant_id: string, verify_key: string, secret_key: string, default_contact: string}
     */
    public function resolve(?array $apiConfig = null): array
    {
        $config = config('services.fiuu');
        $db = $apiConfig ?? PaymentGateway::query()->where('gateway_key', FiuuGateway::KEY)->first()?->api_config ?? [];
        $pick = fn (string $key) => (string) (($db[$key] ?? null) ?: ($config[$key] ?? ''));

        return [
            'api_url' => $pick('api_url'),
            'merchant_id' => $pick('merchant_id'),
            'verify_key' => $pick('verify_key'),
            'secret_key' => $pick('secret_key'),
            'default_contact' => $pick('default_contact'),
        ];
    }
}
