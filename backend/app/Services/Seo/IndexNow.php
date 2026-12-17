<?php

namespace App\Services\Seo;

use App\Jobs\SubmitIndexNowJob;
use App\Models\Affiliate;
use App\Services\Region\Region;

/**
 * ADR-140 2026-12-17 addendum (2), decision 8: tells IndexNow (Bing and the
 * engines that share it, the index behind ChatGPT search and Copilot) that a
 * page changed, so a crawler with little demand for the site still comes.
 * The primary brand only, in every region it sells in. Off when no key is
 * configured (local, CI, tests).
 */
final class IndexNow
{
    /** @param  list<string>  $paths  unprefixed storefront paths, e.g. `/order/mobile-legends-malaysia` */
    public static function submit(array $paths): void
    {
        $key = config('services.indexnow.key');
        if (! is_string($key) || $key === '' || $paths === []) {
            return;
        }

        $primary = Affiliate::query()->where('is_primary', true)->first();
        if ($primary === null) {
            return;
        }

        $origin = $primary->canonicalOrigin();
        $urls = [];
        foreach (Region::cases() as $region) {
            if ($primary->sellsIn($region)) {
                foreach ($paths as $path) {
                    $urls[] = $origin.$region->path().($path === '/' && $region !== Region::MY ? '' : $path);
                }
            }
        }

        SubmitIndexNowJob::dispatch(parse_url($origin, PHP_URL_HOST), $origin.'/indexnow-key.txt', array_values(array_unique($urls)))->afterCommit();
    }
}
