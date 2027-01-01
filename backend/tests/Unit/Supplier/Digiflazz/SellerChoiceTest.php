<?php

namespace Tests\Unit\Supplier\Digiflazz;

use App\Services\Supplier\Digiflazz\Seller\SellerChoice;
use App\Services\Supplier\Digiflazz\Seller\SellerDecision;
use App\Services\Supplier\Digiflazz\Seller\SellerOffer;
use App\Services\Supplier\Digiflazz\Seller\SkuState;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * ADR-146 decisions 1, 2, 4, 6, 15, 20–22: which seller each SKU of a
 * PG1/PG2 pair (or a single SKU) should hold. Pure: no panel, no database.
 */
class SellerChoiceTest extends TestCase
{
    private CarbonImmutable $at;

    protected function setUp(): void
    {
        parent::setUp();
        // 12:00 WIB.
        $this->at = CarbonImmutable::parse('2026-11-23 05:00:00', 'UTC');
    }

    private function offer(string $seller, int $price, array $over = []): SellerOffer
    {
        return SellerOffer::fromPanel(array_merge([
            'id' => $seller, 'seller' => $seller, 'price' => $price, 'stock' => 0, 'unlimited_stock' => true,
            'start_cut_off' => '00:00', 'end_cut_off' => '00:00', 'status' => true, 'status_sellerSku' => 1,
            'reviewAvg' => 4.5, 'rating_qty' => '10+', 'multi' => true, 'seller_details' => ['sla' => 'H+0'],
        ], $over));
    }

    /** @param  list<SellerOffer>  $offers */
    private function sku(string $sku, string $current, int $currentPrice, array $offers, bool $enabled = true, ?string $currentSkuId = null, bool $sold = true): SkuState
    {
        return new SkuState($sku, $current, $currentSkuId ?? $current, $currentPrice, $offers, $enabled, $sold);
    }

    private function choice(string $policy = SellerChoice::AUTO, array $trusted = [], array $pins = [], float $riseCapPct = 30): SellerChoice
    {
        return new SellerChoice($policy, $trusted, $pins, $riseCapPct, $this->at, 5);
    }

    /** @param  list<SellerDecision>  $decisions */
    private function bySku(array $decisions): array
    {
        return collect($decisions)->keyBy('sku')->all();
    }

    private function market(): array
    {
        return [$this->offer('A', 100), $this->offer('B', 110), $this->offer('C', 120), $this->offer('D', 130)];
    }

    public function test_a_pair_on_neither_of_the_two_cheapest_moves_pg1_to_cheapest_and_pg2_to_second(): void
    {
        $d = $this->bySku($this->choice()->decide([
            $this->sku('X_PG1', 'C', 120, $this->market()),
            $this->sku('X_PG2', 'D', 130, $this->market()),
        ]));

        $this->assertSame(['switch', 'cheaper', 'C', 'A'], [$d['X_PG1']->action, $d['X_PG1']->reason, $d['X_PG1']->fromSeller, $d['X_PG1']->toSeller]);
        $this->assertSame(['switch', 'B', 110], [$d['X_PG2']->action, $d['X_PG2']->toSeller, $d['X_PG2']->toPriceIdr]);
    }

    /** 2027-01-01 addendum: a code we sell chooses first, whatever its PG number. */
    public function test_the_code_we_sell_takes_the_cheapest_seller_before_one_we_do_not(): void
    {
        $d = $this->bySku($this->choice()->decide([
            $this->sku('X_PG1', 'C', 120, $this->market(), sold: false),
            $this->sku('X_PG2', 'D', 130, $this->market()),
        ]));

        $this->assertSame(['B', 'A'], [$d['X_PG1']->toSeller, $d['X_PG2']->toSeller]);
    }

    public function test_a_pair_on_the_two_cheapest_in_the_right_order_is_left_alone(): void
    {
        $this->assertSame([], $this->choice()->decide([
            $this->sku('X_PG1', 'A', 100, $this->market()),
            $this->sku('X_PG2', 'B', 110, $this->market()),
        ]));
    }

