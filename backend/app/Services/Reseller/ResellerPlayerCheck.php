<?php

namespace App\Services\Reseller;

use App\Models\Game;
use App\Models\PlayerRegionMapping;
use App\Models\PlayerValidation;
use App\Services\PlayerValidation\PlayerValidatorRegistry;
use App\Services\PlayerValidation\ProviderUnavailableException;
use App\Services\PlayerValidation\UnsupportedPlayerValidatorException;
use App\Services\PlayerValidation\ZoneCheck;

/**
 * The player ID check a reseller channel runs before it takes money, with its
 * `player_validations` row (ADR-076 decision 8, ADR-093 decision 2): the bot's
 * `.checkid` and `.order`, and the portal (ADR-159). The storefront keeps its
 * own (`PlayerValidationController`), whose states differ.
 */
final class ResellerPlayerCheck
{
    public function __construct(private readonly PlayerValidatorRegistry $validators) {}

    public static function supports(Game $game): bool
    {
        return $game->player_validator_enabled && $game->player_validator_profile_id !== null;
    }

    /**
     * Only for a game `supports()` accepts.
     *
     * @throws ProviderUnavailableException|UnsupportedPlayerValidatorException nothing is known about the ID
     */
    public function check(Game $game, string $playerId, ?string $serverId): ResellerPlayerCheckResult
    {
        $profile = $game->playerValidatorProfile()->firstOrFail();
        $result = $this->validators->resolve($profile->key)->validate($playerId, $serverId);

        // A country mapped to another game: valid ID, but not one this game can
        // top up. No mapping row (not set up) says nothing.
        $wrongRegionGame = null;
        if ($result->valid && $result->countryCode !== null) {
            $mapping = PlayerRegionMapping::query()
                ->where('player_validator_profile_id', $profile->id)
                ->where('country_code', $result->countryCode)
                ->with('game:id,name,reseller_code')
                ->first();

            if ($mapping !== null && $mapping->game_id !== $game->id) {
                $wrongRegionGame = $mapping->game;
            }
        }

        $zoneState = ZoneCheck::state($result, $serverId, $game->zoneOptions());

        PlayerValidation::query()->create([
            'game_id' => $game->id,
            'player_id' => $playerId,
            'server_id' => $serverId,
            'status' => match (true) {
                ! $result->valid => 'invalid',
                $zoneState !== null => $zoneState,
                $wrongRegionGame !== null => 'wrong_region',
                default => 'valid',
            },
            'country_code' => $result->countryCode,
            'nickname' => $result->nickname,
            'provider' => $result->provider,
            'validated_at' => now(),
        ]);

        return new ResellerPlayerCheckResult(
            $result,
            $wrongRegionGame,
            $zoneState === 'wrong_zone',
            ZoneCheck::sellableZone($result, $game->zoneOptions()),
        );
    }
}
