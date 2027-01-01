<?php

namespace App\Http\Controllers\Middleware;

use App\Http\Controllers\Controller;
use App\Http\Requests\Middleware\StoreRelayDeviceRequest;
use App\Http\Requests\Middleware\StoreSellerPinRequest;
use App\Http\Requests\Middleware\StoreSellerRunRequest;
use App\Http\Requests\Middleware\UpdateSellerOptimizerSettingsRequest;
use App\Http\Requests\Middleware\UpdateSellerPolicyRequest;
use App\Models\DigiflazzRelayDevice;
use App\Models\DigiflazzSellerPin;
use App\Models\DigiflazzSellerPolicy;
use App\Models\DigiflazzSellerRun;
use App\Models\Game;
use App\Models\Supplier;
use App\Services\Supplier\Digiflazz\Seller\PanelGroups;
use App\Services\Supplier\Digiflazz\Seller\SellerChoice;
use App\Services\Supplier\Digiflazz\Seller\SellerOptimizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * ADR-146 decision 24: the optimizer's `/middleware` page. Status and
 * settings, per-game policy, SKU pins, and recent runs with their per-SKU
 * drill-down, and the Chromes that relay its panel calls (2026-12-10
 * addendum): a device's token is shown once, at creation.
 */
class SellerOptimizerController extends Controller
{
    public const SCHEDULE = '06:00, 19:00 and 23:00 MYT';

    /** S4: the extension version this server expects; seller-relay-extension/manifest.json must match (PanelRelayAllowlistTest). */
    public const EXTENSION_VERSION = '1.0.1';

    public function show(): JsonResponse
    {
        $supplier = $this->supplier();
        $config = $supplier->api_config ?? [];
        $packages = $this->ourPackages($supplier);
        $policies = DigiflazzSellerPolicy::query()->get()->keyBy('game_id');

        return response()->json([
            'mode' => SellerOptimizer::mode($supplier),
            'rise_cap_pct' => (float) ($config[SellerOptimizer::RISE_CAP_KEY] ?? SellerOptimizer::DEFAULT_RISE_CAP_PCT),
            'extension_version' => self::EXTENSION_VERSION,
            'devices' => DigiflazzRelayDevice::query()->orderBy('name')->get()->map(fn (DigiflazzRelayDevice $d) => [
                'id' => $d->id, 'name' => $d->name, 'state' => $d->state, 'extension_version' => $d->extension_version,
                'last_seen_at' => $d->last_seen_at?->toISOString(), 'online' => $d->isOnline(),
            ]),
            'schedule' => self::SCHEDULE,
            'run_scopes' => PanelGroups::options($supplier),
            'last_run' => DigiflazzSellerRun::query()->latest('id')->first()?->only(['id', 'status', 'stop_reason', 'started_at', 'finished_at']),
            'games' => Game::query()->whereIn('id', $packages->pluck('game_id')->unique())->orderBy('name')->get(['id', 'name'])
                ->map(fn (Game $game) => [
                    'id' => $game->id,
                    'name' => $game->name,
                    'skus' => $packages->where('game_id', $game->id)->count(),
                    'policy' => SellerChoice::policyFor($policies->get($game->id)?->policy),
                    'trusted_sellers' => $policies->get($game->id)->trusted_sellers ?? [],
                ])->values(),
            'pins' => DigiflazzSellerPin::query()->orderBy('sku')->get(['id', 'sku', 'note', 'created_at']),
        ]);
    }

    public function updateSettings(UpdateSellerOptimizerSettingsRequest $request): JsonResponse
    {
        $supplier = $this->supplier();
        $config = array_merge($supplier->api_config ?? [], [
            SellerOptimizer::MODE_KEY => $request->validated('mode'),
            SellerOptimizer::RISE_CAP_KEY => (float) $request->validated('rise_cap_pct'),
        ]);

        $supplier->update(['api_config' => $config]);

        return $this->show();
    }

    public function updatePolicy(UpdateSellerPolicyRequest $request, Game $game): JsonResponse
    {
        $policy = $request->validated('policy');

        // The default is stored as no row, so a change of default never leaves stale rows behind.
        if ($policy === SellerChoice::DEFAULT_POLICY) {
            DigiflazzSellerPolicy::query()->where('game_id', $game->id)->delete();
        } else {
            DigiflazzSellerPolicy::query()->updateOrCreate(['game_id' => $game->id], [
                'policy' => $policy,
                'trusted_sellers' => $policy === SellerChoice::TRUSTED ? array_values($request->validated('trusted_sellers') ?? []) : null,
            ]);
        }

        return $this->show();
    }

    /** Seller names seen for a game's SKUs, to pick a trusted list from. */
    public function gameSellers(Game $game): JsonResponse
    {
        $refs = $this->ourPackages($this->supplier())->where('game_id', $game->id)->pluck('supplier_package_ref');

        return response()->json(DB::table('digiflazz_seller_offers')->whereIn('sku', $refs)->distinct()->orderBy('seller')->pluck('seller'));
    }

    public function storePin(StoreSellerPinRequest $request): JsonResponse
    {
        DigiflazzSellerPin::query()->create($request->validated());

        return $this->show();
    }

    public function destroyPin(DigiflazzSellerPin $pin): JsonResponse
    {
        $pin->delete();

        return $this->show();
    }

    /** Run now: queue a run, whole or narrowed to one Digiflazz group, in the current mode (Live saves, Q9); the per-minute task starts it once a Chrome is ready. */
    public function runNow(StoreSellerRunRequest $request): JsonResponse
    {
        $this->supplier();

        try {
            return response()->json(SellerOptimizer::queueRun(scope: $request->validated('scope')), 201);
        } catch (\RuntimeException $e) {
            abort(409, $e->getMessage());
        }
    }

    /** Q7: the token is in this answer only; the server keeps its hash. */
    public function storeDevice(StoreRelayDeviceRequest $request): JsonResponse
    {
        [$device, $token] = DigiflazzRelayDevice::register($request->validated('name'));

        return response()->json(['id' => $device->id, 'name' => $device->name, 'token' => $token], 201);
    }

    public function destroyDevice(DigiflazzRelayDevice $device): JsonResponse
    {
        $device->delete();

        return $this->show();
    }

    public function runs(): JsonResponse
    {
        return response()->json(DigiflazzSellerRun::query()->latest('id')->limit(30)->get());
    }

    public function decisions(Request $request, DigiflazzSellerRun $run): JsonResponse
    {
        $action = $request->query('action');

        return response()->json($run->decisions()->with('game:id,name')
            ->when(in_array($action, ['switch', 'skip', 'mismatch'], true), fn ($q) => $q->where('action', $action))
            ->orderByDesc('estimated_monthly_saving_sen')->orderBy('sku')->get());
    }

    private function supplier(): Supplier
    {
        return SellerOptimizer::supplier() ?? abort(404, 'No Digiflazz supplier.');
    }

    private function ourPackages(Supplier $supplier)
    {
        return SellerOptimizer::packages($supplier)->get(['id', 'game_id', 'supplier_package_ref']);
    }
}
