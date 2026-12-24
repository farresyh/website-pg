<?php

namespace App\Http\Controllers\Clipper;

use App\Http\Controllers\Controller;
use App\Http\Requests\Clipper\ClipperConnectFinishRequest;
use App\Http\Requests\Clipper\ClipperConnectStartRequest;
use App\Models\ClipperPlatformAccount;
use App\Services\Clip\ClipperPlatformAccountService;
use App\Services\Clip\ClipRefused;
use App\Services\Clip\ClipTermsService;
use App\Services\Clip\Platform\ClipPlatformOAuth;
use App\Services\Clip\Platform\ClipPlatformRegistry;
use App\Services\Clipper\OAuth\ClipperOAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * ADR-148 PR 7 (F11, M4, M8), Y11: a clipper's connected platform accounts, one connect flow for
 * every platform (TikTok through Login Kit). The callback is public (the platform's redirect carries no bearer token), so it only hands
 * the page a one-time code; the signed-in tab that started the connect finishes it with its nonce
 * (security review 2026-12-06, ClipperOAuthService).
 */
class ClipperAccountsController extends Controller
{
    public function __construct(
        private readonly ClipperOAuthService $oauth,
        private readonly ClipperPlatformAccountService $accounts,
        private readonly ClipPlatformRegistry $platforms,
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
            // Y10: the platforms this clipper may connect now.
            'platforms' => array_values(array_filter(ClipTermsService::PLATFORMS, fn (string $p) => $this->platforms->isOpen($p, $clipper))),
            'max_per_platform' => ClipperPlatformAccountService::MAX_PER_PLATFORM,
        ]);
    }

    public function connect(ClipperConnectStartRequest $request, string $platform): JsonResponse
    {
        return response()->json(['url' => $this->oauth->startConnect($request->user()->clipperOwner(), $platform, $this->oauthFor($request, $platform), $request->validated('nonce'))]);
    }

    public function finish(ClipperConnectFinishRequest $request, string $platform): JsonResponse
    {
        $this->oauth->finishConnect($request->user()->clipperOwner(), $platform, $this->oauthFor($request, $platform), $request->validated('code'), $request->validated('nonce'));

        return response()->json(['connected' => $platform]);
    }

    public function callback(Request $request, string $platform): RedirectResponse
    {
        $param = fn (string $key) => is_string($request->query($key)) && $request->query($key) !== '' ? $request->query($key) : null;

        return redirect()->away($this->oauth->connectCallback($platform, $param('code'), $param('state'), $param('error')));
    }

    public function disconnect(Request $request, int $account): JsonResponse
    {
        $owned = ClipperPlatformAccount::query()->connected()
            ->where('clipper_id', $request->user()->clipperOwner()->id)->findOrFail($account);
        $this->accounts->disconnect($owned);

        return response()->json(['message' => 'Disconnected.']);
    }

    /** Open only where the platform's provider is configured (C1) and open to this clipper (Y10). */
    private function oauthFor(Request $request, string $platform): ClipPlatformOAuth
    {
        return ($this->platforms->isOpen($platform, $request->user()->clipperOwner()) ? $this->platforms->oauth($platform) : null)
            ?? throw new ClipRefused('platform_unavailable', 'This platform is not open for clips yet.');
    }
}
