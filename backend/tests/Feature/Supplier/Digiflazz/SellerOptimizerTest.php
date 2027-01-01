<?php

namespace Tests\Feature\Supplier\Digiflazz;

use App\Models\DigiflazzSellerDecision;
use App\Models\DigiflazzSellerPolicy;
use App\Models\DigiflazzSellerRun;
use App\Models\Game;
use App\Models\Order;
use App\Models\Package;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Supplier\Digiflazz\Seller\SellerChoice;
use App\Services\Supplier\Digiflazz\Seller\SellerOptimizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\HttpPanelRelay;
use Tests\TestCase;

/**
 * ADR-146 Phase 1: a Dry run reads the panel (faked here with the shapes
 * read live 2026-11-23), records what it would switch, the price check and
 * the seller snapshot, and never calls the save endpoint.
 */
class SellerOptimizerTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $supplier;

    private Game $game;

    /** @var array<string, list<array<string, mixed>>> panel product id => its seller rows */
    private array $sellers = [];

    private int $sellerCalls = 0;

    /** How many seller reads the panel answers 500 before it answers again (run #109, 2026-12-19). */
    private int $sellerServerErrors = 0;

    private string $pg2Seller = 'AgenH2H com';

    private bool $pg2Enabled = true;

    private bool $notOursEnabled = false;

    /** The panel row Digiflazz shows once its seller withdrew the seller SKU: seller "-", no price (seen live 2026-12-18). */
    private bool $pg2SellerGone = false;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        HttpPanelRelay::use();

        $this->supplier = Supplier::query()->create([
            'name' => 'Digiflazz', 'slug' => 'digiflazz', 'driver' => 'digiflazz', 'currency' => 'MYR',
            'api_config' => [SellerOptimizer::MODE_KEY => SellerOptimizer::MODE_DRY_RUN],
        ]);
        $this->game = Game::query()->create(['name' => 'Heartopia', 'slug' => 'heartopia']);

        $this->sellers = [
            'P9' => [$this->seller('JAWA IMO', 8042), $this->seller('Cheap', 7000)],
            'P1' => [$this->seller('JAWA IMO', 8042), $this->seller('AgenH2H com', 8017), $this->seller('Cheap', 7000), $this->seller('Dead', 6000, ['status_sellerSku' => 0])],
            'P2' => [$this->seller('JAWA IMO', 8042), $this->seller('AgenH2H com', 8017), $this->seller('Cheap', 7000), $this->seller('Dead', 6000, ['status_sellerSku' => 0])],
        ];
    }

    private function seller(string $name, int $price, array $over = []): array
    {
        return array_merge([
            'id' => 'sku-'.$name, 'id_int' => 1, 'seller' => $name, 'seller_id' => 'y', 'price' => $price, 'seller_sku_code' => 'Z', 'stock' => 0,
            'start_cut_off' => '00:00', 'end_cut_off' => '00:00', 'faktur' => false, 'connectionType' => 'api', 'deskripsi' => '',
            'unlimited_stock' => true, 'multi' => true, 'multi_counter' => 999, 'seller_details' => ['jamCS' => '00:00 - 00:00', 'sla' => 'H+1'],
            'status_sellerSku' => 1, 'status' => true, 'reviewAvg' => 4.2, 'rating_qty' => '10+', 'full' => false,
        ], $over);
    }

    private function fakePanel(int $apiStatus = 200): void
    {
        Http::fake(function (Request $request) use ($apiStatus) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($request->method() !== 'GET') {
                $this->fail('A Dry run must never save at the panel.');
            }

            if ($path === '/buyer-area/product') {
                return Http::response('<html><head><meta content="tok123" name="csrf-token"></head></html>');
            }

            $this->assertSame('tok123', $request->header('X-CSRF-TOKEN')[0] ?? null);

            if ($apiStatus !== 200) {
                return Http::response(['message' => 'Unauthenticated.'], $apiStatus);
            }

            return match (true) {
                $path === '/api/v1/buyer/product/category' => Http::response(['data' => [['id' => 'C0', 'name' => 'Pulsa'], ['id' => 'G1', 'name' => 'Games']]]),
                $path === '/api/v1/buyer/product/category/G1/page' => Http::response(['data' => [
                    ['id' => 'P1', 'code' => 'HTP_GB_20_PG1', 'product_id' => 'PRD1', 'seller' => 'JAWA IMO', 'seller_sku_id' => 'sku-JAWA IMO', 'price' => 8042, 'status' => true],
                    $this->pg2SellerGone
                        ? ['id' => 'P2', 'code' => 'HTP_GB_20_PG2', 'product_id' => 'PRD1', 'seller' => '-', 'seller_sku_id' => null, 'price' => null, 'status' => true]
                        : ['id' => 'P2', 'code' => 'HTP_GB_20_PG2', 'product_id' => 'PRD1', 'seller' => $this->pg2Seller, 'seller_sku_id' => 'sku-'.$this->pg2Seller, 'price' => 8017, 'status' => $this->pg2Enabled],
                    ['id' => 'P9', 'code' => 'NOT_OURS_PG1', 'product_id' => 'PRD9', 'seller' => 'JAWA IMO', 'seller_sku_id' => 'sku-JAWA IMO', 'price' => 8042, 'status' => $this->notOursEnabled],
                    // A product slot with no SKU and no seller (seen live 2026-11-23: 6 of 1,595 rows).
                    ['id' => 'P0', 'code' => '', 'product_id' => 'PRD0', 'seller' => '-', 'price' => null, 'status' => false],
                ], 'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => 3]]),
                str_starts_with($path, '/api/v1/buyer/product/seller/') => (function () use ($path) {
                    $this->sellerCalls++;
                    if ($this->sellerServerErrors > 0) {
                        $this->sellerServerErrors--;

                        return Http::response('Server Error', 500);
                    }

                    return Http::response(['data' => $this->sellers[basename($path)] ?? $this->fail("unexpected seller read {$path}")]);
                })(),
                default => $this->fail("unexpected panel call {$path}"),
            };
        });
    }

    private function package(string $ref, float $pricelistIdr): Package
    {
        SupplierProduct::query()->create([
            'supplier_id' => $this->supplier->id, 'external_ref' => $ref, 'name' => $ref, 'raw_price' => $pricelistIdr, 'raw_currency' => 'IDR', 'last_synced_at' => now(),
        ]);

        return Package::query()->create([
            'game_id' => $this->game->id, 'name' => $ref, 'cost_price' => 200, 'standard_selling_price' => 250, 'is_active' => true,
            'supplier_id' => $this->supplier->id, 'supplier_package_ref' => $ref,
        ]);
    }

    private function optimizer(): SellerOptimizer
    {
        return app(SellerOptimizer::class);
    }

    public function test_a_dry_run_records_the_switch_its_saving_the_price_check_and_the_snapshot(): void
    {
        $pg1 = $this->package('HTP_GB_20_PG1', 8042);
        $pg2 = $this->package('HTP_GB_20_PG2', 8000); // the price list disagrees with the panel
        Order::factory()->count(3)->create(['package_id' => $pg1->id, 'delivered_at' => now()->subDays(2)]);
        Order::factory()->create(['package_id' => $pg1->id, 'delivered_at' => now()->subDays(40)]);
        $this->fakePanel();

        $run = HttpPanelRelay::runOnce($this->supplier);

        $this->assertSame('completed', $run->status);
        $this->assertSame([2, 1, 0, 1], [$run->skus_read, $run->switches, $run->skips, $run->price_mismatches]);

        // Cheapest (Cheap 7000) and second (AgenH2H 8017): PG2 already holds AgenH2H, so only PG1 moves.
        $switch = DigiflazzSellerDecision::query()->where('action', 'switch')->sole();
        $this->assertSame(['HTP_GB_20_PG1', 'cheaper', 'JAWA IMO', 8042, 'Cheap', 7000, 3, 'dry_run'],
            [$switch->sku, $switch->reason, $switch->from_seller, $switch->from_price_idr, $switch->to_seller, $switch->to_price_idr, $switch->units_30d, $switch->outcome]);
        // A MYR supplier at face value: (8042 − 7000) × 3 units × 100 sen.
        $this->assertSame(312600, $switch->estimated_monthly_saving_sen);
        $this->assertSame(312600, $run->estimated_monthly_saving_sen);

        $mismatch = DigiflazzSellerDecision::query()->where('action', 'mismatch')->sole();
        $this->assertSame(['HTP_GB_20_PG2', 8017, 8000], [$mismatch->sku, $mismatch->from_price_idr, $mismatch->pricelist_price_idr]);

        $this->assertSame(8, DB::table('digiflazz_seller_offers')->count());

        // A second run with nothing changed writes no new snapshot rows; one changed price writes one.
        $this->sellers['P1'][0]['price'] = 8100;
        HttpPanelRelay::runOnce($this->supplier);
        $this->assertSame(9, DB::table('digiflazz_seller_offers')->count());
    }

    public function test_off_reads_nothing_and_records_no_run(): void
    {
        $this->supplier->update(['api_config' => [SellerOptimizer::MODE_KEY => SellerOptimizer::MODE_OFF]]);
        Http::fake();

        $this->assertNull(HttpPanelRelay::runOnce($this->supplier));
        Http::assertNothingSent();
    }

    /** 2026-11-29 addendum Q10: a Manual game is read and reported as Auto would decide it, never saved. */
    public function test_a_manual_game_is_read_and_reported_as_auto_would_decide(): void
    {
        $this->package('HTP_GB_20_PG1', 8042);
        DigiflazzSellerPolicy::query()->create(['game_id' => $this->game->id, 'policy' => SellerChoice::MANUAL]);
        $this->fakePanel();

        $run = HttpPanelRelay::runOnce($this->supplier);

        $this->assertSame(['completed', 2, 2, 1], [$run->status, $run->skus_read, $this->sellerCalls, $run->switches]);
        $switch = $run->decisions()->where('action', 'switch')->sole();
        $this->assertSame(['Cheap', 'dry_run'], [$switch->to_seller, $switch->outcome]);
    }

    public function test_an_expired_session_stops_the_run_and_says_so(): void
    {
        $this->package('HTP_GB_20_PG1', 8042);
        $this->fakePanel(419);

        $run = HttpPanelRelay::runOnce($this->supplier);

        $this->assertSame('session_expired', $run->status);
        $this->assertStringContainsString('Log in to the panel', $run->stop_reason);
        $this->assertNull($run->estimated_monthly_saving_sen);
    }

    /** 2026-12-10 addendum Q8: a Cloudflare check Chrome could not pass stops the run and asks for the founder. */
    public function test_a_cloudflare_check_stops_the_run_as_needing_the_founder(): void
    {
        $this->package('HTP_GB_20_PG1', 8042);
        Http::fake(['*' => Http::response('<title>Just a moment...</title>', 403, ['cf-mitigated' => 'challenge'])]);

        $run = HttpPanelRelay::runOnce($this->supplier);

        $this->assertSame('session_expired', $run->status);
        $this->assertStringContainsString('Cloudflare', $run->stop_reason);
    }

    /** Run #109 (prod, 2026-12-19): one 500 on one seller list stopped a run 450 SKUs in; the same read answered 200 minutes later. */
    public function test_a_passing_panel_server_error_on_a_read_is_retried_and_the_run_goes_on(): void
    {
        $this->package('HTP_GB_20_PG1', 8042);
        $this->sellerServerErrors = 2;
        $this->fakePanel();

        $run = HttpPanelRelay::runOnce($this->supplier);

        $this->assertSame('completed', $run->status, (string) $run->stop_reason);
        Sleep::assertSlept(fn ($duration) => (int) $duration->totalSeconds === 5);
    }

    public function test_a_panel_server_error_that_lasts_still_stops_the_run(): void
    {
        $this->package('HTP_GB_20_PG1', 8042);
        $this->sellerServerErrors = 99;
        $this->fakePanel();

        $run = HttpPanelRelay::runOnce($this->supplier);

        $this->assertSame('stopped', $run->status);
        $this->assertStringContainsString('HTTP 500', $run->stop_reason);
    }

    public function test_an_unexpected_seller_shape_stops_the_run(): void
    {
        $this->package('HTP_GB_20_PG1', 8042);
        unset($this->sellers['P1'][1]['reviewAvg']);
        $this->fakePanel();

        $run = HttpPanelRelay::runOnce($this->supplier);

        $this->assertSame('stopped', $run->status);
        $this->assertStringContainsString('missing `reviewAvg`', $run->stop_reason);
    }

    public function test_run_now_runs_the_queued_run_even_when_the_mode_is_off_and_only_once(): void
    {
        $this->supplier->update(['api_config' => [SellerOptimizer::MODE_KEY => SellerOptimizer::MODE_OFF]]);
        $this->package('HTP_GB_20_PG1', 8042);
        $queued = DigiflazzSellerRun::query()->create(['mode' => 'dry_run', 'trigger' => 'admin', 'status' => 'queued', 'started_at' => now()]);
        $this->fakePanel();

        $this->assertNull(SellerOptimizer::queueScheduled($this->supplier), 'Off: no scheduled run');
        HttpPanelRelay::readyChrome();
        $run = $this->optimizer()->runRequested($this->supplier);

        $this->assertSame([$queued->id, 'completed', 'admin', 2], [$run->id, $run->status, $run->trigger, $run->skus_read]);
        $this->assertNull($this->optimizer()->runRequested($this->supplier), 'nothing left queued');
    }

    public function test_a_run_holding_the_lock_keeps_another_from_starting(): void
    {
        $this->package('HTP_GB_20_PG1', 8042);
        DigiflazzSellerRun::query()->create(['mode' => 'dry_run', 'trigger' => 'admin', 'status' => 'queued', 'started_at' => now()]);
        $this->fakePanel();
        HttpPanelRelay::readyChrome();
        $lock = Cache::lock('digiflazz-seller-optimizer', 60);
        $lock->get();

        $this->assertNull(SellerOptimizer::queueScheduled($this->supplier), 'one run queued is enough');
        $this->assertNull($this->optimizer()->runRequested($this->supplier));
        $this->assertSame(1, DigiflazzSellerRun::query()->count(), 'the queued run waits; the scheduled one is not recorded');

        $lock->release();
        $this->assertSame('completed', $this->optimizer()->runRequested($this->supplier)->status);
    }

    /** Decision 11: only the known no-seller shape is read; a row missing its fields still stops the run. */
    public function test_an_incomplete_product_row_still_stops_the_run(): void
    {
        $this->package('HTP_GB_20_PG1', 8042);
        Http::fake(fn (Request $request) => match (parse_url($request->url(), PHP_URL_PATH)) {
            '/buyer-area/product' => Http::response('<meta name="csrf-token" content="tok123">'),
            '/api/v1/buyer/product/category' => Http::response(['data' => [['id' => 'G1', 'name' => 'Games']]]),
            default => Http::response(['data' => [['id' => 'P1', 'code' => 'HTP_GB_20_PG1', 'seller' => '-', 'price' => null]], 'meta' => ['last_page' => 1]]),
        });

        $run = HttpPanelRelay::runOnce($this->supplier);

        $this->assertSame('stopped', $run->status);
        $this->assertStringContainsString('product list', $run->stop_reason);
    }

    /**
     * ADR-146 2026-11-23 addendum (scope): a package off because Digiflazz lists
     * it inactive (supplier_sync) is in scope, so a dead seller is replaced and
     * ADR-147 resells it. One the founder switched off in the panel is not
     * (the panel's own switch is the only one that counts, 2027-01-01 addendum).
     */
    public function test_a_package_off_at_the_supplier_is_repaired_and_one_off_in_the_panel_is_left_alone(): void
    {
        $this->pg2Seller = 'Dead';
        $this->sellers['P2'][3]['price'] = 8000; // within the rise cap of its replacement
        $this->package('HTP_GB_20_PG1', 8042);
        $pg2 = $this->package('HTP_GB_20_PG2', 8017);
        $pg2->update(['is_active' => false, 'deactivated_reason' => 'supplier_sync', 'deactivated_at' => now()]);
        $this->fakePanel();

        $run = HttpPanelRelay::runOnce($this->supplier);

        $this->assertSame(2, $run->skus_read);
        $fix = DigiflazzSellerDecision::query()->where('sku', 'HTP_GB_20_PG2')->where('action', 'switch')->sole();
        $this->assertSame(['current_unavailable', 'Dead', 'AgenH2H com'], [$fix->reason, $fix->from_seller, $fix->to_seller]);

        // The founder switched the product off in the panel: Digiflazz lists it inactive for that, not for its seller.
        $this->pg2Enabled = false;
        $run = HttpPanelRelay::runOnce($this->supplier);

        $this->assertSame(1, $run->skus_read, 'a product switched off in the panel is not read');
        $this->assertFalse(DigiflazzSellerDecision::query()->where('run_id', $run->id)->where('sku', 'HTP_GB_20_PG2')->exists());
    }

    /** ADR-146 2027-01-01 addendum: a code that is on in the panel is optimized whether an admin switched its package off or we have no package for it. */
    public function test_every_code_on_in_the_panel_is_read_even_one_we_do_not_sell(): void
    {
        $this->notOursEnabled = true;
        $this->package('HTP_GB_20_PG1', 8042)->update(['is_active' => false, 'deactivated_reason' => 'admin', 'deactivated_at' => now()]);
        $this->fakePanel();

        $run = HttpPanelRelay::runOnce($this->supplier);

        $this->assertSame(['completed', 3], [$run->status, $run->skus_read], (string) $run->stop_reason);
        $adminOff = DigiflazzSellerDecision::query()->where('sku', 'HTP_GB_20_PG1')->where('action', 'switch')->sole();
        $this->assertSame(['Cheap', $this->game->id], [$adminOff->to_seller, $adminOff->game_id]);
        $noPackage = DigiflazzSellerDecision::query()->where('sku', 'NOT_OURS_PG1')->where('action', 'switch')->sole();
        $this->assertSame(['Cheap', null, null, 0], [$noPackage->to_seller, $noPackage->package_id, $noPackage->game_id, $noPackage->units_30d]);
    }

    /** ADR-146 2027-01-01 addendum (run scope): a narrowed run reads its group only, a pair whole, sold here or not. */
    public function test_a_run_narrowed_to_a_group_reads_only_that_group(): void
    {
        $this->notOursEnabled = true;
        foreach (['HTP_GB_20_PG1' => 'Heartopia — Umum', 'NOT_OURS_PG1' => 'FC Mobile — Umum'] as $ref => $label) {
            SupplierProduct::query()->create(['supplier_id' => $this->supplier->id, 'external_ref' => $ref, 'name' => $ref, 'group_label' => $label, 'raw_price' => 8042, 'last_synced_at' => now()]);
        }
        $this->fakePanel();
        HttpPanelRelay::readyChrome();

        foreach (['FC Mobile — Umum' => 1, 'FC Mobile' => 1, 'Heartopia' => 2, 'FC' => 0] as $scope => $read) {
            SellerOptimizer::queueRun(scope: $scope);
            $run = $this->optimizer()->runRequested($this->supplier);
            $this->assertSame(['completed', $scope, $read], [$run->status, $run->scope, $run->skus_read]);
        }
    }

    /** A narrowed Run now must not cost the day one of its three full runs. */
    public function test_a_scheduled_run_queues_behind_a_narrowed_one_but_not_behind_a_full_one(): void
    {
        SellerOptimizer::queueRun(scope: 'Heartopia');

        $this->assertNotNull(SellerOptimizer::queueScheduled($this->supplier));
        $this->assertNull(SellerOptimizer::queueScheduled($this->supplier), 'a full run is already waiting');
        $this->expectException(\RuntimeException::class);
        SellerOptimizer::queueRun(scope: 'Heartopia');
    }

    /** ADR-146 2027-01-01 addendum: a code we don't sell never takes the cheapest seller from the code of its pair we do sell. */
    public function test_the_sold_code_of_a_pair_chooses_before_one_we_do_not_sell(): void
    {
        $this->package('HTP_GB_20_PG1', 8042)->update(['is_active' => false, 'deactivated_reason' => 'admin', 'deactivated_at' => now()]);
        $this->package('HTP_GB_20_PG2', 8017);
        $this->fakePanel();

        HttpPanelRelay::runOnce($this->supplier);

        $this->assertSame(['HTP_GB_20_PG1' => 'AgenH2H com', 'HTP_GB_20_PG2' => 'Cheap'],
            DigiflazzSellerDecision::query()->where('action', 'switch')->orderBy('sku')->pluck('to_seller', 'sku')->all());
    }

    /**
     * ADR-146 2026-12-18 addendum: a SKU whose seller withdrew its seller SKU
     * (seller "-", price null) no longer stops the run. Its current seller
     * can't serve, so it gets a new one, the rise cap measured from the last
     * price sync's price for it; there is no panel price to check.
     */
    public function test_a_sku_whose_seller_is_gone_gets_a_new_seller_within_the_rise_cap(): void
    {
        $this->package('HTP_GB_20_PG1', 8042);
        $this->package('HTP_GB_20_PG2', 8017);
        $this->pg2SellerGone = true;
        $this->fakePanel();

        $run = HttpPanelRelay::runOnce($this->supplier);

        $this->assertSame('completed', $run->status, (string) $run->stop_reason);
        $fix = DigiflazzSellerDecision::query()->where('sku', 'HTP_GB_20_PG2')->where('action', 'switch')->sole();
        $this->assertSame(['current_unavailable', '-', 8017, 'AgenH2H com'], [$fix->reason, $fix->from_seller, $fix->from_price_idr, $fix->to_seller]);
        $this->assertFalse(DigiflazzSellerDecision::query()->where('sku', 'HTP_GB_20_PG2')->where('action', 'mismatch')->exists());
    }

    /** With no last price to measure a rise from, no seller is bought blind. */
    public function test_a_sku_whose_seller_is_gone_with_no_reference_price_is_skipped(): void
    {
        $this->package('HTP_GB_20_PG1', 8042);
        $this->package('HTP_GB_20_PG2', 8017);
        SupplierProduct::query()->where('external_ref', 'HTP_GB_20_PG2')->update(['raw_price' => null]);
        $this->pg2SellerGone = true;
        $this->fakePanel();

        $run = HttpPanelRelay::runOnce($this->supplier);

        $this->assertSame('completed', $run->status);
        $skip = DigiflazzSellerDecision::query()->where('sku', 'HTP_GB_20_PG2')->sole();
        $this->assertSame(['skip', 'no_reference_price'], [$skip->action, $skip->reason]);
    }

    /** The panel's pair is its product: codes with different prefixes on one product are one pair. */
    public function test_a_pair_is_grouped_by_the_panel_product_not_by_the_code_prefix(): void
    {
        $this->package('HTP_GB_20_PG1', 8042);
        $this->package('HTP_GB_20_PG2', 8017);
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                $path === '/buyer-area/product' => Http::response('<meta name="csrf-token" content="tok123">'),
                $path === '/api/v1/buyer/product/category' => Http::response(['data' => [['id' => 'G1', 'name' => 'Games']]]),
                str_starts_with($path, '/api/v1/buyer/product/seller/') => Http::response(['data' => $this->sellers['P1']]),
                default => Http::response(['data' => [
                    // Two products whose codes share a prefix; each is a single SKU.
                    ['id' => 'P1', 'code' => 'HTP_GB_20_PG1', 'product_id' => 'PA', 'seller' => 'JAWA IMO', 'seller_sku_id' => 'sku-JAWA IMO', 'price' => 8042, 'status' => true],
                    ['id' => 'P2', 'code' => 'HTP_GB_20_PG2', 'product_id' => 'PB', 'seller' => 'AgenH2H com', 'seller_sku_id' => 'sku-AgenH2H com', 'price' => 8017, 'status' => true],
                ], 'meta' => ['last_page' => 1]]),
            };
        });

        HttpPanelRelay::runOnce($this->supplier);

        // As two singles, both take the cheapest seller; as one pair, PG2 would have kept AgenH2H.
        $this->assertSame(['Cheap', 'Cheap'], DigiflazzSellerDecision::query()->where('action', 'switch')->orderBy('sku')->pluck('to_seller')->all());
    }

    /** A seller with two seller SKUs keeps two snapshot rows, and an unchanged run adds none. */
    public function test_the_snapshot_is_kept_per_seller_sku(): void
    {
        $this->package('HTP_GB_20_PG1', 8042);
        $this->sellers['P1'][] = $this->seller('JAWA IMO', 9000, ['id' => 'sku-JAWA IMO-2']);
        $this->fakePanel();

        HttpPanelRelay::runOnce($this->supplier);
        $this->assertSame(2, DB::table('digiflazz_seller_offers')->where('sku', 'HTP_GB_20_PG1')->where('seller', 'JAWA IMO')->count());

        HttpPanelRelay::runOnce($this->supplier);
        $this->assertSame(5, DB::table('digiflazz_seller_offers')->where('sku', 'HTP_GB_20_PG1')->count());
    }
}
