<?php

namespace App\Services\Supplier\Digiflazz\Seller;

use App\Jobs\SyncSupplierPricesJob;
use App\Models\DigiflazzRelayDevice;
use App\Models\DigiflazzSellerDecision;
use App\Models\DigiflazzSellerPin;
use App\Models\DigiflazzSellerPolicy;
use App\Models\DigiflazzSellerRun;
use App\Models\Order;
use App\Models\OrderDeliveryLeg;
use App\Models\Package;
use App\Models\PriceSyncRun;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Catalog\PackageActivation;
use App\Services\Currency\LandedCostRate;
use App\Services\Sync\SupplierSyncPolicy;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * ADR-146: reads every seller offered for every SKU switched on in the
 * Digiflazz panel, decides what it would switch (SellerChoice), stores the
 * seller snapshot and the decisions, and estimates the monthly saving
 * (decision 19).
 *
 * Live (Phase 2, 2026-11-29 addendum) saves the switches of every Auto or
 * Trusted-list game through SellerSaver, then reads the panel back. Every
 * other game, and every game in Dry run, is reported and never saved. The
 * optimizer writes no money column: after a Live run that saved anything it
 * queues the ordinary full price sync, the one writer of package cost (Q2).
 * Its settings sit in the Digiflazz supplier's encrypted `api_config`,
 * set only from the optimizer's own page.
 *
 * Every run reaches the panel through a Chrome extension in the founder's
 * browser (2026-12-10 addendum). The schedule and Run now only queue a run;
 * the per-minute task starts it once a Chrome is online and ready, and the
 * run records which Chrome serves it.
 */
final class SellerOptimizer
{
    public const MODE_OFF = 'off';

    public const MODE_DRY_RUN = 'dry_run';

    public const MODE_LIVE = 'live';

    /**
     * S2: a run stops saving this long after it started, well inside the
     * 60-minute lock, so two runs never save at once. The next run decides
     * again from the panel as it then stands.
     */
    public const SAVE_BUDGET_MINUTES = 45;

    public const MODE_KEY = 'seller_optimizer_mode';

    public const RISE_CAP_KEY = 'seller_optimizer_rise_cap_pct';

    public const DEFAULT_RISE_CAP_PCT = 30;

    public const SNAPSHOT_DAYS = 180;

    /** @param  Closure(): PanelClient|null  $clientFactory */
    public function __construct(
        private readonly LandedCostRate $landedCost,
        private readonly SellerOptimizerAlerts $alerts,
        private readonly ?Closure $clientFactory = null,
    ) {}

    public static function supplier(): ?Supplier
    {
        return Supplier::query()->where('driver', 'digiflazz')->first();
    }

    /**
     * Every Digiflazz package with a seller of its own (a combo has none).
     * It names a SKU's game and sales; the panel's own switch alone decides
     * what a run reads (2027-01-01 addendum).
     */
    public static function packages(Supplier $supplier): Builder
    {
        return Package::query()->where('supplier_id', $supplier->id)->where('is_combo', false)->whereNotNull('supplier_package_ref');
    }

    /** On sale, or off only because Digiflazz lists it inactive, which a new seller repairs (ADR-147). */
    private static function isSold(?Package $package): bool
    {
        return $package !== null && ($package->is_active || $package->deactivated_reason === PackageActivation::SUPPLIER_SYNC);
    }

    public static function mode(Supplier $supplier): string
    {
        $mode = $supplier->api_config[self::MODE_KEY] ?? null;

        return in_array($mode, [self::MODE_DRY_RUN, self::MODE_LIVE], true) ? $mode : self::MODE_OFF;
    }

    /** A run older than this still marked running died without finishing (the lock has expired too). */
    public const STALE_RUN_MINUTES = 60;

    /** Q6: how long a queued run waits for a Chrome to come online. */
    public const QUEUE_WAIT_HOURS = 3;

    private const LOCK = 'digiflazz-seller-optimizer';

