<?php

namespace App\Http\Controllers\Middleware;

use App\Http\Controllers\Controller;
use App\Http\Requests\Middleware\UpdateRegionSettingRequest;
use App\Models\FxQuote;
use App\Models\RegionSetting;
use App\Services\Cache\NextRevalidation;
use App\Services\Region\Region;
use Illuminate\Http\JsonResponse;

/**
 * ADR-154 2026-12-13 quote addendum, decisions 2, 7 and 13: each foreign
 * region's quote source and buffer, today's selling quote and the recent ones.
 * Super Admin only. A new buffer applies from the next published quote.
 */
class RegionController extends Controller
{
    public function index(): JsonResponse
    {
        $now = now();

        $regions = RegionSetting::query()->orderBy('region')->get()->map(function (RegionSetting $setting) use ($now) {
            $currency = Region::from($setting->region)->currency();

            return [
                'region' => $setting->region,
                'currency' => $currency,
                'quote_source' => $setting->quote_source,
                'buffer_bps' => $setting->buffer_bps,
                'quote' => FxQuote::current($currency, $now),
            ];
        });

        return response()->json([
            'regions' => $regions,
            'recent_quotes' => FxQuote::query()->orderByDesc('valid_from')->limit(20)->get(),
        ]);
    }

    public function update(UpdateRegionSettingRequest $request, RegionSetting $region): JsonResponse
    {
        $region->update($request->validated());
        if ($region->wasChanged('quote_source')) {
            // Switched off: FxQuote::current() closes checkout at once; the storefront's cached prices follow.
            NextRevalidation::purge();
        }

        return $this->index();
    }
}
