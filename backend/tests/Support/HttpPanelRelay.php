<?php

namespace Tests\Support;

use App\Models\DigiflazzRelayDevice;
use App\Models\DigiflazzSellerRun;
use App\Models\Supplier;
use App\Services\Supplier\Digiflazz\Seller\PanelClient;
use App\Services\Supplier\Digiflazz\Seller\PanelRelay;
use App\Services\Supplier\Digiflazz\Seller\SellerOptimizer;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * ADR-146 2026-12-10 addendum, S1: a relay that calls the panel over HTTP,
 * as Chrome would, so the optimizer tests keep their `Http::fake` panels.
 * S3: every call must pass the extension's own allowlist, with the same
 * rule background.js applies, so a new panel call the extension would
 * refuse fails CI here instead of stopping runs on prod.
 */
class HttpPanelRelay extends PanelRelay
{
    public function send(string $method, string $path, array $data = [], array $headers = []): Response
    {
        if (! self::allowed(strtoupper($method), $path)) {
            throw new \LogicException("{$method} {$path} is not on seller-relay-extension/allowlist.json; the extension would refuse it.");
        }

        $request = Http::withHeaders($headers)->withoutRedirecting();

        return strtolower($method) === 'post' ? $request->post(PanelClient::BASE_URL.$path, $data) : $request->get(PanelClient::BASE_URL.$path, $data);
    }

    public static function allowed(string $method, string $path): bool
    {
        $allowlist = json_decode((string) file_get_contents(base_path('../seller-relay-extension/allowlist.json')), true, flags: JSON_THROW_ON_ERROR);

        if (! preg_match('#^/[A-Za-z0-9_\-/]*$#', $path) || str_contains($path, '//')) {
            return false;
        }

        foreach ($allowlist as $a) {
            if ($a['method'] === $method && (($a['exact'] ?? false) ? $path === $a['path'] : str_starts_with($path, $a['path']))) {
                return true;
            }
        }

        return false;
    }

    /** Binds this relay in place of the Chrome one. */
    public static function use(): void
    {
        app()->bind(PanelRelay::class, self::class);
    }

    /** One run end to end as the schedule and the per-minute task would run it, with a ready Chrome. */
    public static function runOnce(Supplier $supplier): ?DigiflazzSellerRun
    {
        if (SellerOptimizer::queueScheduled($supplier) === null) {
            return null;
        }

        self::readyChrome();

        return app(SellerOptimizer::class)->runRequested($supplier);
    }

    public static function readyChrome(): DigiflazzRelayDevice
    {
        return DigiflazzRelayDevice::query()->firstOrCreate(['name' => 'Home PC'], ['token_hash' => str_repeat('a', 64), 'state' => DigiflazzRelayDevice::READY, 'extension_version' => '1.0.0', 'last_seen_at' => now()]);
    }
}