    /** The schedule: queue a run in the current mode. Null when the mode is Off or a run is already queued or running. */
    public static function queueScheduled(Supplier $supplier): ?DigiflazzSellerRun
    {
        if (self::mode($supplier) === self::MODE_OFF) {
            return null;
        }

        try {
            return self::queueRun('schedule');
        } catch (\RuntimeException) {
            return null;
        }
    }

    /**
     * The per-minute task: start the oldest queued run once a Chrome is
     * online and ready (Q6). A Live run waiting on a Chrome that needs a
     * login or a click tells the founder (Q15). A Live run saves only when
     * the mode is still Live when it starts (Q9).
     */
    public function runRequested(Supplier $supplier): ?DigiflazzSellerRun
    {
        self::closeStale($this->alerts);

        $queued = DigiflazzSellerRun::query()->where('status', 'queued')->oldest('id')->first();

        if ($queued === null) {
            return null;
        }

        $device = DigiflazzRelayDevice::readyOne();

        if ($device === null) {
            $waiting = DigiflazzRelayDevice::query()->get()->first(fn (DigiflazzRelayDevice $d) => $d->isOnline());

            if ($waiting !== null && $queued->mode === self::MODE_LIVE) {
                $this->alerts->chromeNeedsAttention($waiting);
            }

            return null;
        }

        return $this->locked(function () use ($supplier, $device) {
            $run = DigiflazzSellerRun::query()->where('status', 'queued')->oldest('id')->first();

            if ($run === null) {
                return null;
            }

            $run->update(['status' => 'running', 'started_at' => now(), 'relay_device_id' => $device->id]);

            return $this->execute($supplier, $run);
        });
    }

    /**
     * Queue a run for the per-minute task: Run now (`admin`) or the schedule.
     * Its mode is the current one, a Dry run when Off (Q9). `$scope` narrows
     * it to one Digiflazz group (PanelGroups); null is every SKU.
     *
     * @throws \RuntimeException when a run is already queued or running; for the schedule, only when that run covers every SKU
     */
    public static function queueRun(string $trigger = 'admin', ?string $scope = null): DigiflazzSellerRun
    {
        self::closeStale(app(SellerOptimizerAlerts::class));

        // A scheduled run waits behind a narrowed one instead of being dropped for it: the lock runs them one at a time.
        if (DigiflazzSellerRun::query()->whereIn('status', ['queued', 'running'])->when($trigger === 'schedule', fn (Builder $q) => $q->whereNull('scope'))->exists()) {
            throw new \RuntimeException('A run is already queued or running.');
        }

        $mode = ($supplier = self::supplier()) !== null && self::mode($supplier) === self::MODE_LIVE ? self::MODE_LIVE : self::MODE_DRY_RUN;

        return DigiflazzSellerRun::query()->create(['mode' => $mode, 'trigger' => $trigger, 'scope' => $scope, 'status' => 'queued', 'started_at' => now()]);
    }

    /**
     * A run queued past QUEUE_WAIT_HOURS found no Chrome (Q6); one running
     * past STALE_RUN_MINUTES died without finishing (the process died; the
     * lock has expired too). Both are closed so they never block the queue.
     */
    private static function closeStale(SellerOptimizerAlerts $alerts): void
    {
        DigiflazzSellerRun::query()->where('status', 'queued')->where('started_at', '<', now()->subHours(self::QUEUE_WAIT_HOURS))->get()
            ->each(function (DigiflazzSellerRun $run) use ($alerts) {
                $run->update(['status' => 'stopped', 'stop_reason' => 'No Chrome came online within '.self::QUEUE_WAIT_HOURS.' hours.', 'finished_at' => now()]);
                $alerts->afterRun($run);
            });

        DigiflazzSellerRun::query()->where('status', 'running')->where('started_at', '<', now()->subMinutes(self::STALE_RUN_MINUTES))
            ->update(['status' => 'stopped', 'stop_reason' => 'Did not finish within '.self::STALE_RUN_MINUTES.' minutes.', 'finished_at' => now()]);
    }

