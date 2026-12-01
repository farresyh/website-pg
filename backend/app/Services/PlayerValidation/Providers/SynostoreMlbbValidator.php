<?php

namespace App\Services\PlayerValidation\Providers;

use App\Services\PlayerValidation\PlayerValidationResult;
use App\Services\PlayerValidation\PlayerValidator;
use App\Services\PlayerValidation\ProviderUnavailableException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * SynoStore's MLBB region lookup (`POST synostore.com/api/mlbb-region`, the
 * call behind its public "check region" form), last in MLBB's chain after
 * isan and UniPlay (ADR-005 2026-12-01 addendum). It answered while both
 * were down (2026-12-01). Unofficial, and a competing Malaysian store: no
 * key, no SLA, and it sees every ID it is sent, so the chain asks it only
 * when no earlier provider settled the answer.
 *
 * Only its explicit "ID tidak dijumpai" is an invalid ID. Anything else that
 * isn't a found player is unavailable.
 */
final class SynostoreMlbbValidator implements PlayerValidator
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly int $timeoutSeconds = 6,
    ) {}

    public function validate(string $playerId, ?string $serverId): PlayerValidationResult
    {
        if ($serverId === null || $serverId === '') {
            return PlayerValidationResult::invalid('synostore');
        }

        try {
            $response = Http::baseUrl($this->baseUrl)
                ->timeout($this->timeoutSeconds)
                ->connectTimeout(3)
                ->acceptJson()
                ->asJson()
                ->post('/api/mlbb-region', ['player_id' => $playerId, 'server_id' => $serverId]);
        } catch (Throwable $e) {
            throw new ProviderUnavailableException('Synostore check request failed: '.$e->getMessage(), 0, $e);
        }

        $ok = $response->json('ok');
        $message = $response->json('message');

        if ($response->status() === 200 && $ok === false && $response->json('unavailable') !== true
            && is_string($message) && str_contains(strtolower($message), 'tidak dijumpai')) {
            return PlayerValidationResult::invalid('synostore');
        }

        $name = $response->json('nickname');

        if (! $response->successful() || $ok !== true || ! is_string($name) || $name === '') {
            throw new ProviderUnavailableException("Synostore check returned HTTP {$response->status()} without a check result");
        }

        $country = $response->json('countryCode');

        return PlayerValidationResult::valid(
            provider: 'synostore',
            nickname: $name,
            countryCode: is_string($country) && strlen($country) === 2 ? strtoupper($country) : null,
        );
    }
}
