<?php

namespace App\Console\Commands\Tracking;

use App\Models\Affiliate;
use App\Models\TrackingDelivery;
use App\Services\Backup\BackupFailureAlerter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * ADR-151 decision 13: once a day, one email to every active admin when a
 * server-side tracking delivery failed in the last 24 hours (usually an
 * expired or revoked vendor token). Silent on a clean day.
 */
#[Signature('app:alert-tracking-failures')]
#[Description('Email admins when a server-side tracking delivery failed in the last 24 hours.')]
class AlertTrackingFailuresCommand extends Command
{
    public function handle(BackupFailureAlerter $alerter): int
    {
        $failed = TrackingDelivery::query()
            ->where('status', TrackingDelivery::STATUS_FAILED)
            ->where('updated_at', '>=', now()->subDay())
            ->get(['affiliate_id', 'vendor', 'last_error']);

        if ($failed->isEmpty()) {
            $this->info('No failed tracking deliveries in the last 24 hours.');

            return self::SUCCESS;
        }

        $brands = Affiliate::query()->whereIn('id', $failed->pluck('affiliate_id')->unique())->pluck('business_name', 'id');
        $lines = $failed->groupBy(fn (TrackingDelivery $d) => $d->affiliate_id.'|'.$d->vendor)
            ->map(function ($group, string $key) use ($brands) {
                [$affiliateId, $vendor] = explode('|', $key);
                $sample = mb_substr((string) $group->first()->last_error, 0, 200);

                return sprintf('%s / %s: %d failed. Last error: %s', $brands[(int) $affiliateId] ?? "brand {$affiliateId}", $vendor, $group->count(), $sample ?: 'none recorded');
            })
            ->values()
            ->implode("\n");

        $alerter->alert(
            'Server-side tracking deliveries failed (last 24 hours)',
            $lines."\n\nCheck the vendor tokens under Middleware → Tracking. Sales and orders are not affected; only the analytics copy was not sent.",
            'Tracking',
        );
        $this->warn("Alerted on {$failed->count()} failed tracking deliveries.");

        return self::SUCCESS;
    }
}