    private function locked(Closure $work): ?DigiflazzSellerRun
    {
        $lock = Cache::lock(self::LOCK, self::STALE_RUN_MINUTES * 60);

        if (! $lock->get()) {
            return null;
        }

        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    private function execute(Supplier $supplier, DigiflazzSellerRun $run): DigiflazzSellerRun
    {
        DB::table('digiflazz_seller_offers')->where('seen_at', '<', now()->subDays(self::SNAPSHOT_DAYS))->delete();

        try {
            $client = ($this->clientFactory ?? fn () => new PanelClient(app(PanelRelay::class)))();
            $this->read($supplier, $run, $client);
            $run->status = 'completed';
        } catch (PanelException $e) {
            $run->status = $e->sessionExpired ? 'session_expired' : 'stopped';
            $run->stop_reason = $e->getMessage();
        } catch (Throwable $e) {
            $run->status = 'stopped';
            $run->stop_reason = $e->getMessage();
            $this->alerts->afterRun($this->finish($run));

            throw $e;
        }

        $run = $this->finish($run);
        $this->alerts->afterRun($run);

        return $run;
    }

    private function read(Supplier $supplier, DigiflazzSellerRun $run, PanelClient $client): void
    {
        $at = CarbonImmutable::now();
        $packages = self::packages($supplier)->get(['id', 'game_id', 'supplier_package_ref', 'is_active', 'deactivated_reason'])->keyBy('supplier_package_ref');
        $policies = DigiflazzSellerPolicy::query()->get()->keyBy('game_id');
        $pins = DigiflazzSellerPin::query()->pluck('sku')->all();
        $units = $this->unitsSold($packages->pluck('id'));
        $listed = SupplierProduct::query()->where('supplier_id', $supplier->id)->get(['external_ref', 'raw_price', 'group_label'])->keyBy('external_ref');
        $pricelist = $listed->map->raw_price;
        $averageSen = $this->landedCost->averageSen($supplier);
        $riseCap = (float) ($supplier->api_config[self::RISE_CAP_KEY] ?? self::DEFAULT_RISE_CAP_PCT);
        $buffer = SupplierSyncPolicy::for($supplier)->cutoffBufferMinutes;
        // Saves only in a Live run while the mode is still Live, re-read now: a switch to Off or Dry run
        // between a Run now and its start must not save.
        $live = $run->mode === self::MODE_LIVE && self::mode($supplier->fresh()) === self::MODE_LIVE;
        $saver = $live ? new SellerSaver($client, CarbonImmutable::parse($run->started_at)->addMinutes(self::SAVE_BUDGET_MINUTES), $buffer) : null;
        $saved = [];

        // A pair is the panel's product: the panel refuses one seller on two codes of the same
        // product, and a few pairs' codes don't share a prefix (MLBB_GB_14820_PG1 / MLBB_GB_1420_PG2).
        // A narrowed run takes or leaves a pair whole.
        $groups = collect($client->gameProducts())->groupBy('product')
            ->filter(fn (Collection $rows) => $rows->contains(fn (array $p) => PanelGroups::covers($run->scope, $listed->get($p['code'])?->group_label)));

        foreach ($groups as $rows) {
            // The founder's switch in the panel is the only scope, sold here or not (2027-01-01 addendum).
            // Switched off there, a new seller would change nothing; its seller still blocks its pair.
            if (! $rows->contains('enabled', true)) {
                continue;
            }

            $gameId = $rows->map(fn (array $p) => $packages->get($p['code'])?->game_id)->first(fn (?int $id) => $id !== null);
            $policy = SellerChoice::policyFor($policies->get($gameId)?->policy);
            $trusted = $policies->get($gameId)?->trusted_sellers ?? [];
            // A game Live doesn't save (Manual, or a Trusted list with no seller) is still read and
            // reported as Auto would decide it, so the page shows what switching it on would do (Q10).
            $saves = SellerChoice::saves($policy, $trusted);

            $states = $rows->map(function (array $p) use ($client, $packages, $run, $pricelist) {
                $package = $packages->get($p['code']);
                $sold = self::isSold($package);

                if (! $p['enabled']) {
                    return new SkuState($p['code'], $p['seller'], $p['sellerSkuId'], $p['price'] ?? 0, [], false, $sold);
                }

                $offers = $client->sellers($p['id']);
                $run->skus_read++;
                $this->snapshot($p['code'], $offers);
                // ADR-146 2026-12-18 addendum: a SKU with no seller has no panel price to check. The rise
                // cap then measures from the last price sync's price for it; with none, 0 skips it (SellerChoice).
                if ($p['price'] === null) {
                    $reference = $pricelist->get($p['code']);

                    return new SkuState($p['code'], $p['seller'], null, $reference === null ? 0 : (int) round((float) $reference), $offers, true, $sold);
                }

                $this->checkPrice($run, $package, $p, $pricelist->get($p['code']));

                return new SkuState($p['code'], $p['seller'], $p['sellerSkuId'], $p['price'], $offers, true, $sold);
            })->values()->all();

            $choice = new SellerChoice($saves ? $policy : SellerChoice::AUTO, $trusted, $pins, $riseCap, $at, $buffer);
            $switches = [];

            foreach ($choice->decide($states) as $decision) {
                $package = $packages->get($decision->sku);
                $row = $this->record($run, $package, $decision, $package === null ? 0 : $units[$package->id] ?? 0, $averageSen);

                if ($decision->action === SellerDecision::SWITCH) {
                    $switches[] = $row;
                }
            }

            if ($saver !== null && $saves && $switches !== []) {
                $saver = $saver->saveProduct($rows->values()->all(), $switches) ? $saver : null;
                $saved = [...$saved, ...array_filter($switches, fn (DigiflazzSellerDecision $d) => $d->outcome === DigiflazzSellerDecision::SAVED)];

                if ($saver === null) {
                    $run->stop_reason = 'Stopped saving after '.self::SAVE_BUDGET_MINUTES.' minutes; the next run carries on.';
                }
            }
        }

        // Q5: a save counts once the panel lists it; then the ordinary price sync brings package cost to the new seller (Q2).
        if ($saved !== []) {
            (new SellerSaver($client, CarbonImmutable::now(), $buffer))->verify($saved);
            $this->queuePriceSync();
        }
    }

    /** Q2: the same full sync the hourly schedule and the Sync now button queue; its lane has one worker, so it never overlaps one. */
    private function queuePriceSync(): void
    {
        SyncSupplierPricesJob::dispatch(PriceSyncRun::query()->create(['status' => 'queued', 'triggered_by' => 'seller-optimizer']));
    }

    /** @param  list<SellerOffer>  $offers  decision 16: a row only when a seller SKU's offer changed */
    private function snapshot(string $sku, array $offers): void
    {
        $last = DB::table('digiflazz_seller_offers')->where('sku', $sku)
            ->whereIn('id', DB::table('digiflazz_seller_offers')->where('sku', $sku)->whereNotNull('seller_sku_id')->selectRaw('MAX(id)')->groupBy('seller_sku_id'))
            ->pluck('fingerprint', 'seller_sku_id');

        $rows = [];
        foreach ($offers as $o) {
            if (($last[$o->skuId] ?? null) === $o->fingerprint()) {
                continue;
            }

            $rows[] = [
                'sku' => $sku, 'seller' => $o->seller, 'seller_sku_id' => $o->skuId, 'price_idr' => $o->priceIdr, 'review_avg' => $o->reviewAvg, 'rating_qty' => $o->ratingQty,
                'stock' => $o->stock, 'unlimited_stock' => $o->unlimitedStock, 'multi' => $o->multi, 'start_cut_off' => $o->startCutOff,
                'end_cut_off' => $o->endCutOff, 'sla' => $o->sla === null ? null : mb_substr($o->sla, 0, 255), 'status' => $o->status,
                'seller_sku_status' => $o->sellerSkuStatus, 'fingerprint' => $o->fingerprint(), 'seen_at' => now(),
            ];
        }

        if ($rows !== []) {
            DB::table('digiflazz_seller_offers')->insert($rows);
        }
    }

    /**
     * Decision 7: the panel's price for the current seller against the last
     * price sync's. A report only since the 2026-11-29 addendum (Q1): the
     * panel price is what Digiflazz charges, and it no longer gates Live.
     */
    private function checkPrice(DigiflazzSellerRun $run, ?Package $package, array $product, mixed $pricelistIdr): void
    {
        if ($pricelistIdr !== null && (int) round((float) $pricelistIdr) === $product['price']) {
            return;
        }

        $run->price_mismatches++;
        DigiflazzSellerDecision::query()->create([
            'run_id' => $run->id, 'package_id' => $package?->id, 'game_id' => $package?->game_id, 'sku' => $product['code'],
            'action' => 'mismatch', 'reason' => $pricelistIdr === null ? 'not_in_pricelist' : 'price_differs',
            'from_seller' => $product['seller'], 'from_price_idr' => $product['price'],
            'pricelist_price_idr' => $pricelistIdr === null ? null : (int) round((float) $pricelistIdr), 'outcome' => DigiflazzSellerDecision::DRY_RUN,
        ]);
    }

    private function record(DigiflazzSellerRun $run, ?Package $package, SellerDecision $d, int $units, ?float $averageSen): DigiflazzSellerDecision
    {
        // Decision 19: (current price − chosen price) × units sold in the last 30 days, at the landed cost rate.
        $saving = $d->action === SellerDecision::SWITCH && $averageSen !== null
            ? $this->landedCost->toCatalogSenAt($averageSen, (float) $d->fromPriceIdr * $units) - $this->landedCost->toCatalogSenAt($averageSen, (float) $d->toPriceIdr * $units)
            : null;

        $d->action === SellerDecision::SWITCH ? $run->switches++ : $run->skips++;

        return DigiflazzSellerDecision::query()->create([
            'run_id' => $run->id, 'package_id' => $package?->id, 'game_id' => $package?->game_id, 'sku' => $d->sku,
            'action' => $d->action, 'reason' => $d->reason, 'from_seller' => $d->fromSeller, 'from_price_idr' => $d->fromPriceIdr,
            'to_seller' => $d->toSeller, 'to_price_idr' => $d->toPriceIdr, 'to_seller_sku_id' => $d->toSkuId, 'units_30d' => $units,
            'estimated_monthly_saving_sen' => $saving, 'outcome' => DigiflazzSellerDecision::DRY_RUN,
        ]);
    }

    /** @return array<int, int> package id => units delivered in the last 30 days, plain orders and combo legs */
    private function unitsSold(Collection $packageIds): array
    {
        $since = now()->subDays(30);
        $units = [];

        foreach ([[Order::query()->real(), 'package_id'], [OrderDeliveryLeg::query()->ofRealOrder(), 'component_package_id']] as [$delivered, $column]) {
            foreach ($packageIds->chunk(1000) as $chunk) {
                $delivered->clone()->toBase()->whereIn($column, $chunk)->where('delivered_at', '>=', $since)
                    ->selectRaw("{$column} as id, COUNT(*) as n")->groupBy($column)->get()
                    ->each(function ($row) use (&$units) {
                        $units[$row->id] = ($units[$row->id] ?? 0) + $row->n;
                    });
            }
        }

        return $units;
    }

    private function finish(DigiflazzSellerRun $run): DigiflazzSellerRun
    {
        $run->finished_at = now();
        // S7: what every suggestion would save, and what the saves the panel accepted do save.
        $run->estimated_monthly_saving_sen = $run->status === 'completed'
            ? (int) $run->decisions()->where('action', SellerDecision::SWITCH)->sum('estimated_monthly_saving_sen')
            : null;
        $run->saved_monthly_saving_sen = $run->mode === self::MODE_LIVE
            ? (int) $run->decisions()->where('action', SellerDecision::SWITCH)->where('outcome', DigiflazzSellerDecision::ACCEPTED)->sum('estimated_monthly_saving_sen')
            : null;
        $run->save();

        return $run;
    }
}
