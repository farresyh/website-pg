<?php

namespace App\Services\Supplier\Digiflazz\Seller;

use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * ADR-146 2026-12-10 addendum: the server's side of the Chrome relay. A run
 * puts one panel call in the cache; the extension of the Chrome serving the
 * run picks it up through SellerRelayController, fetches it inside its
 * panel tab and posts the answer back, which this returns as an ordinary
 * HTTP response. One run at a time holds the optimizer's lock, so one call
 * is outstanding at a time and one key is enough. Tests swap in a relay
 * that calls the panel over HTTP, so `Http::fake` panels keep working (S1).
 */
class PanelRelay
{
    /** Q11: how long a run waits for Chrome to answer one call. */
    public const ANSWER_TIMEOUT_SECONDS = 120;

    public const REQUEST_KEY = 'seller-relay:request';

    private const POLL_MS = 100;

    public static function answerKey(string $id): string
    {
        return "seller-relay:answer:{$id}";
    }

    /** @param  array<string, string>  $headers */
    public function send(string $method, string $path, array $data = [], array $headers = []): Response
    {
        $id = (string) Str::uuid();
        Cache::put(self::REQUEST_KEY, ['id' => $id, 'method' => strtoupper($method), 'path' => $path, 'data' => $data, 'headers' => $headers], now()->addMinutes(5));

        // Counted in steps, not by the clock, so a faked Sleep can't spin forever.
        for ($i = 0; $i < self::ANSWER_TIMEOUT_SECONDS * 1000 / self::POLL_MS; $i++) {
            // Not Cache::pull: it deletes after a miss too, wiping an answer stored in between (2026-12-12 addendum).
            $answer = Cache::get(self::answerKey($id));

            if ($answer !== null) {
                Cache::forget(self::answerKey($id));
            }

            // The extension answers 0 when it got nothing from the panel (no answer in time, a call it refused): its reason is the body.
            if (is_array($answer) && (int) $answer['status'] === 0) {
                throw PanelException::shape($path, Str::limit((string) ($answer['body'] ?? ''), 300));
            }

            if (is_array($answer)) {
                return new Response(new Psr7Response((int) $answer['status'], $answer['headers'] ?? [], (string) ($answer['body'] ?? '')));
            }

            Sleep::for(self::POLL_MS)->milliseconds();
        }

        Cache::forget(self::REQUEST_KEY);

        throw PanelException::relayLost();
    }
}
