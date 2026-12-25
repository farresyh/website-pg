<?php

namespace App\Providers;

use App\Services\PlayerValidation\MlbbPlayerValidator;
use App\Services\PlayerValidation\PlayerValidatorRegistry;
use App\Services\PlayerValidation\Providers\IsanMlbbValidator;
use App\Services\PlayerValidation\Providers\RedxGameValidator;
use App\Services\PlayerValidation\Providers\SynostoreMlbbValidator;
use App\Services\PlayerValidation\Providers\UniplayValidator;
use Illuminate\Support\ServiceProvider;

/**
 * The player ID validators, for checkout and for the public Game ID Checker.
 */
class PlayerValidationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // MLBB's validator chain — isan -> UniPlay -> Synostore (ADR-005 2026-11-16, 2026-12-01
        // addenda; RedxGame left the chain, it 403s our server). Bound under 'player-validator.mlbb'
        // so PlayerValidatorRegistry resolves it like any validator key; the
        // public Game ID Checker reuses it (ADR-123 2026-10-28 addendum).
        $mlbbChain = function () {
            $config = config('services.player_validators');

            return new MlbbPlayerValidator([
                new IsanMlbbValidator(
                    baseUrl: $config['isan']['base_url'],
                    timeoutSeconds: $config['isan']['timeout'],
                ),
                new UniplayValidator(
                    baseUrl: $config['uniplay']['base_url'],
                    timeoutSeconds: $config['uniplay']['timeout'],
                ),
                new SynostoreMlbbValidator(
                    baseUrl: $config['synostore']['base_url'],
                    timeoutSeconds: $config['synostore']['timeout'],
                ),
            ]);
        };
        $this->app->bind('player-validator.mlbb', $mlbbChain);
        // ADR-123 2026-10-28 addendum: the public Game ID Checker shares it.
        $this->app->bind('player-validator.public.mlbb', $mlbbChain);

        // A standalone RedxGame check: its "couldn't verify" is an invalid
        // ID the customer can correct, since no second provider decides.
        $standaloneRedx = function (string $redxGame, bool $regionIsServer) {
            $config = config('services.player_validators.redxgame');

            return new RedxGameValidator(
                baseUrl: $config['base_url'],
                timeoutSeconds: $config['standalone_timeout'],
                game: $redxGame,
                statusFalseMeansInvalid: true,
                regionIsServer: $regionIsServer,
            );
        };

        // Free Fire: RedxGame alone (isan and UniPlay are MLBB-only)
        // (ADR-005 2026-10-16 second addendum). Redx reports the Garena
        // server: Malaysian accounts come back "Singapore".
        // Genshin, HSR, ZZZ: Redx reports the UID's server, checked against
        // the chosen zone by ZoneCheck (ADR-005 2026-10-16 third addendum).
        $redxGames = [
            'freefire' => ['free-fire', false],
            'genshin' => ['genshin-impact', true],
            'hsr' => ['honkai-star-rail', true],
            'zzz' => ['zenless-zone-zero', true],
        ];

        foreach ($redxGames as $key => [$redxGame, $regionIsServer]) {
            $this->app->bind("player-validator.{$key}", fn () => $standaloneRedx($redxGame, $regionIsServer));

            // ADR-123 decision 6: the public Game ID Checker calls RedxGame
            // alone for these. Bound explicitly per key; a key with no
            // public binding has no public family.
            $this->app->bind("player-validator.public.{$key}", fn () => $standaloneRedx($redxGame, $regionIsServer));
        }

        $this->app->singleton(PlayerValidatorRegistry::class);
    }
}
