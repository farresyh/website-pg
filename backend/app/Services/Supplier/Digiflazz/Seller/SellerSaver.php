<?php

namespace App\Services\Supplier\Digiflazz\Seller;

use App\Models\DigiflazzSellerDecision;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * ADR-146 Phase 2 (2026-11-29 addendum): saves one panel product's switches
 * at Digiflazz and checks them afterwards. The optimizer decides; this only
 * applies what was decided, one code per call (Q4).
 *
 * The panel refuses a seller another code of the product holds, so a code is
 * saved only once its target is free. When every pending target is held by
 * another pending code, the pair is a cycle (an inverted pair): the last code
 * stands on a third seller first, as decision 6 and addendum item 14 set out.
 * Every save reads that code's seller list again first (S1), so a price that
 * moved since the read, or a seller that stopped serving, is not saved.
 */
final class SellerSaver
{
    public function __construct(
        private readonly PanelClient $client,
        private readonly CarbonImmutable $deadline,
        private readonly int $cutoffBufferMinutes,
    ) {}

    /**
     * @param  list<array{id: string, code: string, seller: string, raw: array<string, mixed>}>  $rows  every code of one panel product
     * @param  list<DigiflazzSellerDecision>  $switches  this product's switch rows, PG1 first
     * @return bool false once the time budget is spent (S2): the caller saves nothing more
     */
    public function saveProduct(array $rows, array $switches): bool
    {
        $rowByCode = collect($rows)->keyBy('code');
        $holder = collect($rows)->mapWithKeys(fn (array $r) => [$r['code'] => $r['seller']])->all();
        $pending = collect($switches)->keyBy('sku')->all();

        while ($pending !== []) {
            if (CarbonImmutable::now()->greaterThan($this->deadline)) {
                foreach ($pending as $d) {
                    $d->update(['outcome' => DigiflazzSellerDecision::DEFERRED]);
                }

                return false;
            }

            $heldBy = fn (DigiflazzSellerDecision $d) => array_search($d->to_seller, array_diff_key($holder, [$d->sku => true]), true);
            $ready = collect($pending)->first(fn (DigiflazzSellerDecision $d) => $heldBy($d) === false);

            if ($ready !== null) {
                unset($pending[$ready->sku]);

                if ($this->saveOne($rowByCode[$ready->sku], $ready)) {
                    $holder[$ready->sku] = $ready->to_seller;
                }

                continue;
            }

            // A target held by a code that won't move (it failed, is pinned, or is off in the panel) can't be freed.
            $blocked = collect($pending)->first(fn (DigiflazzSellerDecision $d) => ! isset($pending[$heldBy($d)]));

            if ($blocked !== null) {
                unset($pending[$blocked->sku]);
                $this->fail($blocked, DigiflazzSellerDecision::STALE, 'its seller is still held by '.$heldBy($blocked));

                continue;
            }

            // A cycle: the last pending code stands on a third seller, then the others can move.
            $last = end($pending);
            $third = $this->thirdSeller($rowByCode[$last->sku], [...array_values($holder), ...collect($pending)->pluck('to_seller')->all()]);
            $errors = $third === null ? ['no third seller to stand on'] : $this->client->save($rowByCode[$last->sku]['raw'], $third);

            if ($errors !== null) {
                foreach ($pending as $d) {
                    $this->fail($d, DigiflazzSellerDecision::REJECTED, 'swap: '.implode('; ', $errors));
                }

                return true;
            }

            $holder[$last->sku] = $third['seller'];
        }

        return true;
    }

    /**
     * The read-back (Q5): a saved code counts only once the panel lists it on
     * the chosen seller SKU.
     *
     * @param  list<DigiflazzSellerDecision>  $saved
     */
    public function verify(array $saved): void
    {
        if ($saved === []) {
            return;
        }

        $now = collect($this->client->gameProducts())->keyBy('code');

        foreach ($saved as $d) {
            $d->update(['outcome' => ($now[$d->sku]['sellerSkuId'] ?? null) === $d->to_seller_sku_id
                ? DigiflazzSellerDecision::ACCEPTED
                : DigiflazzSellerDecision::NOT_APPLIED]);
        }
    }

    /** @param  array{id: string, code: string, raw: array<string, mixed>}  $row */
    private function saveOne(array $row, DigiflazzSellerDecision $d): bool
    {
        $fresh = collect($this->client->sellerRows($row['id']))->firstWhere('id', $d->to_seller_sku_id);
        $offer = $fresh === null ? null : SellerOffer::fromPanel($fresh);

        if ($offer === null || $offer->unavailableReason(CarbonImmutable::now(), $this->cutoffBufferMinutes) !== null || $offer->priceIdr > $d->to_price_idr) {
            $this->fail($d, DigiflazzSellerDecision::STALE, $offer === null ? 'seller SKU gone' : "now Rp{$offer->priceIdr}, ".($offer->unavailableReason(CarbonImmutable::now(), $this->cutoffBufferMinutes) ?? 'dearer'));

            return false;
        }

        $errors = $this->client->save($row['raw'], $fresh);

        if ($errors !== null) {
            $this->fail($d, DigiflazzSellerDecision::REJECTED, implode('; ', $errors));

            return false;
        }

        $d->update(['outcome' => DigiflazzSellerDecision::SAVED]);

        return true;
    }

    /**
     * The cheapest seller SKU that can serve and that no code of the product
     * holds or is about to take, read fresh.
     *
     * @param  array{id: string}  $row
     * @param  list<string>  $taken  seller names
     * @return array<string, mixed>|null
     */
    private function thirdSeller(array $row, array $taken): ?array
    {
        return collect($this->client->sellerRows($row['id']))
            ->filter(fn (array $s) => ! in_array($s['seller'] ?? null, $taken, true)
                && SellerOffer::fromPanel($s)->unavailableReason(CarbonImmutable::now(), $this->cutoffBufferMinutes) === null)
            ->sortBy(fn (array $s) => (int) $s['price'])
            ->first();
    }

    private function fail(DigiflazzSellerDecision $d, string $outcome, string $why): void
    {
        $d->update(['outcome' => $outcome]);
        Log::warning('Seller optimizer: switch not saved', ['sku' => $d->sku, 'to' => $d->to_seller, 'outcome' => $outcome, 'why' => $why]);
    }
}
