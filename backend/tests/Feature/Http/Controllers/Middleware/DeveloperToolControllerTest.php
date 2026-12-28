<?php

namespace Tests\Feature\Http\Controllers\Middleware;

use App\Models\AdminUser;
use App\Models\Order;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\SupplierRequestLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** ADR-054 2026-12-28 addendum. On the real adapter, so what is asserted is what would reach the supplier. */
class DeveloperToolControllerTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        // Production mode, as the live supplier is.
        $this->supplier = Supplier::query()->updateOrCreate(['slug' => 'digiflazz'], [
            'name' => 'Digiflazz', 'driver' => 'digiflazz', 'currency' => 'IDR', 'is_active' => true,
            'api_config' => ['base_url' => 'https://digiflazz.test', 'username' => 'user', 'api_key' => 'secret-key', 'test_api_key' => 'dev-key', 'testing' => false, 'customer_no_separator' => '|'],
        ]);
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
    }

    private function callApi(array $body, ?Supplier $supplier = null): TestResponse
    {
        return $this->postJson('/api/middleware/developer-tools/run', ['supplier_id' => ($supplier ?? $this->supplier)->id, ...$body]);
    }

    private function fakeTransaction(string $status, string $rc): void
    {
        Http::fake(['digiflazz.test/v1/transaction' => Http::response(['data' => ['status' => $status, 'rc' => $rc, 'message' => "Transaksi {$status}", 'sn' => 'SN-1', 'price' => 10000, 'sign' => 'abc']])]);
    }

    public function test_a_test_order_is_always_the_test_product_in_testing_mode(): void
    {
        $this->fakeTransaction('Sukses', '00');

        $reference = $this->callApi(['call' => 'test_order', 'case' => 'success', 'product_ref' => 'ML86', 'player_id' => '12345'])
            ->assertOk()->assertJsonPath('outcome', 'success')->json('reference');

        $this->assertMatchesRegularExpression('/^DEVTEST-[0-9A-Z]{26}$/', $reference);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r['testing'] === true && $r['buyer_sku_code'] === 'xld10' && $r['customer_no'] === '087800001230' && $r['ref_id'] === $reference
            && $r['sign'] === md5('user'.'dev-key'.$reference));
        $this->assertSame(0, Order::query()->count());
        $this->assertSame('dev_test_createOrder', SupplierRequestLog::query()->sole()->call_type);
    }

    public function test_no_test_order_is_sent_without_the_development_key(): void
    {
        foreach (['', null] as $key) {
            $this->supplier->update(['api_config' => [...$this->supplier->api_config, 'test_api_key' => $key]]);
            $this->assertStringContainsString('Development Key', $this->callApi(['call' => 'test_order', 'case' => 'success'])->assertUnprocessable()->json('errors.call.0'));
        }
        Http::assertNothingSent();
    }

    /** The one guard that holds even if Digiflazz ignored `testing`. */
    public function test_no_test_order_is_sent_while_our_catalog_sells_the_test_code(): void
    {
        SupplierProduct::query()->create(['supplier_id' => $this->supplier->id, 'external_ref' => 'xld10', 'name' => 'XL 10', 'price_sen' => 100, 'last_synced_at' => now()]);

        $this->callApi(['call' => 'test_order', 'case' => 'success'])->assertUnprocessable()->assertJsonValidationErrors('call');
        Http::assertNothingSent();
    }

    public function test_a_waiting_test_order_can_be_asked_about_again_after_a_minute(): void
    {
        $this->fakeTransaction('Pending', '03');
        $body = ['call' => 'test_order', 'case' => 'pending_failed'];
        $reference = $this->callApi($body)->assertJsonPath('outcome', 'pending')->json('reference');

        $this->callApi([...$body, 'reference' => $reference])->assertUnprocessable();
        Http::assertSentCount(1);

        $this->travel(61)->seconds();
        $this->callApi([...$body, 'reference' => $reference])->assertOk()->assertJsonPath('reference', $reference);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => $r['ref_id'] === $reference && $r['customer_no'] === '087800001234' && $r['testing'] === true);
    }

    public function test_a_reference_of_a_real_order_is_refused(): void
    {
        $this->callApi(['call' => 'test_order', 'case' => 'success', 'reference' => 'REF-01MAY5GWCJDKPZ919FB85RJRZT'])->assertUnprocessable()->assertJsonValidationErrors('reference');
        $this->callApi(['call' => 'createOrder'])->assertUnprocessable();
        $this->callApi(['call' => 'checkStatus'])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_the_price_list_is_searched_and_cut_short(): void
    {
        $rows = array_map(fn (int $i) => ['buyer_sku_code' => "ML{$i}", 'product_name' => "Diamonds {$i}", 'category' => 'Games', 'brand' => 'MOBILE LEGENDS', 'type' => 'Umum', 'price' => 1000 + $i, 'buyer_product_status' => true, 'seller_product_status' => true], range(1, 30));
        Http::fake(['digiflazz.test/v1/price-list' => Http::response(['data' => $rows])]);

        $this->callApi(['call' => 'products'])->assertOk()->assertJsonPath('data.total', 30)->assertJsonCount(20, 'data.shown');
        $this->callApi(['call' => 'products', 'search' => 'ml30'])->assertOk()->assertJsonPath('data.matches', 1)->assertJsonPath('data.shown.0.productRef', 'ML30');
    }

    public function test_the_balance_is_read_and_a_silent_supplier_is_an_answer_not_a_crash(): void
    {
        Http::fake(['digiflazz.test/v1/cek-saldo' => Http::response(['data' => ['deposit' => 5000]]), 'digiflazz.test/v1/price-list' => fn () => throw new ConnectionException('timed out')]);

        $this->callApi(['call' => 'balance'])->assertOk()->assertJsonPath('data.balance', 5000);
        Http::assertSent(fn (Request $r) => $r['sign'] === md5('user'.'secret-key'.'depo'));
        $this->callApi(['call' => 'products'])->assertOk()->assertJsonPath('outcome', 'failure')->assertJsonPath('error_code', 'no_answer');
    }

    public function test_only_what_a_supplier_has_can_be_tried(): void
    {
        $gamevion = Supplier::query()->updateOrCreate(['slug' => 'gamevion'], ['name' => 'Gamevion', 'driver' => 'gamevion', 'currency' => 'MYR', 'api_config' => ['base_url' => 'https://gamevion.test', 'api_key' => 'k']]);
        $this->callApi(['call' => 'test_order', 'case' => 'success'], $gamevion)->assertUnprocessable()->assertJsonValidationErrors('call');

        $gamevion->update(['api_config' => ['base_url' => 'https://gamevion.test']]);
        $this->assertStringContainsString('api_key', $this->callApi(['call' => 'balance'], $gamevion)->assertUnprocessable()->json('errors.supplier.0'));

        $listed = collect($this->getJson('/api/middleware/developer-tools')->assertOk()->json('data'))->keyBy('name');
        $this->assertSame([true, true], [$listed['Digiflazz']['has_test_order'], $listed['Digiflazz']['is_configured']]);
        $this->assertSame([false, false], [$listed['Gamevion']['has_test_order'], $listed['Gamevion']['is_configured']]);
        Http::assertNothingSent();
    }

    public function test_only_a_super_admin_may_use_it(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));

        $this->getJson('/api/middleware/developer-tools')->assertForbidden();
        $this->callApi(['call' => 'balance'])->assertForbidden();
    }
}