    /** Founder, 2026-11-23: combos are built per PG family, so PG1 must hold the cheapest even when the pair is merely inverted. */
    public function test_an_inverted_pair_is_swapped_so_pg1_holds_the_cheapest(): void
    {
        $d = $this->bySku($this->choice()->decide([
            $this->sku('X_PG1', 'B', 110, $this->market()),
            $this->sku('X_PG2', 'A', 100, $this->market()),
        ]));

        $this->assertSame(['switch', 'cheaper', 'A'], [$d['X_PG1']->action, $d['X_PG1']->reason, $d['X_PG1']->toSeller]);
        $this->assertSame(['switch', 'pair_order', 'B', 110], [$d['X_PG2']->action, $d['X_PG2']->reason, $d['X_PG2']->toSeller, $d['X_PG2']->toPriceIdr]);
    }

    public function test_when_pg2_holds_the_cheapest_pg1_takes_it_and_pg2_the_second(): void
    {
        $d = $this->bySku($this->choice()->decide([
            $this->sku('X_PG1', 'D', 130, $this->market()),
            $this->sku('X_PG2', 'A', 100, $this->market()),
        ]));

        $this->assertSame(['A', 'B'], [$d['X_PG1']->toSeller, $d['X_PG2']->toSeller]);
    }

    public function test_a_seller_tied_on_price_with_the_cheapest_stays(): void
    {
        $offers = [$this->offer('A', 100), $this->offer('Tie', 100), $this->offer('B', 110)];

        $this->assertSame([], $this->choice()->decide([
            $this->sku('X_PG1', 'Tie', 100, $offers),
            $this->sku('X_PG2', 'A', 100, $offers),
        ]));
    }

    /** The panel refuses one seller on two codes: PG1 can't take the only seller while PG2 has nowhere else to go. */
    public function test_pg1_does_not_take_the_only_seller_from_a_pg2_with_nowhere_to_go(): void
    {
        $offers = [$this->offer('A', 100), $this->offer('C', 120, ['status' => false])];

        $d = $this->bySku($this->choice()->decide([
            $this->sku('X_PG1', 'C', 120, $offers),
            $this->sku('X_PG2', 'A', 100, $offers),
        ]));

        $this->assertSame(['X_PG1'], array_keys($d));
        $this->assertSame(['skip', 'no_seller_available'], [$d['X_PG1']->action, $d['X_PG1']->reason]);
    }

    public function test_a_single_sku_takes_the_cheapest_and_never_moves_to_a_dearer_seller_while_its_own_serves(): void
    {
        $d = $this->choice()->decide([$this->sku('S', 'B', 110, $this->market())]);
        $this->assertSame('A', $d[0]->toSeller);

        $this->assertSame([], $this->choice()->decide([$this->sku('S', 'A', 100, $this->market())]));
    }

    public function test_unavailable_sellers_are_skipped(): void
    {
        $offers = [
            $this->offer('Inactive', 50, ['status_sellerSku' => 0]),
            $this->offer('NoStock', 51, ['unlimited_stock' => false, 'stock' => 0]),
            $this->offer('Cutoff', 52, ['start_cut_off' => '11:30', 'end_cut_off' => '13:0']),
            $this->offer('RatedOne', 53, ['reviewAvg' => 1]),
            $this->offer('Unrated', 60, ['reviewAvg' => 0, 'rating_qty' => '<10']),
            $this->offer('A', 100),
        ];

        $d = $this->choice()->decide([$this->sku('S', 'A', 100, $offers)]);

        $this->assertSame('Unrated', $d[0]->toSeller, 'a seller with no rating yet stays allowed');
    }

    public function test_a_cutoff_starting_within_the_buffer_counts_as_in_cutoff(): void
    {
        $offers = [$this->offer('Soon', 50, ['start_cut_off' => '12:3', 'end_cut_off' => '13:0']), $this->offer('A', 100)];

        $this->assertSame([], $this->choice()->decide([$this->sku('S', 'A', 100, $offers)]));
    }

    public function test_when_the_current_seller_cannot_serve_it_switches_even_to_a_dearer_one_within_the_cap(): void
    {
        $offers = [$this->offer('A', 100, ['status_sellerSku' => 0]), $this->offer('B', 125)];

        $d = $this->choice()->decide([$this->sku('S', 'A', 100, $offers)]);

        $this->assertSame(['switch', 'current_unavailable', 'B', 125], [$d[0]->action, $d[0]->reason, $d[0]->toSeller, $d[0]->toPriceIdr]);
    }

    public function test_a_current_seller_missing_from_the_list_counts_as_unavailable(): void
    {
        $d = $this->choice()->decide([$this->sku('S', 'Gone', 100, [$this->offer('B', 120)])]);

        $this->assertSame(['current_unavailable', 'B'], [$d[0]->reason, $d[0]->toSeller]);
    }

