<?php

namespace App\Http\Controllers;

use App\Http\Requests\NightMarket\DealNightMarketCardsRequest;
use App\Http\Requests\NightMarket\UpdateNightMarketAlertsRequest;
use App\Models\PlatformSettings;
use App\Services\Membership\MembershipSessionTokenService;
use App\Services\NightMarket\NightMarketAlerts;
use App\Services\NightMarket\NightMarketCards;
use App\Services\NightMarket\NightMarketWeek;
use App\Support\StorefrontBrand;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * ADR-141 decisions 3, 4, 25 and 28: the storefront's Night Market cards.
 * Gated like Joki (`Affiliate::nightMarketEnabledEffective()`: 403 when off).
 * Closed: when it opens, for anyone. Open: the bearer token's verified email
 * on this brand (the membership OTP session, ADR-027), else 401.
 * Client-side fetches only, never through Next's data cache.
 */
class NightMarketController extends Controller
{
    public function __construct(
        private readonly NightMarketCards $cards,
        private readonly NightMarketAlerts $alerts,
        private readonly MembershipSessionTokenService $sessionTokens,
        private readonly StorefrontBrand $brand,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return $this->forVerifiedEmail($request, fn ($brand, $email, $week, $settings) => response()->json(
            $this->cards->show($brand, $email, $week, $settings),
        ));
    }

    public function deal(DealNightMarketCardsRequest $request): JsonResponse
    {
        return $this->forVerifiedEmail($request, fn ($brand, $email, $week, $settings) => response()->json(
            $this->cards->dealForGame($brand, $email, $week, $settings, (int) $request->validated('game_id')),
        ));
    }

    public function reroll(Request $request): JsonResponse
    {
        return $this->forVerifiedEmail($request, function ($brand, $email, $week, $settings) {
            $answer = $this->cards->reroll($brand, $email, $week, $settings);

            return $answer === null
                ? response()->json(['message' => 'No swap available for your cards right now.'], 422)
                : response()->json($answer);
        });
    }

    /** Decision 26: whether this verified email gets the Friday email. Works while closed too. */
    public function alerts(Request $request): JsonResponse
    {
        return $this->forVerifiedEmailAnyTime($request, fn ($brand, $email) => response()->json([
            'email' => $this->alerts->emailEnabled($brand, $email),
        ]));
    }

    public function updateAlerts(UpdateNightMarketAlertsRequest $request): JsonResponse
    {
        return $this->forVerifiedEmailAnyTime($request, function ($brand, $email) use ($request) {
            $this->alerts->setEmail($brand, $email, (bool) $request->validated('email'));

            return response()->json(['email' => $this->alerts->emailEnabled($brand, $email)]);
        });
    }

    private function forVerifiedEmailAnyTime(Request $request, Closure $then): JsonResponse
    {
        $brand = $this->brand->get();

        if (! $brand->nightMarketEnabledEffective()) {
            return response()->json(['message' => 'Night Market is not available.'], 403);
        }

        $session = $request->bearerToken() === null ? null : $this->sessionTokens->resolve($request->bearerToken());
        if ($session === null || $session['affiliate_id'] !== $brand->id) {
            return response()->json(['message' => 'Verify your email first.'], 401);
        }

        return $then($brand, Str::lower($session['email']));
    }

    private function forVerifiedEmail(Request $request, Closure $then): JsonResponse
    {
        $settings = PlatformSettings::current();
        $brand = $this->brand->get();

        if (! $brand->nightMarketEnabledEffective($settings)) {
            return response()->json(['message' => 'Night Market is not available.'], 403);
        }

        $week = NightMarketWeek::openKey(now());
        if ($week === null) {
            return response()->json(['state' => 'closed', 'opens_at' => NightMarketWeek::opensAt(now())->toISOString()]);
        }

        $session = $request->bearerToken() === null ? null : $this->sessionTokens->resolve($request->bearerToken());
        if ($session === null || $session['affiliate_id'] !== $brand->id) {
            return response()->json(['message' => 'Verify your email to open your cards.'], 401);
        }

        return $then($brand, Str::lower($session['email']), $week, $settings);
    }
}
