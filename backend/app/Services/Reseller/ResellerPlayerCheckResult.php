<?php

namespace App\Services\Reseller;

use App\Models\Game;
use App\Services\PlayerValidation\PlayerValidationResult;

/** What a reseller channel's player ID check found; each channel words it itself. */
final class ResellerPlayerCheckResult
{
    /**
     * @param  ?Game  $wrongRegionGame  the game that does serve this player's region
     * @param  ?string  $sellableZone  the player's own zone, when this game sells it
     */
    public function __construct(
        public readonly PlayerValidationResult $result,
        public readonly ?Game $wrongRegionGame,
        public readonly bool $wrongZone,
        public readonly ?string $sellableZone,
    ) {}
}