    public function test_a_replacement_dearer_than_the_rise_cap_is_not_switched_to_and_is_reported(): void
    {
        $offers = [$this->offer('A', 100, ['status_sellerSku' => 0]), $this->offer('B', 131)];

        $d = $this->choice()->decide([$this->sku('S', 'A', 100, $offers)]);

        $this->assertSame(['skip', 'rise_cap', 'B', 131], [$d[0]->action, $d[0]->reason, $d[0]->toSeller, $d[0]->toPriceIdr]);
    }

    public function test_no_seller_available_at_all_is_reported(): void
    {
        $d = $this->choice()->decide([$this->sku('S', 'A', 100, [$this->offer('A', 100, ['status' => false])])]);

        $this->assertSame(['skip', 'no_seller_available'], [$d[0]->action, $d[0]->reason]);
    }

    public function test_only_one_distinct_seller_goes_to_pg1_and_pg2_is_left_as_it_is(): void
    {
        $only = [$this->offer('A', 100), $this->offer('Z', 90, ['status' => false])];

        $d = $this->bySku($this->choice()->decide([
            $this->sku('X_PG1', 'C', 120, $only),
            $this->sku('X_PG2', 'D', 130, $only),
        ]));

        $this->assertSame('A', $d['X_PG1']->toSeller);
        $this->assertSame(['skip', 'no_seller_available'], [$d['X_PG2']->action, $d['X_PG2']->reason]);
    }

    public function test_a_code_we_do_not_sell_is_never_touched_but_its_seller_is_off_limits_to_its_pair(): void
    {
        $d = $this->bySku($this->choice()->decide([
            $this->sku('X_PG1', 'C', 120, $this->market()),
            $this->sku('X_PG2', 'A', 100, $this->market(), enabled: false),
        ]));

        $this->assertSame(['X_PG1'], array_keys($d));
        $this->assertSame('B', $d['X_PG1']->toSeller);
    }

    public function test_a_pinned_sku_is_left_alone_and_its_seller_is_off_limits_to_its_pair(): void
    {
        $d = $this->bySku($this->choice(pins: ['X_PG2'])->decide([
            $this->sku('X_PG1', 'D', 130, $this->market()),
            $this->sku('X_PG2', 'A', 100, $this->market()),
        ]));

        $this->assertSame(['X_PG1'], array_keys($d));
        $this->assertSame('B', $d['X_PG1']->toSeller);
    }

    public function test_a_pinned_sku_whose_seller_cannot_serve_is_reported_not_moved(): void
    {
        $offers = [$this->offer('A', 100, ['status' => false]), $this->offer('B', 110)];

        $d = $this->choice(pins: ['S'])->decide([$this->sku('S', 'A', 100, $offers)]);

        $this->assertSame(['skip', 'pinned_unavailable', 'A'], [$d[0]->action, $d[0]->reason, $d[0]->fromSeller]);
    }

    public function test_manual_touches_nothing(): void
    {
        $this->assertSame([], $this->choice(SellerChoice::MANUAL)->decide([$this->sku('S', 'D', 130, $this->market())]));
    }

    public function test_trusted_list_picks_the_cheapest_trusted_seller(): void
    {
        $d = $this->choice(SellerChoice::TRUSTED, ['C', 'D'])->decide([$this->sku('S', 'D', 130, $this->market())]);

        $this->assertSame(['cheaper', 'C'], [$d[0]->reason, $d[0]->toSeller]);
    }

    public function test_trusted_list_moves_off_an_untrusted_seller_even_when_dearer_within_the_cap(): void
    {
        $d = $this->choice(SellerChoice::TRUSTED, ['B'])->decide([$this->sku('S', 'A', 100, $this->market())]);

        $this->assertSame(['switch', 'current_untrusted', 'B'], [$d[0]->action, $d[0]->reason, $d[0]->toSeller]);
    }

    public function test_trusted_list_with_no_trusted_seller_available_leaves_the_current_one_and_reports_it(): void
    {
        $d = $this->choice(SellerChoice::TRUSTED, ['Nobody'])->decide([$this->sku('S', 'A', 100, $this->market())]);

        $this->assertSame(['skip', 'no_trusted_available'], [$d[0]->action, $d[0]->reason]);
    }

