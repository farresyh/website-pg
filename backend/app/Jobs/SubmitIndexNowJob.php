<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * ADR-140 2026-12-17 addendum (2), decision 8: one IndexNow submission.
 * Best-effort like `PurgeNextCatalogCache`: the change already happened, the
 * sitemap is the backstop. 3 tries, then log and stop.
 */
final class SubmitIndexNowJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    /** @param  list<string>  $urls */
    public function __construct(public readonly string $host, public readonly string $keyLocation, public readonly array $urls)
    {
        $this->onQueue('revalidation');
    }

    public function handle(): void
    {
        $response = Http::timeout(10)->acceptJson()->post((string) config('services.indexnow.endpoint'), [
            'host' => $this->host,
            'key' => config('services.indexnow.key'),
            'keyLocation' => $this->keyLocation,
            'urlList' => $this->urls,
        ]);

        // 200 and 202 are both "received" in the IndexNow protocol.
        if ($response->failed()) {
            throw new \RuntimeException("IndexNow returned {$response->status()}: ".mb_substr($response->body(), 0, 200));
        }
    }

    public function failed(Throwable $e): void
    {
        Log::warning('IndexNow submission failed', ['host' => $this->host, 'urls' => count($this->urls), 'error' => $e->getMessage()]);
    }
}
