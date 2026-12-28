<?php

namespace App\Services\Sandbox;

use App\Models\Package;
use App\Models\Reseller;
use App\Services\Ledger\InsufficientBalanceException;
use App\Services\Pricing\OrderPricingResolver;
use Illuminate\Validation\ValidationException;

/**
 * ADR-161: what a test key adds to an order before the same placement a live
 * one goes through: the scenario its player ID plays, and a test balance that can
 * always pay. A partner has nothing to refill; `InsufficientBalance` is how it
 * sees that refusal.
 */
final class PartnerTestOrders
{
    public function __construct(
        private readonly SandboxWallet $wallet,
        private readonly OrderPricingResolver $pricing,
    ) {}

    /**
     * @throws InsufficientBalanceException for the player ID that asks for it
     * @throws ValidationException for a player ID that is not a test one: a test key left in a live shop must not look like it delivers
     */
    public function prepare(Reseller $reseller, Package $package, string $playerId): SandboxScenario
    {
        $player = TestPlayer::tryFrom($playerId)
            ?? throw self::refused('A test key accepts only the test player IDs, from '.TestPlayer::Delivered->value.' to '.TestPlayer::InsufficientBalance->value.'. Use a live key for a real player.');
        $scenario = $player->scenario() ?? throw new InsufficientBalanceException("Test player {$playerId} asks for this refusal.");

        // The partner reads no scenario names, so these are said in the API's own words.
        if ($scenario->refusal((bool) $package->is_combo, isWallet: true) !== null) {
            throw self::refused($package->is_combo
                ? 'This test player ID needs a package that is not made of several parts.'
                : 'This test player ID needs a package made of several parts.');
        }

        // With no tier there is no price, and the placement refuses the order itself.
        if ($reseller->tier !== null) {
            $this->wallet->refillFor($reseller, $this->pricing->resolveResellerWallet(
                $package->cost_price,
                $package->standard_selling_price,
                (float) $reseller->tier->markup_percent,
            )->sellingPriceSen);
        }

        return $scenario;
    }

    private static function refused(string $message): ValidationException
    {
        return ValidationException::withMessages(['player_id' => [$message]]);
    }
}
