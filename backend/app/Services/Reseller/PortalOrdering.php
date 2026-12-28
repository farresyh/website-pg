<?php

namespace App\Services\Reseller;

use App\Models\Game;
use App\Models\Order;
use App\Models\Package;
use App\Models\PlatformSettings;
use App\Models\PlayerValidation;
use App\Models\Reseller;
use App\Services\Checkout\CheckoutInputValidator;
use App\Services\Ledger\InsufficientBalanceException;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PlacedVia;
use App\Services\PlayerValidation\ProviderUnavailableException;
use App\Services\PlayerValidation\UnsupportedPlayerValidatorException;
use App\Services\Pricing\OrderPricingResolver;

/**
 * ADR-159 decisions 10 to 17: ordering in the reseller portal. Only what is the
 * portal's own lives here (the switch, the quote, the repeat warning); price,
 * wallet lock, replay and dispatch are `ResellerOrderPlacementService`'s, the
 * same as for the API and the bot.
 */
final class PortalOrdering
{
    private const REPEAT_WINDOW_MINUTES = 10;

    public function __construct(
        private readonly ResellerCatalogService $catalog,
        private readonly CheckoutInputValidator $input,
        private readonly ResellerPlayerCheck $playerCheck,
        private readonly OrderPricingResolver $pricing,
        private readonly ResellerWalletService $wallet,
        private readonly ResellerOrderPlacementService $placement,
    ) {}

    public static function isOpenFor(Reseller $reseller): bool
    {
        return $reseller->portal_ordering_pilot || PlatformSettings::current()->portal_ordering_open;
    }

    /**
     * What the confirmation shows. Places and charges nothing.
     *
     * @return array{product_code: string, game_name: string, package_name: string, player_id: string, server_id: ?string, id_checked: bool, nickname: ?string, price_sen: int, balance_sen: int, repeat_of: ?array{order_number: string, created_at: ?string}}
     */
    public function quote(Reseller $reseller, string $productCode, string $playerId, ?string $serverId): array
    {
        [$package, $game] = $this->sellable($reseller, $productCode);
        [$checked, $nickname] = $this->checkPlayer($game, $playerId, $serverId);

        return [
            'product_code' => strtoupper(trim($productCode)),
            'game_name' => $game->name,
            'package_name' => $package->name,
            'player_id' => $playerId,
            'server_id' => $serverId,
            'id_checked' => $checked,
            'nickname' => $nickname,
            'price_sen' => $this->priceSen($reseller, $package),
            'balance_sen' => $this->wallet->balance($reseller),
            'repeat_of' => $this->repeatOf($reseller, $package, $playerId, $serverId),
        ];
    }

    /** `$maxPriceSen` is the price the confirmation showed; a higher one is refused, never charged. */
    public function place(Reseller $reseller, string $productCode, string $playerId, ?string $serverId, int $maxPriceSen, string $idempotencyKey, bool $acceptRepeat): ResellerOrderPlacementResult
    {
        // Namespaced: an API key's or a chat message's key can never replay a portal order.
        $key = "portal:{$idempotencyKey}";
        $hash = ResellerOrderPlacementRequest::hashPayload(strtoupper(trim($productCode)), $playerId, $serverId);

        try {
            // First: a retry after a lost reply gets its order back, even if the package is gone by now.
            if (($replay = $this->placement->replayOf($reseller, $key, $hash)) !== null) {
                return $replay;
            }

            [$package, $game] = $this->sellable($reseller, $productCode);
            $this->checkPlayer($game, $playerId, $serverId, trustRecent: true);

            $repeat = $acceptRepeat ? null : $this->repeatOf($reseller, $package, $playerId, $serverId, exceptKey: $key);
            if ($repeat !== null) {
                throw new PortalOrderRefusedException('repeat_order', 'You ordered this for the same player ID a few minutes ago. Confirm that you want to order it again.', 409, ['repeat_of' => $repeat]);
            }

            return $this->placement->placeOrder($reseller, new ResellerOrderPlacementRequest(
                playerId: $playerId,
                serverId: $serverId,
                costPriceSen: $package->cost_price,
                standardSellingPriceSen: $package->standard_selling_price,
                idempotencyKey: $key,
                placedVia: PlacedVia::ResellerPortal,
                supplierProductRef: $package->supplier_package_ref,
                gameId: $package->game_id,
                packageId: $package->id,
                supplierId: $package->supplier_id,
                payloadHash: $hash,
                maxPriceSen: $maxPriceSen,
            ));
        } catch (ResellerInactiveException $e) {
            throw new PortalOrderRefusedException('reseller_inactive', $e->getMessage(), 403);
        } catch (NoResellerTierAssignedException) {
            throw self::noTier();
        } catch (InsufficientBalanceException) {
            throw new PortalOrderRefusedException('insufficient_balance', 'Your Purchase Balance is not enough for this order. Nothing was charged.');
        } catch (PriceAboveMaxException $e) {
            throw new PortalOrderRefusedException('price_changed', 'The price has changed. Nothing was charged. Check the new price before you order.', 409, ['price_sen' => $e->currentPriceSen]);
        } catch (IdempotencyKeyPayloadMismatchException) {
            throw new PortalOrderRefusedException('order_changed', 'This order was already sent with other details. Check your Orders page, then start a new order.', 409);
        }
    }