    public function test_an_empty_trusted_list_behaves_as_manual(): void
    {
        $this->assertSame([], $this->choice(SellerChoice::TRUSTED, [])->decide([$this->sku('S', 'D', 130, $this->market())]));
    }

    public function test_a_missing_field_in_a_seller_row_is_a_shape_error(): void
    {
        $this->expectExceptionMessage('missing `reviewAvg`');

        SellerOffer::fromPanel(['id' => 'a1', 'seller' => 'A', 'price' => 1, 'stock' => 0, 'unlimited_stock' => true, 'start_cut_off' => '0:0', 'end_cut_off' => '0:0', 'status' => true, 'status_sellerSku' => 1, 'rating_qty' => '']);
    }

    /** A pair is the panel's product, whatever its codes look like (seen live: MLBB_GB_14820_PG1 with MLBB_GB_1420_PG2). */
    public function test_pg1_comes_first_by_its_suffix_not_by_the_rest_of_the_code(): void
    {
        $d = $this->bySku($this->choice()->decide([
            $this->sku('MLBB_GB_1420_PG2', 'D', 130, $this->market()),
            $this->sku('MLBB_GB_14820_PG1', 'C', 120, $this->market()),
        ]));

        $this->assertSame('A', $d['MLBB_GB_14820_PG1']->toSeller);
        $this->assertSame('B', $d['MLBB_GB_1420_PG2']->toSeller);
    }

    /**
     * One seller can list several seller SKUs for one product (seen live: KATYUSA PAYMENT at
     * Rp7,990, Rp7,980 and Rp7,000 for FF_ID_70). The current one is the SKU the row names.
     */
    public function test_the_current_price_is_the_chosen_seller_sku_not_the_first_with_that_name(): void
    {
        $offers = [
            $this->offer('KATYUSA', 7990, ['id' => 'k-pricey']),
            $this->offer('KATYUSA', 7000, ['id' => 'k-cheap']),
            $this->offer('Other', 7000),
        ];

        $this->assertSame([], $this->choice()->decide([$this->sku('S', 'KATYUSA', 7000, $offers, currentSkuId: 'k-cheap')]));
    }

    public function test_holding_a_dearer_sku_of_the_cheapest_seller_moves_to_its_cheaper_sku(): void
    {
        $offers = [$this->offer('KATYUSA', 7990, ['id' => 'k-pricey']), $this->offer('KATYUSA', 7000, ['id' => 'k-cheap']), $this->offer('Other', 7500)];

        $d = $this->choice()->decide([$this->sku('S', 'KATYUSA', 7990, $offers, currentSkuId: 'k-pricey')]);

        $this->assertSame(['switch', 'cheaper', 'KATYUSA', 7990, 7000], [$d[0]->action, $d[0]->reason, $d[0]->toSeller, $d[0]->fromPriceIdr, $d[0]->toPriceIdr]);
    }

    public function test_two_skus_of_one_seller_never_go_to_both_codes_of_a_pair(): void
    {
        $offers = [$this->offer('KATYUSA', 7000, ['id' => 'k1']), $this->offer('KATYUSA', 7100, ['id' => 'k2']), $this->offer('B', 7200), $this->offer('C', 9000)];

        $d = $this->bySku($this->choice()->decide([
            $this->sku('X_PG1', 'C', 9000, $offers),
            $this->sku('X_PG2', 'D', 9500, $offers),
        ]));

        $this->assertSame(['KATYUSA', 7000], [$d['X_PG1']->toSeller, $d['X_PG1']->toPriceIdr]);
        $this->assertSame('B', $d['X_PG2']->toSeller);
    }

    /**
     * Swapping an inverted pair needs a third seller for PG2 to stand on while PG1 takes its
     * seller (the panel refuses one seller on both codes). With none, the pair stays as it is.
     */
    public function test_an_inverted_pair_with_no_third_seller_is_reported_not_swapped(): void
    {
        $offers = [$this->offer('A', 100), $this->offer('B', 110)];

        $d = $this->choice()->decide([
            $this->sku('X_PG1', 'B', 110, $offers),
            $this->sku('X_PG2', 'A', 100, $offers),
        ]);

        $this->assertCount(1, $d);
        $this->assertSame(['X_PG1', 'skip', 'swap_needs_third_seller', 'A'], [$d[0]->sku, $d[0]->action, $d[0]->reason, $d[0]->toSeller]);
    }
}
