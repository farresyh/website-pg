<?php

namespace App\Services\Supplier\Digiflazz\Seller;

use App\Models\DigiflazzSellerDecision;
use App\Models\DigiflazzSellerRun;
use App\Services\Backup\BackupFailureAlerter;
use App\Support\MalaysiaTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * ADR-146 2026-11-29 addendum, Q6 and S4: after a Live run, an email only
 * when the founder has something to do: the session ran out, the run
 * stopped, a seller cost more, or a save didn't take. Each kind goes out at
 * most once per Malaysia day (an atomic cache claim), so three runs a day on
 * one problem send one email. The page holds every run's detail.
 */
final class SellerOptimizerAlerts
{
    public function __construct(private readonly BackupFailureAlerter $alerter) {}

    public function afterRun(DigiflazzSellerRun $run): void
    {
        if ($run->mode !== SellerOptimizer::MODE_LIVE) {
            return;
        }

        $page = ' Details: Middleware → Seller Optimizer, run #'.$run->id.'.';

        if ($run->status === 'session_expired') {
            $this->once('session', 'Digiflazz panel session expired', 'The seller optimizer changed nothing. Log in to the Digiflazz panel and paste a new cookie.'.$page);
        } elseif ($run->status === 'stopped') {
            $this->once('stopped', 'Seller optimizer stopped', 'Every SKU not yet saved was left as it is. Reason: '.$run->stop_reason.$page);
        }

        $decisions = $run->decisions()->where('action', SellerDecision::SWITCH)->get();

        $rises = $decisions->where('outcome', DigiflazzSellerDecision::ACCEPTED)->filter(fn ($d) => $d->to_price_idr > $d->from_price_idr);
        if ($rises->isNotEmpty()) {
            $this->once('rises', 'Seller optimizer raised '.$rises->count().' SKU cost(s)', 'Their seller could not serve, so the cheapest one that could took over: '
                .$rises->map(fn ($d) => "{$d->sku} {$d->from_seller} Rp{$d->from_price_idr} → {$d->to_seller} Rp{$d->to_price_idr}")->implode('; ').'.'.$page);
        }

        $failed = $decisions->whereIn('outcome', [DigiflazzSellerDecision::REJECTED, DigiflazzSellerDecision::NOT_APPLIED]);
        if ($failed->isNotEmpty()) {
            $this->once('failed', 'Seller optimizer: '.$failed->count().' save(s) did not take', 'These SKUs keep their old seller until the next run: '
                .$failed->map(fn ($d) => "{$d->sku} → {$d->to_seller} ({$d->outcome})")->implode('; ').'.'.$page);
        }

        if ($decisions->contains('outcome', DigiflazzSellerDecision::DEFERRED)) {
            $this->once('deferred', 'Seller optimizer ran out of time', 'It stopped saving after '.SellerOptimizer::SAVE_BUDGET_MINUTES.' minutes; the next run carries on.'.$page);
        }
    }

    private function once(string $kind, string $subject, string $message): void
    {
        $day = CarbonImmutable::now(MalaysiaTime::TIMEZONE)->toDateString();

        if (Cache::add("seller-optimizer-alert:{$kind}:{$day}", true, now()->addDays(2))) {
            $this->alerter->alert($subject, $message, 'Seller optimizer');
        }
    }
}
