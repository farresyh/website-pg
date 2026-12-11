<?php

namespace App\Services\Supplier\Digiflazz\Seller;

use App\Models\DigiflazzRelayDevice;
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
 *
 * The Chrome relay (2026-12-10 addendum, Q15) adds three kinds: no Chrome
 * came online for a queued run, Chrome needs a login or a click, and Chrome
 * stopped answering mid-run.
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
            $this->once('session', 'Seller optimizer: Chrome needs you', $run->stop_reason.' The run changed nothing after that point.'.$page);
        } elseif ($run->status === 'stopped' && str_starts_with((string) $run->stop_reason, 'No Chrome came online')) {
            $this->once('offline', 'Seller optimizer: no Chrome online', 'A run waited '.SellerOptimizer::QUEUE_WAIT_HOURS.' hours for the PekanGame Bot Chrome and was skipped. Check that the PC woke up and Chrome is open.'.$page);
        } elseif ($run->status === 'stopped' && str_starts_with((string) $run->stop_reason, PanelException::RELAY_LOST)) {
            $this->once('disconnected', 'Seller optimizer: Chrome disconnected', 'Chrome stopped answering mid-run (the PC slept or Chrome closed). Every SKU not yet saved was left as it is; the next run reads every SKU again from the first.'.$page);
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

    /** Q15: a Live run is waiting, and the only Chrome online is at a login page or a Cloudflare check. */
    public function chromeNeedsAttention(DigiflazzRelayDevice $device): void
    {
        $this->once('session', 'Seller optimizer: Chrome needs you', "The PekanGame Bot Chrome on \"{$device->name}\" is at "
            .($device->state === 'challenge' ? 'a Cloudflare check' : 'the login page').'. Open the Digiflazz panel tab there; the waiting run starts once it is ready.');
    }

    private function once(string $kind, string $subject, string $message): void
    {
        $day = CarbonImmutable::now(MalaysiaTime::TIMEZONE)->toDateString();

        if (Cache::add("seller-optimizer-alert:{$kind}:{$day}", true, now()->addDays(2))) {
            $this->alerter->alert($subject, $message, 'Seller optimizer');
        }
    }
}
