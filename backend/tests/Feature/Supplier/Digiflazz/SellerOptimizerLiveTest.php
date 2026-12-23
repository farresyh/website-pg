<?php

namespace Tests\Feature\Supplier\Digiflazz;

use App\Jobs\SyncSupplierPricesJob;
use App\Models\DigiflazzSellerPolicy;
use App\Models\DigiflazzSellerRun;
use App\Models\Game;
use App\Models\Package;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Supplier\Digiflazz\Seller\SellerChoice;
use App\Services\Supplier\Digiflazz\Seller\SellerOptimizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Support\HttpPanelRelay;
use Tests\TestCase;

/**
 * ADR-146 Phase 2 (2026-11-29 addendum): Live saves an Auto game's switches
 * one code at a time, frees a held seller first, swaps an inverted pair
 * through a third seller, re-reads the seller list before each save, checks
 * the panel afterwards and queues the ordinary price sync. The fake panel
 * keeps state and refuses one seller on two codes of a product, as the real
 * one does (HTTP 422, 2026-11-23).
 */
class SellerOptimizerLiveTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $supplier;

    private Game $game;

    /** @var array<string, array{product: string, seller: string, sku: string, price: int}> code => panel row state */
    private array $rows = [];

    /** @var array<string, int> seller name => price, offered for every code */
    private array $offers = ['A' => 7000, 'B' => 7500, 'C' => 9000];

    /** @var list<array{code: string, seller: string}> */
    private array $saves = [];

    /** @var list<string> codes whose save the panel takes but doesn't apply */
    private array $ignore = [];

    /** @var list<string> codes whose save the panel refuses (422) */
    private array $refuse = [];

    /** @var list<string> codes whose save the panel answers 400 (runs #126 and #127, 2026-12-22) */
    private array $badRequest = [];

    private int $sellerReads = 0;

    /** Runs on each seller read: a price moving, or the clock, between the read and the save. */
    private ?\Closure $onSellerRead = null;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        HttpPanelRelay::use();
        Queue::fake([SyncSupplierPricesJob::class]);

        $this->supplier = Supplier::query()->create([
            'name' => 'Digiflazz', 'slug' => 'digiflazz', 'driver' => 'digiflazz', 'currency' => 'MYR',
            'api_config' => [SellerOptimizer::MODE_KEY => SellerOptimizer::MODE_LIVE],
        ]);
        $this->game = Game::query()->create(['name' => 'Heartopia', 'slug' => 'heartopia']);
        DigiflazzSellerPolicy::query()->create(['game_id' => $this->game->id, 'policy' => SellerChoice::AUTO]);

        foreach (['HTP_20_PG1', 'HTP_20_PG2'] as $code) {
            SupplierProduct::query()->create(['supplier_id' => $this->supplier->id, 'external_ref' => $code, 'name' => $code, 'raw_price' => 8000, 'raw_currency' => 'IDR', 'last_synced_at' => now()]);
            Package::query()->create(['game_id' => $this->game->id, 'name' => $code, 'cost_price' => 200, 'standard_selling_price' => 250, 'is_active' => true, 'supplier_id' => $this->supplier->id, 'supplier_package_ref' => $code]);
        }
    }

    private function holds(string $code, string $seller): void
    {
        $this->rows[$code] = ['product' => 'PRD1', 'seller' => $seller, 'sku' => 'sku-'.$seller, 'price' => $this->offers[$seller]];
    }

    private function sellerRow(string $name, int $price): array
    {
        return [
            'id' => 'sku-'.$name, 'id_int' => 7, 'seller' => $name, 'seller_id' => 'y', 'price' => $price, 'seller_sku_code' => 'Z'.$name, 'stock' => 0,
            'start_cut_off' => '00:00', 'end_cut_off' => '00:00', 'faktur' => false, 'connectionType' => 'api', 'deskripsi' => '',
            'unlimited_stock' => true, 'multi' => true, 'multi_counter' => 999, 'seller_details' => ['sla' => 'H+1'],
            'status_sellerSku' => 1, 'status' => true, 'reviewAvg' => 4.2, 'rating_qty' => '10+',
        ];
    }

    private function fakePanel(): void
    {
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/buyer-area/product') {
                return Http::response('<meta name="csrf-token" content="tok">');
            }

            if ($request->method() === 'POST') {
                $this->assertSame('/api/v1/buyer/product/update/multiple', $path);
                $item = $request->data()['products'][0];
                $this->saves[] = ['code' => $item['code'], 'seller' => $item['seller']];
                $this->assertSame([true, 'sku-'.$item['seller'], 7, 'Z'.$item['seller'], 'api', 'keep-me'], [$item['change'], $item['seller_sku_id'], $item['seller_sku_id_int'], $item['seller_sku_code'], $item['seller_connection_type'], $item['description']]);

                if (in_array($item['code'], $this->badRequest, true)) {
                    return Http::response("<html><body><h1>Seller   sedang\n gangguan</h1></body></html>", 400);
                }

                if (in_array($item['code'], $this->refuse, true)) {
                    return Http::response(['message' => 'The given data was invalid.', 'errors' => ['Produk dan Seller sudah ada sebelumnya']], 422);
                }

                foreach ($this->rows as $code => $row) {
                    if ($code !== $item['code'] && $row['product'] === $this->rows[$item['code']]['product'] && $row['seller'] === $item['seller']) {
                        return Http::response(['message' => 'The given data was invalid.', 'errors' => ['Produk dan Seller sudah ada sebelumnya']], 422);
                    }
                }

                if (! in_array($item['code'], $this->ignore, true)) {
                    $this->rows[$item['code']] = [...$this->rows[$item['code']], 'seller' => $item['seller'], 'sku' => $item['seller_sku_id'], 'price' => $item['price']];
                }

                return Http::response(['message' => 'Berhasil']);
            }

            return match (true) {
                $path === '/api/v1/buyer/product/category' => Http::response(['data' => [['id' => 'G1', 'name' => 'Games']]]),
                $path === '/api/v1/buyer/product/category/G1/page' => Http::response(['data' => collect($this->rows)->map(fn ($r, $code) => [
                    'id' => 'row-'.$code, 'code' => $code, 'product_id' => $r['product'], 'seller' => $r['seller'], 'seller_sku_id' => $r['sku'],
                    'price' => $r['price'], 'status' => true, 'description' => 'keep-me', 'max_price' => null,
                ])->values()->all(), 'meta' => ['last_page' => 1]]),
                str_starts_with($path, '/api/v1/buyer/product/seller/') => (function () {
                    $this->sellerReads++;
                    $this->onSellerRead && ($this->onSellerRead)($this->sellerReads);

                    return Http::response(['data' => collect($this->offers)->map(fn ($price, $name) => $this->sellerRow($name, $price))->values()->all()]);
                })(),
                default => $this->fail("unexpected panel call {$path}"),
            };
        });
    }

    private function optimize(): DigiflazzSellerRun
    {
        return HttpPanelRelay::runOnce($this->supplier);
    }

    private function outcomes(DigiflazzSellerRun $run): array
    {
        return $run->decisions()->where('action', 'switch')->orderBy('sku')->pluck('outcome', 'sku')->all();
    }

    public function test_live_saves_the_switch_checks_the_panel_and_queues_a_price_sync(): void
    {
        $this->holds('HTP_20_PG1', 'C');
        $this->holds('HTP_20_PG2', 'B');
        $this->fakePanel();

        $run = $this->optimize();

        $this->assertSame([['code' => 'HTP_20_PG1', 'seller' => 'A']], $this->saves);
        $this->assertSame(['HTP_20_PG1' => 'accepted'], $this->outcomes($run));
        $this->assertSame('sku-A', $run->decisions()->where('action', 'switch')->sole()->to_seller_sku_id);
        $this->assertNotNull($run->saved_monthly_saving_sen);
        Queue::assertPushed(SyncSupplierPricesJob::class, 1);
    }

    public function test_a_held_seller_is_freed_first(): void
    {
        // PG1 wants A, which PG2 holds; PG2 moves on to B first.
        $this->holds('HTP_20_PG1', 'C');
        $this->holds('HTP_20_PG2', 'A');
        $this->fakePanel();

        $run = $this->optimize();

        $this->assertSame([['code' => 'HTP_20_PG2', 'seller' => 'B'], ['code' => 'HTP_20_PG1', 'seller' => 'A']], $this->saves);
        $this->assertSame(['HTP_20_PG1' => 'accepted', 'HTP_20_PG2' => 'accepted'], $this->outcomes($run));
    }

    public function test_an_inverted_pair_swaps_through_a_third_seller(): void
    {
        $this->holds('HTP_20_PG1', 'B');
        $this->holds('HTP_20_PG2', 'A');
        $this->fakePanel();

        $run = $this->optimize();

        $this->assertSame([['code' => 'HTP_20_PG2', 'seller' => 'C'], ['code' => 'HTP_20_PG1', 'seller' => 'A'], ['code' => 'HTP_20_PG2', 'seller' => 'B']], $this->saves);
        $this->assertSame(['HTP_20_PG1' => 'accepted', 'HTP_20_PG2' => 'accepted'], $this->outcomes($run));
    }

    public function test_dry_run_and_a_manual_game_in_live_never_save(): void
    {
        $this->holds('HTP_20_PG1', 'C');
        $this->holds('HTP_20_PG2', 'B');
        $this->fakePanel();

        DigiflazzSellerPolicy::query()->update(['policy' => SellerChoice::MANUAL]);
        $this->assertSame(['HTP_20_PG1' => 'dry_run'], $this->outcomes($this->optimize()));

        DigiflazzSellerPolicy::query()->update(['policy' => SellerChoice::AUTO]);
        $this->supplier->update(['api_config' => [...$this->supplier->api_config, SellerOptimizer::MODE_KEY => SellerOptimizer::MODE_DRY_RUN]]);
        $this->assertSame(['HTP_20_PG1' => 'dry_run'], $this->outcomes($this->optimize()));

        $this->assertSame([], $this->saves);
        Queue::assertNothingPushed();
    }

    public function test_a_live_run_now_does_not_save_once_the_mode_left_live(): void
    {
        $this->holds('HTP_20_PG1', 'C');
        $this->holds('HTP_20_PG2', 'B');
        $this->fakePanel();
        SellerOptimizer::queueRun();
        $this->supplier->update(['api_config' => [...$this->supplier->api_config, SellerOptimizer::MODE_KEY => SellerOptimizer::MODE_DRY_RUN]]);
        HttpPanelRelay::readyChrome();

        $run = app(SellerOptimizer::class)->runRequested($this->supplier);

        $this->assertSame(['live', 'completed'], [$run->mode, $run->status]);
        $this->assertSame([], $this->saves);
    }

    public function test_a_price_that_rose_since_the_read_is_not_saved(): void
    {
        $this->holds('HTP_20_PG1', 'C');
        $this->holds('HTP_20_PG2', 'B');
        // Reads 1 and 2 are the run's; read 3 is the fresh one just before the save.
        $this->onSellerRead = function (int $n) {
            if ($n === 3) {
                $this->offers['A'] = 7100;
            }
        };
        $this->fakePanel();

        $run = $this->optimize();

        $this->assertSame([], $this->saves);
        $this->assertSame(['HTP_20_PG1' => 'stale'], $this->outcomes($run));
        Queue::assertNothingPushed();
    }

    public function test_a_refused_save_is_rejected_the_run_goes_on_and_one_email_goes_out_a_day(): void
    {
        $this->mock(BackupFailureAlerter::class)->shouldReceive('alert')->once()->withArgs(fn ($subject) => str_contains($subject, 'did not take'));
        $this->holds('HTP_20_PG1', 'C');
        $this->holds('HTP_20_PG2', 'B');
        $this->refuse = ['HTP_20_PG1'];
        $this->fakePanel();

        $first = $this->optimize();
        $this->assertSame(['completed', ['HTP_20_PG1' => 'rejected']], [$first->status, $this->outcomes($first)]);

        // The same problem on the next run of the day sends no second email.
        $this->assertSame(['HTP_20_PG1' => 'rejected'], $this->outcomes($this->optimize()));
        Queue::assertNothingPushed();
    }

    public function test_an_unexpected_save_answer_stops_the_run_with_the_panels_own_words(): void
    {
        $this->holds('HTP_20_PG1', 'C');
        $this->holds('HTP_20_PG2', 'B');
        $this->badRequest = ['HTP_20_PG1'];
        $this->fakePanel();

        $run = $this->optimize();

        $this->assertSame('stopped', $run->status);
        $this->assertStringContainsString('update/multiple: HTTP 400: Seller sedang gangguan', $run->stop_reason);
    }

    public function test_a_save_the_panel_does_not_apply_is_caught_by_the_read_back(): void
    {
        $this->holds('HTP_20_PG1', 'C');
        $this->holds('HTP_20_PG2', 'B');
        $this->ignore = ['HTP_20_PG1'];
        $this->fakePanel();

        $this->assertSame(['HTP_20_PG1' => 'not_applied'], $this->outcomes($this->optimize()));
    }

    public function test_a_run_stops_saving_after_its_time_budget(): void
    {
        $this->holds('HTP_20_PG1', 'C');
        $this->holds('HTP_20_PG2', 'B');
        Carbon::setTestNow(now());
        $this->onSellerRead = fn () => Carbon::setTestNow(now()->addMinutes(SellerOptimizer::SAVE_BUDGET_MINUTES + 1));
        $this->fakePanel();

        $run = $this->optimize();

        $this->assertSame([], $this->saves);
        $this->assertSame(['HTP_20_PG1' => 'deferred'], $this->outcomes($run));
        $this->assertStringContainsString('Stopped saving', $run->stop_reason);
    }
}
