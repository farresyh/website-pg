<?php

namespace App\Http\Controllers\ResellerApi;

use App\Exceptions\ResellerApi\ResellerApiException;
use App\Services\Reseller\ResellerPriceList;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-074 decision 3 + ADR-084 PR-1: `GET /api/reseller/v1/catalog` — the
 * price list for the calling `Reseller`'s own assigned tier, grouped by
 * game so an integrator gets a game name and code rather than a flat list
 * of `{reseller_code}-{denomination}` strings it has to parse.
 *
 * `ResellerPriceList` resolves, prices and shapes it. Only the caller's own
 * price is ever shown — never another tier's, never `markup_percent`, never
 * cost (ADR-084 decision 2).
 */
class CatalogController extends Controller
{
    public function __construct(private readonly ResellerPriceList $priceList) {}

    #[Endpoint(
        title: 'List the catalogue',
        description: "Every orderable product for the calling reseller, grouped by game. Each package's `price_sen` is your own price for that package, in sen. `available_at` is `null`, or the time (UTC) a scheduled supplier cutoff on that package ends: it can still be ordered, but delivery may be held until then (see the order's `held_until`). Order against `packages[].code` (`{game code}-{denomination}`). `checkout_input` is the game's input contract: `player_id_format` (`numeric` = digits only, `text` = letters, digits and `# . _ -`), and `field` (`null` = send no `server_id`; `server_id` = digits only; `zone_id` = one of `options`).",
    )]
    #[Response(status: 200, description: 'Your priced catalogue.', examples: [[
        'games' => [[
            'code' => 'MLMY',
            'name' => 'Mobile Legends (Malaysia)',
            'checkout_input' => ['field' => 'server_id', 'options' => null, 'player_id_format' => 'numeric'],
            'packages' => [
                ['code' => 'MLMY-14', 'name' => '14 Diamonds', 'price_sen' => 1200, 'available_at' => null],
                ['code' => 'MLMY-70', 'name' => '70 Diamonds', 'price_sen' => 6300, 'available_at' => '2026-11-22T17:30:00Z'],
            ],
        ]],
    ]])]
    #[Response(status: 401, description: '`MISSING_API_KEY` or `INVALID_API_KEY`.', type: self::ERROR_SHAPE, examples: [self::ERROR_401])]
    #[Response(status: 403, description: '`RESELLER_INACTIVE` or `IP_NOT_ALLOWED`.', type: self::ERROR_SHAPE, examples: [self::ERROR_403])]
    #[Response(status: 422, description: '`NO_TIER_ASSIGNED` — this account has no pricing configured yet.', type: self::ERROR_SHAPE, examples: [[
        'error' => 'NO_TIER_ASSIGNED', 'message' => 'This reseller account has no pricing configured yet. Contact PekanGame to set it up.',
    ]])]
    #[Response(status: 429, description: '`RATE_LIMITED` — retry after the `Retry-After` header.', type: self::ERROR_SHAPE, examples: [self::ERROR_429])]
    public function index(Request $request): JsonResponse
    {
        $reseller = $this->reseller($request);

        if ($reseller->reseller_tier_id === null) {
            throw ResellerApiException::noTierAssigned();
        }

        return response()->json(['games' => $this->priceList->forTier($reseller->reseller_tier_id, (float) $reseller->tier->markup_percent)]);
    }
}
