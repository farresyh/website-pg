<?php

namespace App\Console\Commands\Gallery;

use App\Models\AffiliateBranding;
use App\Services\Media\ImageIngestService;
use Illuminate\Console\Command;
use Throwable;

/**
 * ADR-116 2026-12-06 fourth addendum: makes the email rendition (a PNG on a
 * white circle) of every brand logo that has none yet. A new upload makes
 * its own in `AffiliateBranding::replaceImage()`; this covers the logos
 * uploaded before. Safe to run again: a brand that has one is skipped
 * unless `--force`, and the file name is fixed per logo, so a rerun only
 * overwrites. Writes to the gallery disk (R2 on production).
 */
final class GenerateEmailLogosCommand extends Command
{
    protected $signature = 'app:generate-email-logos {--force : Remake the rendition even where one exists}';

    protected $description = 'Make the email version (a PNG on a white circle) of each brand logo that lacks one';

    public function handle(ImageIngestService $images): int
    {
        $brandings = AffiliateBranding::withoutAffiliateScope()
            ->whereNotNull('logo_path')
            ->when(! $this->option('force'), fn ($query) => $query->whereNull('email_logo_path'))
            ->get();

        $failed = 0;

        foreach ($brandings as $branding) {
            try {
                $path = $images->emailBadge($branding->logo_path);
            } catch (Throwable $e) {
                $failed++;
                $this->error("Affiliate {$branding->affiliate_id}: {$e->getMessage()}");

                continue;
            }

            // A first rendition is a new file, so `?v=` (shared with the storefront logo) is left alone;
            // a forced remake overwrites the same file, so it moves `?v=` for mail clients' image caches.
            $branding->timestamps = (bool) $this->option('force');
            $branding->update(['email_logo_path' => $path]);
            $this->line("Affiliate {$branding->affiliate_id} ({$branding->store_name}): {$path}");
        }

        $this->info("{$brandings->count()} logo(s) processed, {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
