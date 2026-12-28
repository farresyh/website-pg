<?php

namespace App\Services\Fulfillment;

use App\Models\Order;
use App\Models\OrderResendAttempt;
use App\Models\Package;
use App\Models\SupplierProduct;
use App\Services\Catalog\PackageAvailability;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\OrderStatusService;
use App\Services\Sandbox\SandboxSupplierAdapter;
use App\Services\Supplier\SupplierAdapterFactory;
use App\Services\Sync\SupplierSyncPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * ADR-147 decisions 9-14: what happens to a confirmed Gagal that means "this
 * seller is unavailable" before the order is ever written Failed. Failed is
 * not private here (reseller webhook, bot message, status page, the
 * every-minute wallet refund), so this decides first, under the caller's
 * order lock:
 *
 *  - failover: once per order, swap to the cheapest sibling package (same
 *    game, same denomination or catalog code, API supplier, not a combo)
 *    whose cost leaves the platform at least its channel's floor;
 *  - hold: on rc 58 with no sibling, wait for the package's stored cutoff to
 *    end, once, only if it ends within the supplier's hold cap.
 *
 * Either way the order goes back to NotStarted with no reference (the next
 * attempt is a fresh first submit, as ADR-102 decision 9 already allows
 * after a confirmed Gagal) and the caller dispatches FulfillOrderJob after
 * commit. Null means neither applies: the caller writes Failed as before.
 *
 * Never on a combo (ADR-094 decision 10), a joki order, or an admin's own
 * package resend: those are the caller's to exclude.
 */
final class OrderFailoverService
{
    public const FAILOVER = 'failover';

    public const HOLD = 'hold';

    private const SANDBOX_HOLD_MINUTES = 2;

    public function __construct(
        private readonly OrderStatusService $orderStatus = new OrderStatusService,
        private readonly PackageAvailability $availability = new PackageAvailability,
    ) {}

    /**
     * @param  array<string, mixed>|null  $supplierResponse  the refusal, kept on the order as evidence
     * @return CarbonImmutable|null when the next attempt may run, or null to fail as before
     */
    public function requeue(Order $locked, ?string $errorCode, ?array $supplierResponse): ?CarbonImmutable
    {
        $supplier = $locked->supplier;

        // From an attempt in flight only: a NeedsReview order is an admin's.
        $inFlight = in_array($locked->delivery_status, [DeliveryStatus::Processing, DeliveryStatus::Pending], true);

        // ADR-160 decision 2: a test order is held for a moment, whatever its
        // supplier's real cutoff, and never moved to another package.
        if ($locked->is_test) {
            if (! $inFlight || $errorCode !== SandboxSupplierAdapter::CUTOFF_CODE || $locked->isCombo()) {
                return null;
            }

            $this->hold($locked, $until = CarbonImmutable::now()->addMinutes(self::SANDBOX_HOLD_MINUTES), $supplierResponse);

            return $until;
        }

        if (! $inFlight || ! SupplierAdapterFactory::failsOverOn($supplier, $errorCode) || $locked->isCombo() || $locked->isJoki() || $locked->package === null) {
            return null;
        }

        $policy = SupplierSyncPolicy::for($supplier);
        $now = CarbonImmutable::now();

        if (! $this->hasFailedOver($locked) && ($sibling = $this->sibling($locked, $policy, $now)) !== null) {
            $this->failOver($locked, $sibling, (string) $errorCode, $supplierResponse);

            return $now;
        }

        if (SupplierAdapterFactory::isScheduledCutoff($supplier, $errorCode) && $locked->fulfil_not_before === null
            && ($until = $this->holdUntil($locked->package, $policy, $now)) !== null) {
            $this->hold($locked, $until, $supplierResponse);

            return $until;
        }

        return null;
    }

    /** Decision 11: once per order, counted under the lock so a re-dispatch can't loop it. */
    private function hasFailedOver(Order $locked): bool
    {
        return OrderResendAttempt::query()->where('order_id', $locked->id)->where('attempt_type', self::FAILOVER)->exists();
    }

    private function sibling(Order $locked, SupplierSyncPolicy $policy, CarbonImmutable $now): ?Package
    {
        $current = $locked->package;

        $query = Package::query()
            ->where('game_id', $locked->game_id)
            ->where('is_active', true)
            ->where('is_combo', false)
            ->where('id', '!=', $current->id)
            // An active API supplier only: a manual supplier or a joki pool is a person.
            ->whereHas('supplier', fn ($q) => $q->apiBacked()->where('is_active', true));

        if ($current->denomination !== null) {
            $query->where('denomination', $current->denomination);
        } elseif ($current->catalog_code !== null) {
            $query->where('catalog_code', $current->catalog_code);
        } else {
            return null;
        }

        $floor = $policy->failoverFloorSen($locked->wallet_reseller_id !== null, $locked->selling_price);
        $candidates = $query->get();
        $gateCost = $this->gateCosts($candidates);
        $qualifying = $candidates
            ->filter(fn (Package $p) => Order::residualProfit($locked->selling_price, $gateCost[$p->id], $locked->affiliate_profit) >= $floor)
            ->values();

        return $qualifying->isEmpty() ? null : $this->availability->snapshot($qualifying, $now)->cheapest($qualifying, fn (Package $p) => $gateCost[$p->id]);
    }

