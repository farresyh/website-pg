<?php

namespace App\Http\Controllers\Middleware;

use App\Http\Controllers\Controller;
use App\Http\Requests\Middleware\StoreSellerPinRequest;
use App\Http\Requests\Middleware\UpdateSellerOptimizerSettingsRequest;
use App\Http\Requests\Middleware\UpdateSellerPolicyRequest;
use App\Models\DigiflazzSellerPin;
use App\Models\DigiflazzSellerPolicy;
use App\Models\DigiflazzSellerRun;
use App\Models\Game;
use App\Models\Package;
use App\Models\Supplier;
use App\Services\Supplier\Digiflazz\Seller\SellerChoice;
use App\Services\Supplier\Digiflazz\Seller\SellerOptimizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * ADR-146 decision 24: the optimizer's `/middleware` page. Status and
 * settings, per-game policy, SKU pins, and recent runs with their per-SKU
 * drill-down. The pasted cookie is write-only: the page only learns whether
 * one is stored.
 */
class SellerOptimizerController extends Controller
{
    public const SCHEDULE = '06:00, 19:00 and 23:00 MYT';

    public function show(): JsonResponse
    {
        $supplier = $this->supplier();
        $config = $supplier->api_config ?? [];
        $packages = $this->ourPackages($supplier);
        $policies = DigiflazzSellerPolicy::query()->get()->keyBy('game_id');

        return response()->json([
            'mode' => SellerOptimizer::mode($supplier),
            'rise_cap_pct' => (float) ($config[SellerOptimizer::RISE_CAP_KEY] ?? SellerOptimizer::DEFAULT_RISE_CAP_PCT),
            'has_cookie' => trim((string) ($config[SellerOptimizer::COOKIE_KEY] ?? '')) !== '',
            'schedule' => self::SCHEDULE,
            'last_run' => DigiflazzSellerRun::query()->latest('id')->first()?->only(['id', 'status', 'stop_reason', 'started_at', 'finished_at']),
            'games' => Game::query()->whereIn('id', $packages->pluck('game_id')->unique())->orderBy('name')->get(['id', 'name'])
                ->map(fn (Game $game) => [
                    'id' => $game->id,
                    'name' => $game->name,
                    'skus' => $packages->where('game_id', $game->id)->count(),
                    'policy' => $policies->get($game->id)->policy ?? SellerChoice::AUTO,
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

        $cookie = trim((string) $request->validated('cookie'));
        if ($cookie !== '') {
            $config[SellerOptimizer::COOKIE_KEY] = $cookie;
        }

        $supplier->update(['api_config' => $config]);

        return $this->show();
    }

    public function updatePolicy(UpdateSellerPolicyRequest $request, Game $game): JsonResponse
    {
        $policy = $request->validated('policy');

        if ($policy === SellerChoice::AUTO) {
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

    /** Run now: queue a Dry run; the per-minute task starts it. */
    public function runNow(): JsonResponse
    {
        $supplier = $this->supplier();
        abort_if(trim((string) ($supplier->api_config[SellerOptimizer::COOKIE_KEY] ?? '')) === '', 422, 'Paste a panel session cookie first.');
        abort_if(SellerOptimizer::busy(), 409, 'A run is already queued or running.');

        $run = DigiflazzSellerRun::query()->create(['mode' => SellerOptimizer::MODE_DRY_RUN, 'trigger' => 'admin', 'status' => 'queued', 'started_at' => now()]);

        return response()->json($run, 201);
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
        return Package::query()->where('supplier_id', $supplier->id)->where('is_active', true)->where('is_combo', false)
            ->whereNotNull('supplier_package_ref')->get(['id', 'game_id', 'supplier_package_ref']);
    }
}
