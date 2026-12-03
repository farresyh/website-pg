<?php

namespace App\Http\Controllers\Clipper;

use App\Http\Controllers\Controller;
use App\Models\ClipperPlatformAccount;
use App\Services\Clip\ClipperPlatformAccountService;
use App\Services\Clip\Platform\ClipPlatformRegistry;
use App\Services\Clipper\OAuth\ClipperOAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * ADR-148 PR 7 (F11, M4, M8): a clipper's connected platform accounts. TikTok connects through
 * Login Kit; the callback is public (TikTok's redirect carries no bearer token) and trusts only
 * the state, which is bound to the clipper who started it.
 */
class ClipperAccountsController extends Controller
{
    public function __construct(
        private readonly ClipperOAuthService $oauth,
        private readonly ClipperPlatformAccountService $accounts,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $clipper = $request->user()->clipperOwner();

        return response()->json([
            'accounts' => ClipperPlatformAccount::query()->connected()->where('clipper_id', $clipper->id)->orderBy('id')->get()
                ->map(fn (ClipperPlatformAccount $a) => [
                    'id' => $a->id,
                    'platform' => $a->platform,
                    'display_name' => $a->display_name,
                    'avatar_url' => $a->avatar_url,
                    'connected_at' => $a->connected_at?->toIso8601String(),
                    'needs_reconnect' => $a->reauth_required_at !== null,
                ]),
            'max_per_platform' => ClipperPlatformAccountService::MAX_PER_PLATFORM,
        ]);
    }

    public function connectTikTok(Request $request, ClipPlatformRegistry $platforms): JsonResponse
    {
        // Open only where a TikTok provider is configured (Sandbox locally; production after App Review, C1).
        if (config('clip.drivers.tiktok') !== 'tiktok' || $platforms->for('tiktok') === null) {
            return response()->json(['reason' => 'platform_unavailable', 'message' => 'TikTok is not open for clips yet.'], 422);
        }

        return response()->json(['url' => $this->oauth->startTikTok($request->user()->clipperOwner())]);
    }

    public function tiktokCallback(Request $request): RedirectResponse
    {
        $param = fn (string $key) => is_string($request->query($key)) && $request->query($key) !== '' ? $request->query($key) : null;

        return redirect()->away($this->oauth->tiktokCallback($param('code'), $param('state'), $param('error')));
    }

    public function disconnect(Request $request, int $account): JsonResponse
    {
        $owned = ClipperPlatformAccount::query()->connected()
            ->where('clipper_id', $request->user()->clipperOwner()->id)->findOrFail($account);
        $this->accounts->disconnect($owned);

        return response()->json(['message' => 'Disconnected.']);
    }
}