    /** @return array{0: Package, 1: Game} */
    private function sellable(Reseller $reseller, string $productCode): array
    {
        if (! self::isOpenFor($reseller)) {
            throw new PortalOrderRefusedException('ordering_closed', 'Ordering in the portal is not open for your account yet.', 403);
        }

        if ($reseller->reseller_tier_id === null) {
            throw self::noTier();
        }

        $package = $this->catalog->resolveByCode($productCode);
        $game = $package === null ? null : Game::query()->find($package->game_id);

        if ($package === null || $game === null) {
            throw new PortalOrderRefusedException('unavailable', 'This package is not available any more. Choose another one.');
        }

        return [$package, $game];
    }

    /**
     * The bot's rule (ADR-093 decision 2): a wrong ID stops the order, a check
     * that cannot answer does not.
     *
     * @return array{0: bool, 1: ?string} whether the ID was checked, and the player's name
     */
    private function checkPlayer(Game $game, string $playerId, ?string $serverId, bool $trustRecent = false): array
    {
        if (($error = $this->input->validate($game, $playerId, $serverId)) !== null) {
            throw self::wrongId($error['message'], $error['field']);
        }

        if (! ResellerPlayerCheck::supports($game) || ($trustRecent && PlayerValidation::passedRecently($game, $playerId, $serverId))) {
            return [false, null];
        }

        try {
            $check = $this->playerCheck->check($game, $playerId, $serverId);
        } catch (UnsupportedPlayerValidatorException|ProviderUnavailableException) {
            return [false, null];
        }

        if (! $check->result->valid) {
            throw self::wrongId('We could not find this player ID. Check it and try again.');
        }

        if ($check->wrongRegionGame !== null) {
            throw self::wrongId("This player's account is for {$check->wrongRegionGame->name}. Choose that game instead.");
        }

        if ($check->wrongZone) {
            throw self::wrongId($check->sellableZone !== null
                ? "This player is on server {$check->result->server}. Choose {$check->sellableZone} instead."
                : "This player is on server {$check->result->server}, which this game does not sell.", 'server_id');
        }

        return [true, $check->result->nickname];
    }

    /**
     * Decision 13: the same product (whichever supplier's package it was) for
     * the same player, on any channel. A failed order is not a repeat: it is
     * refunded, and ordering again is the right thing to do.
     *
     * @return ?array{order_number: string, created_at: ?string}
     */
    private function repeatOf(Reseller $reseller, Package $package, string $playerId, ?string $serverId, ?string $exceptKey = null): ?array
    {
        $order = Order::query()->real()
            ->where('wallet_reseller_id', $reseller->id)
            ->where('created_at', '>=', now()->subMinutes(self::REPEAT_WINDOW_MINUTES))
            ->where('player_id', $playerId)
            ->where('server_id', $serverId)
            ->where('delivery_status', '!=', DeliveryStatus::Failed)
            ->when($exceptKey, fn ($query) => $query->where('checkout_idempotency_key', '!=', $exceptKey))
            ->whereIn('package_id', Package::query()->select('id')
                ->where('game_id', $package->game_id)
                ->where('denomination', $package->denomination)
                ->where('catalog_code', $package->catalog_code))
            ->latest('id')
            ->first();

        return $order === null ? null : [
            'order_number' => $order->order_number,
            'created_at' => $order->created_at?->toIso8601String(),
        ];
    }

    private function priceSen(Reseller $reseller, Package $package): int
    {
        return (int) $this->pricing->resolveResellerWallet(
            $package->cost_price,
            $package->standard_selling_price,
            (float) $reseller->tier->markup_percent,
        )->sellingPriceSen;
    }

    private static function wrongId(string $message, string $field = 'player_id'): PortalOrderRefusedException
    {
        return new PortalOrderRefusedException('invalid_player', $message, field: $field);
    }

    private static function noTier(): PortalOrderRefusedException
    {
        return new PortalOrderRefusedException('no_tier', 'Your account has no price tier yet. Contact PekanGame to set it up.');
    }
}
