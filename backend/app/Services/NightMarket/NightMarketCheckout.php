<?php

namespace App\Services\NightMarket;

use App\Models\Affiliate;
use App\Models\Game;
use App\Models\NightMarketCard;
use App\Models\Package;
use App\Models\PlatformSettings;
use App\Services\Membership\MembershipSessionTokenService;
use App\Services\Region\Region;
use App\Services\Region\RegionalProduct;
use Illuminate\Support\Str;

/**
 * ADR-141: turns a `night_market_card_id` sent to checkout (or its total
 * preview) into a NightMarketOffer, or refuses it. The one place a card's
 * validity is judged, at order creation (decision 15: not again when it is
 * reserved, so a payment finishing after Sunday 23:59 still holds):
 *
 *  - the brand has Night Market (global switch, brand switch, owned; decision 3),
 *  - the window is open (decision 4),
 *  - the bearer token is a verified email on this brand (decision 2),
 *  - the card is that email's, on this brand, for this week,
 *  - still available, for this package, and not a joki or login top-up (decision 10).
 *
 * Identity across emails (decision 11) is checked when the card is
 * reserved, under its lock (NightMarketCardService::reserve).
 */
final class NightMarketCheckout
{
    public function __construct(private readonly MembershipSessionTokenService $sessionTokens) {}

    public function offer(int $cardId, ?string $bearerToken, Affiliate $brand, Region $region, Game $game, Package $package, bool $isJoki, PlatformSettings $settings): NightMarketOffer
    {
        if (! $brand->nightMarketEnabledEffective($settings)) {
            throw new NightMarketCardUnavailableException('Night Market is not available on this store.');
        }

        // ADR-154 PR 5 addendum, point 12: refused where the card is offered (2026-12-16 PR 7 addendum, point 7).
        if (! $region->sells(RegionalProduct::NightMarket)) {
            throw new NightMarketCardUnavailableException('Night Market is available in Malaysia only.');
        }

        $week = NightMarketWeek::openKey(now());

        if ($week === null) {
            throw new NightMarketCardUnavailableException('Night Market is closed. It opens every Friday at 8 pm.');
        }

        $session = $bearerToken === null ? null : $this->sessionTokens->resolve($bearerToken);

        if ($session === null || $session['affiliate_id'] !== $brand->id) {
            throw new NightMarketCardUnavailableException('Verify your email to use your Night Market card.');
        }

        $card = NightMarketCard::query()
            ->whereKey($cardId)
            ->where('affiliate_id', $brand->id)
            ->whereDate('week_key', $week)
            ->first();

        if ($card === null || Str::lower($card->email) !== Str::lower($session['email'])) {
            throw new NightMarketCardUnavailableException('This Night Market card is not available.');
        }

        if ($card->status !== NightMarketCard::STATUS_AVAILABLE) {
            throw new NightMarketCardUnavailableException('This Night Market card has already been used.');
        }

        if ((int) $card->package_id !== (int) $package->id || $isJoki || $game->isLoginGame()) {
            throw new NightMarketCardUnavailableException('This Night Market card is for a different package.');
        }

        return new NightMarketOffer(
            cardId: $card->id,
            email: $session['email'],
            cutPermille: $card->cut_permille,
            isCombo: (bool) $package->is_combo,
            terms: NightMarketTerms::from($settings),
        );
    }
}