    /**
     * Decision 12: the higher of the catalog cost and the supplier's latest
     * synced price, since a held rise (ADR-138) or landed-cost drift can
     * leave catalog cost below what the supplier charges.
     *
     * @param  Collection<int, Package>  $packages
     * @return Collection<int, int> gate cost keyed by package id
     */
    private function gateCosts(Collection $packages): Collection
    {
        if ($packages->isEmpty()) {
            return collect();
        }

        $prices = SupplierProduct::query()
            ->whereIn('supplier_id', $packages->pluck('supplier_id')->unique())
            ->whereIn('external_ref', $packages->pluck('supplier_package_ref')->unique())
            ->get(['supplier_id', 'external_ref', 'price_sen'])
            ->mapWithKeys(fn (SupplierProduct $row) => ["{$row->supplier_id}|{$row->external_ref}" => (int) $row->price_sen]);

        return $packages->mapWithKeys(fn (Package $p) => [
            $p->id => max($p->cost_price, $prices["{$p->supplier_id}|{$p->supplier_package_ref}"] ?? 0),
        ]);
    }

    /**
     * Decision 14 and the founder's answers (2026-11-22): hold only when the
     * stored window is known and ends within the cap; otherwise fail now.
     */
    private function holdUntil(Package $package, SupplierSyncPolicy $policy, CarbonImmutable $now): ?CarbonImmutable
    {
        if ($policy->holdCapMinutes === 0) {
            return null;
        }

        $end = $this->availability->snapshot(collect([$package]), $now)->availableAt($package);

        return $end !== null && $end->lessThanOrEqualTo($now->addMinutes($policy->holdCapMinutes)) ? $end : null;
    }

    /** @param  array<string, mixed>|null  $supplierResponse */
    private function failOver(Order $locked, Package $sibling, string $errorCode, ?array $supplierResponse): void
    {
        $costBefore = $locked->cost_price;
        $fromRef = $locked->supplier_product_ref;

        // The admin resend's money core and swap write (ResendImpact): the
        // affiliate share kept, cost_price following the package sent.
        ResendImpact::of($locked, $sibling)->apply($locked, $sibling);
        $this->requeueOrder($locked, $supplierResponse);

        OrderResendAttempt::query()->create([
            'order_id' => $locked->id,
            'attempt_type' => self::FAILOVER,
            'package_id' => $sibling->id,
            'cost_price_sen' => $locked->cost_price,
            'standard_selling_price_sen' => $sibling->standard_selling_price,
            'price_diff_sen' => $locked->cost_price - $costBefore,
            // Closed by the next attempt (DeliveryAttempts::recordOrder()).
            'outcome' => 'pending',
            'note' => "Automatic failover after rc {$errorCode}: {$fromRef} to {$sibling->supplier_package_ref}",
        ]);

        Log::warning('Delivery refused by an unavailable seller: failing over to a sibling package', [
            'error_code' => $errorCode,
            'from_ref' => $fromRef,
            'to_package_id' => $sibling->id,
            'platform_profit' => $locked->platform_profit,
        ]);
    }

    /** @param  array<string, mixed>|null  $supplierResponse */
    private function hold(Order $locked, CarbonImmutable $until, ?array $supplierResponse): void
    {
        $this->requeueOrder($locked, $supplierResponse, ['fulfil_not_before' => $until]);

        OrderResendAttempt::query()->create([
            'order_id' => $locked->id,
            'attempt_type' => self::HOLD,
            'package_id' => $locked->package_id,
            'cost_price_sen' => $locked->cost_price,
            'standard_selling_price_sen' => $locked->standard_selling_price,
            'price_diff_sen' => null,
            'outcome' => 'pending',
            'note' => 'Held through the supplier\'s cutoff (rc 58) until '.$until->toIso8601ZuluString(),
        ]);

        Log::warning('Delivery refused inside a scheduled cutoff: holding the order until it ends', ['until' => $until->toIso8601ZuluString()]);
    }

    /**
     * @param  array<string, mixed>|null  $supplierResponse
     * @param  array<string, mixed>  $extra
     */
    private function requeueOrder(Order $locked, ?array $supplierResponse, array $extra = []): void
    {
        $locked->update([
            'delivery_status' => $this->orderStatus->requeueAfterConfirmedFailure($locked->delivery_status)->value,
            // The refused reference is confirmed dead: the next attempt mints a fresh one.
            'reference_number' => null,
            'supplier_response' => $supplierResponse,
            ...$extra,
        ]);
    }
}
