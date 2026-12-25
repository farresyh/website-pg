<?php

namespace App\Services\PlayerValidation;

use Illuminate\Contracts\Container\Container;

/**
 * Resolves a PlayerValidator by name, keyed on
 * `player_validator_profiles.key` — mirrors PaymentGatewayFactory's
 * role for `payment_methods.gateway`. Each key is bound in
 * PlayerValidationServiceProvider; another game family with its own region split is
 * added the same way, without touching any existing binding.
 */
final class PlayerValidatorRegistry
{
    /**
     * Single source of truth for which keys have a real bound
     * implementation — StorePlayerValidatorProfileRequest constrains
     * admin-created profiles to this list, so a profile can never be
     * created pointing at a key nothing actually implements (the
     * founder's own concern, 2026-07-25: no visibility into whether a
     * validator was genuinely "plugged in").
     *
     * @var array<string, string> key => human-readable label
     */
    public const AVAILABLE_KEYS = [
        'mlbb' => 'Mobile Legends: Bang Bang',
        'freefire' => 'Free Fire',
        'genshin' => 'Genshin Impact',
        'hsr' => 'Honkai: Star Rail',
        'zzz' => 'Zenless Zone Zero',
    ];

    public function __construct(private readonly Container $container) {}

    public function resolve(string $key): PlayerValidator
    {
        $bindingKey = "player-validator.{$key}";

        if (! $this->container->bound($bindingKey)) {
            throw new UnsupportedPlayerValidatorException("No PlayerValidator implementation for key: {$key}");
        }

        return $this->container->make($bindingKey);
    }

    /**
     * ADR-123 decision 6: the validator the public Game ID Checker may
     * use for this key. Never falls back to resolve(): a chain with a
     * supplier in it must not reach the public page by accident.
     */
    public function resolvePublic(string $key): PlayerValidator
    {
        return $this->resolve("public.{$key}");
    }

    public function hasPublic(string $key): bool
    {
        return $this->container->bound("player-validator.public.{$key}");
    }
}
