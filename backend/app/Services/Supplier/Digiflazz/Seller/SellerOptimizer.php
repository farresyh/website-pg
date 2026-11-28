<?php

namespace App\Services\Supplier\Digiflazz\Seller;

use App\Jobs\SyncSupplierPricesJob;
use App\Models\DigiflazzSellerDecision;
use App\Models\DigiflazzSellerPin;
use App\Models\DigiflazzSellerPolicy;
use App\Models\DigiflazzSellerRun;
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
 * ADR-146: reads every seller offered for every Digiflazz SKU we sell,
 * decides what it would switch (SellerChoice), stores the seller snapshot
 * and the decisions, and estimates the monthly saving (decision 19).
 *
 * Live (Phase 2, 2026-11-29 addendum) saves the switches of every Auto or
 * Trusted-list game through SellerSaver, then reads the panel back. Every
 * other game, and every game in Dry run, is reported and never saved. The
 * optimizer writes no money column: after a Live run that saved anything it
 * queues the ordinary full price sync, the one writer of package cost (Q2).
 * Its settings sit in the Digiflazz supplier's encrypted `api_config`
 * (decision 8), set only from the optimizer's own page.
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

    public const COOKIE_KEY = 'panel_session_cookie';

    public const MODE_KEY = 'seller_optimizer_mode';

    public const RISE_CAP_KEY = 'seller_optimizer_rise_cap_pct';

    public const DEFAULT_RISE_CAP_PCT = 30;

    public const SNAPSHOT_DAYS = 180;

    /** @param  Closure(string): PanelClient|null  $clientFactory  tests swap the panel */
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
     * The packages the optimizer reads (decision 3, revised 2026-11-23):
     * every Digiflazz package on sale, plus one switched off because
     * Digiflazz lists it inactive (`supplier_sync`). A dead seller is the
     * case most worth fixing, and ADR-147 puts the package back on sale at
     * the first sync that sees its product active. A package an admin
     * switched off stays out. Combos have no seller of their own.
     */
    public static function packagesInScope(Supplier $supplier): Builder
    {
        return Package::query()->where('supplier_id', $supplier->id)->where('is_combo', false)->whereNotNull('supplier_package_ref')
            ->where(fn (Builder $q) => $q->where('is_active', true)->orWhere('deactivated_reason', PackageActivation::SUPPLIER_SYNC));
    }

    public static function mode(Supplier $supplier): string
    {
        $mode = $supplier->api_config[self::MODE_KEY] ?? null;

        return in_array($mode, [self::MODE_DRY_RUN, self::MODE_LIVE], true) ? $mode : self::MODE_OFF;
    }

    /** A run older than this still marked running died without finishing (the lock has expired too). */
    public const STALE_RUN_MINUTES = 60;

    private const LOCK = 'digiflazz-seller-optimizer';

    /** A scheduled run. Null when the mode is Off, or another run holds the lock. */
    public function run(Supplier $supplier): ?DigiflazzSellerRun
    {
        if (self::mode($supplier) === self::MODE_OFF) {
            return null;
        }

        return $this->locked(fn () => $this->execute($supplier, DigiflazzSellerRun::query()->create(['mode' => self::mode($supplier), 'trigger' => 'schedule', 'status' => 'running', 'started_at' => now()])));
    }

    /** Run now: an admin queued a run; it saves only when it was queued in Live and the mode is still Live (Q9). */
    public function runRequested(Supplier $supplier): ?DigiflazzSellerRun
    {
        if (! DigiflazzSellerRun::query()->where('status', 'queued')->exists()) {
            return null;
        }

        return $this->locked(function () use ($supplier) {
            $run = DigiflazzSellerRun::query()->where('status', 'queued')->oldest('id')->first();

            if ($run === null) {
                return null;
            }

            $run->update(['status' => 'running', 'started_at' => now()]);

            return $this->execute($supplier, $run);
        });
    }

    /**
     * Run now: queue a run in the current mode (a Dry run when Off) for the
     * per-minute task. A run left queued or
     * running past STALE_RUN_MINUTES never finished (the scheduler or the
     * process died; the lock has expired too), so it is closed first with
     * that reason instead of blocking the button for good.
     *
     * @throws \RuntimeException when a run is already queued or running
     */
    public static function queueRun(): DigiflazzSellerRun
    {
        DigiflazzSellerRun::query()->whereIn('status', ['queued', 'running'])->where('started_at', '<', now()->subMinutes(self::STALE_RUN_MINUTES))
            ->update(['status' => 'stopped', 'stop_reason' => 'Did not finish within '.self::STALE_RUN_MINUTES.' minutes.', 'finished_at' => now()]);

        if (DigiflazzSellerRun::query()->whereIn('status', ['queued', 'running'])->exists()) {
            throw new \RuntimeException('A run is already queued or running.');
        }

        $mode = ($supplier = self::supplier()) !== null && self::mode($supplier) === self::MODE_LIVE ? self::MODE_LIVE : self::MODE_DRY_RUN;

        return DigiflazzSellerRun::query()->create(['mode' => $mode, 'trigger' => 'admin', 'status' => 'queued', 'started_at' => now()]);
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

        $cookie = trim((string) ($supplier->api_config[self::COOKIE_KEY] ?? ''));

        $client = null;

        try {
            if ($cookie === '') {
                throw PanelException::sessionExpired(0);
            }

            $client = ($this->clientFactory ?? fn (string $c) => new PanelClient($c))($cookie);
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
        } finally {
            // A stopped run still read pages that renewed the session; an expired one has nothing worth keeping.
            if ($client !== null && $run->status !== 'session_expired') {
                self::keepRenewedCookie($supplier, $cookie, $client->cookie());
            }
        }

        $run = $this->finish($run);
        $this->alerts->afterRun($run);

        return $run;
    }

    /**
     * Stores the cookies the panel renewed during a run, so the next run
     * starts from a live session. Only while the stored cookie is still the
     * one this run started with: a cookie the founder pasted meanwhile wins.
     */
    private static function keepRenewedCookie(Supplier $supplier, string $started, string $renewed): void
    {
        if ($renewed === $started) {
            return;
        }

        DB::transaction(function () use ($supplier, $started, $renewed) {
            $locked = Supplier::query()->lockForUpdate()->find($supplier->id);
            $config = $locked?->api_config ?? [];

            if (trim((string) ($config[self::COOKIE_KEY] ?? '')) === $started) {
                $locked->update(['api_config' => [...$config, self::COOKIE_KEY => $renewed]]);
            }
        });
    }

    private function read(Supplier $supplier, DigiflazzSellerRun $run, PanelClient $client): void
    {
        $at = CarbonImmutable::now();
        $packages = self::packagesInScope($supplier)->get(['id', 'game_id', 'supplier_package_ref'])->keyBy('supplier_package_ref');
        $policies = DigiflazzSellerPolicy::query()->get()->keyBy('game_id');
        $pins = DigiflazzSellerPin::query()->pluck('sku')->all();
        $units = $this->unitsSold($packages->pluck('id'));
        $pricelist = SupplierProduct::query()->where('supplier_id', $supplier->id)->whereIn('external_ref', $packages->keys())->pluck('raw_price', 'external_ref');
        $averageSen = $this->landedCost->averageSen($supplier);
        $riseCap = (float) ($supplier->api_config[self::RISE_CAP_KEY] ?? self::DEFAULT_RISE_CAP_PCT);
        $buffer = SupplierSyncPolicy::for($supplier)->cutoffBufferMinutes;
        // Saves only in a Live run while the mode is still Live, re-read now: a switch to Off or Dry run
        // between a Run now and its start must not save.
        $live = $run->mode === self::MODE_LIVE && self::mode($supplier->fresh()) === self::MODE_LIVE;
        $saver = $live ? new SellerSaver($client, CarbonImmutable::parse($run->started_at)->addMinutes(self::SAVE_BUDGET_MINUTES), $buffer) : null;
        $saved = [];

        // A SKU is ours when its package is in scope and the founder's switch for it in the panel is on.
        // Switched off there, Digiflazz lists it inactive and price sync takes it off sale; a new seller
        // would change nothing, so it is left alone like a SKU we don't sell (its seller still blocks its pair).
        $isOurs = fn (array $p): bool => $p['enabled'] && $packages->has($p['code']);

        // A pair is the panel's product: the panel refuses one seller on two codes of the same
        // product, and a few pairs' codes don't share a prefix (MLBB_GB_14820_PG1 / MLBB_GB_1420_PG2).
        $groups = collect($client->gameProducts())->groupBy('product');

        foreach ($groups as $rows) {
            $ours = $rows->filter($isOurs);

            if ($ours->isEmpty()) {
                continue;
            }

            $gameId = $packages[$ours->first()['code']]->game_id;
            $policy = SellerChoice::policyFor($policies->get($gameId)?->policy);
            $trusted = $policies->get($gameId)?->trusted_sellers ?? [];
            // A game Live doesn't save (Manual, or a Trusted list with no seller) is still read and
            // reported as Auto would decide it, so the page shows what switching it on would do (Q10).
            $saves = SellerChoice::saves($policy, $trusted);

            $states = $rows->map(function (array $p) use ($client, $packages, $run, $pricelist, $isOurs) {
                if (! $isOurs($p)) {
                    return new SkuState($p['code'], $p['seller'], $p['sellerSkuId'], $p['price'], [], false);
                }

                $offers = $client->sellers($p['id']);
                $run->skus_read++;
                $this->snapshot($p['code'], $offers);
                $this->checkPrice($run, $packages[$p['code']], $p, $pricelist->get($p['code']));

                return new SkuState($p['code'], $p['seller'], $p['sellerSkuId'], $p['price'], $offers, true);
            })->values()->all();

            $choice = new SellerChoice($saves ? $policy : SellerChoice::AUTO, $trusted, $pins, $riseCap, $at, $buffer);
            $switches = [];

            foreach ($choice->decide($states) as $decision) {
                $row = $this->record($run, $packages[$decision->sku], $decision, $units[$packages[$decision->sku]->id] ?? 0, $averageSen);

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
    private function checkPrice(DigiflazzSellerRun $run, Package $package, array $product, mixed $pricelistIdr): void
    {
        if ($pricelistIdr !== null && (int) round((float) $pricelistIdr) === $product['price']) {
            return;
        }

        $run->price_mismatches++;
        DigiflazzSellerDecision::query()->create([
            'run_id' => $run->id, 'package_id' => $package->id, 'game_id' => $package->game_id, 'sku' => $product['code'],
            'action' => 'mismatch', 'reason' => $pricelistIdr === null ? 'not_in_pricelist' : 'price_differs',
            'from_seller' => $product['seller'], 'from_price_idr' => $product['price'],
            'pricelist_price_idr' => $pricelistIdr === null ? null : (int) round((float) $pricelistIdr), 'outcome' => DigiflazzSellerDecision::DRY_RUN,
        ]);
    }

    private function record(DigiflazzSellerRun $run, Package $package, SellerDecision $d, int $units, ?float $averageSen): DigiflazzSellerDecision
    {
        // Decision 19: (current price − chosen price) × units sold in the last 30 days, at the landed cost rate.
        $saving = $d->action === SellerDecision::SWITCH && $averageSen !== null
            ? $this->landedCost->toCatalogSenAt($averageSen, (float) $d->fromPriceIdr * $units) - $this->landedCost->toCatalogSenAt($averageSen, (float) $d->toPriceIdr * $units)
            : null;

        $d->action === SellerDecision::SWITCH ? $run->switches++ : $run->skips++;

        return DigiflazzSellerDecision::query()->create([
            'run_id' => $run->id, 'package_id' => $package->id, 'game_id' => $package->game_id, 'sku' => $d->sku,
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

        foreach ([['orders', 'package_id'], ['order_delivery_legs', 'component_package_id']] as [$table, $column]) {
            foreach ($packageIds->chunk(1000) as $chunk) {
                DB::table($table)->whereIn($column, $chunk)->where('delivered_at', '>=', $since)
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
