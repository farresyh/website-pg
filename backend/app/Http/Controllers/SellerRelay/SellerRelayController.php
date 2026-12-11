<?php

namespace App\Http\Controllers\SellerRelay;

use App\Http\Controllers\Controller;
use App\Http\Requests\Middleware\PollSellerRelayRequest;
use App\Models\DigiflazzRelayDevice;
use App\Models\DigiflazzSellerRun;
use App\Services\Supplier\Digiflazz\Seller\PanelRelay;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;

/**
 * ADR-146 2026-12-10 addendum: the Chrome extension's one endpoint. Each
 * poll reports the panel tab's state and, during a run, carries the answer
 * to the last call and takes the next one. Between runs it answers at once
 * (S10: no worker held); during a run it waits up to a few seconds for the
 * run's next call. Only the Chrome the run was given gets its calls.
 *
 * 2026-12-11 addendum: a call stays in the cache until its answer arrives,
 * so a Chrome that lost it mid-call (its service worker stopped, the tab
 * reloaded) is handed the same call again on its next poll. The extension
 * answers one call at a time and re-sends an answer it could not post, so
 * a call it is still working on is never handed out twice.
 */
class SellerRelayController extends Controller
{
    /** Between runs, how often the extension polls (its alarm's floor is 30 s). */
    public const IDLE_POLL_SECONDS = 30;

    private const WAIT_STEPS = 50;

    private const STEP_MS = 100;

    public function poll(PollSellerRelayRequest $request): JsonResponse
    {
        $device = DigiflazzRelayDevice::forToken($request->bearerToken()) ?? abort(401, 'Unknown relay token.');
        $device->seen($request->validated('state'), $request->validated('version'));

        $answer = $request->validated('answer');
        if (is_array($answer)) {
            // Withdrawn before the answer is stored: PanelRelay queues the next call only after
            // reading this answer, so the call removed here is always the one answered.
            if ((Cache::get(PanelRelay::REQUEST_KEY)['id'] ?? null) === $answer['id']) {
                Cache::forget(PanelRelay::REQUEST_KEY);
            }
            Cache::put(PanelRelay::answerKey($answer['id']), $answer, now()->addMinutes(5));
        }

        $serving = DigiflazzSellerRun::query()->where('status', 'running')->where('relay_device_id', $device->id)->exists();

        if (! $serving) {
            return response()->json(['request' => null, 'poll_seconds' => self::IDLE_POLL_SECONDS]);
        }

        for ($i = 0; $i < self::WAIT_STEPS; $i++) {
            $call = Cache::get(PanelRelay::REQUEST_KEY);

            if (is_array($call)) {
                return response()->json(['request' => $call, 'poll_seconds' => 0]);
            }

            Sleep::for(self::STEP_MS)->milliseconds();
        }

        return response()->json(['request' => null, 'poll_seconds' => 0]);
    }
}
