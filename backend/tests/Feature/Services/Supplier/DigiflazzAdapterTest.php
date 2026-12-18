<?php

namespace Tests\Feature\Services\Supplier;

use App\Jobs\LogSupplierRequestJob;
use App\Services\Supplier\Digiflazz\DigiflazzAdapter;
use App\Services\Supplier\SupplierOrderRequest;
use App\Services\Supplier\SupplierOutcome;
use App\Services\Supplier\SupplierStatusCheckRequest;
use App\Services\Supplier\ValidationNotSupportedException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * ADR-030: Digiflazz buyer-role adapter, prepaid games only. Every
 * request/response shape here is confirmed against the real live docs
 * (developer.digiflazz.com), not assumed — see ADR-030's Context and
 * its own re-check addendum for the three inaccuracies corrected there
 * (per-endpoint signature formula, the 4th official test case, the FX
 * tier citation — the last one is ADR-033's concern, not this file's).
 */
class DigiflazzAdapterTest extends TestCase
{
    /**
     * ADR-051: keeps this suite's deliberate DB-free scope intact —
     * see GamevionAdapterTest's own copy of this note.
     */
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function adapter(bool $testing = false): DigiflazzAdapter
    {
        return new DigiflazzAdapter(
            baseUrl: 'https://api.digiflazz.com',
            username: 'test-username',
            apiKey: 'test-api-key',
            testing: $testing,
            customerNoSeparator: '|',
        );
    }

    /**
     * ADR-030 Context (re-check addendum): the MD5 signature formula
     * is per-endpoint, not one shared formula — cek-saldo signs
     * md5(username + apiKey + "depo").
     */
    public function test_check_balance_sends_the_depo_signature(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response(['data' => ['deposit' => 150000]], 200),
        ]);

        $this->adapter()->checkBalance();

        $expectedSign = md5('test-username'.'test-api-key'.'depo');
        Http::assertSent(fn ($request) => $request->url() === 'https://api.digiflazz.com/v1/cek-saldo'
            && $request['username'] === 'test-username'
            && $request['sign'] === $expectedSign);
    }

    /**
     * ADR-051 — Digiflazz's auth lives in the body (username/sign),
     * not a header, so this is the one adapter that actually exercises
     * SupplierRequestPayloadRedactor's body-key redaction path
     * end-to-end.
     */
    public function test_check_balance_logs_a_request_with_username_and_sign_redacted(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response(['data' => ['deposit' => 150000]], 200),
        ]);

        $this->adapter()->checkBalance();

        Queue::assertPushed(LogSupplierRequestJob::class, function ($job) {
            $body = $job->entry()['request_payload']['body'];

            return $job->entry()['slug'] === 'digiflazz'
                && $job->entry()['call_type'] === 'checkBalance'
                && $body['cmd'] === 'deposit'
                && $body['username'] === '[REDACTED]'
                && $body['sign'] === '[REDACTED]';
        });
    }

    public function test_check_balance_normalizes_the_response(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response(['data' => ['deposit' => 150000]], 200),
        ]);

        $result = $this->adapter()->checkBalance();

        $this->assertTrue($result->success);
        $this->assertSame(150000.0, $result->data['balance']);
    }

    /** Signature formula for price-list: md5(username + apiKey + "pricelist"), distinct from cek-saldo's. */
    public function test_list_products_sends_the_pricelist_signature_and_prepaid_cmd(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response(['data' => []], 200),
        ]);

        $this->adapter()->listProducts();

        $expectedSign = md5('test-username'.'test-api-key'.'pricelist');
        Http::assertSent(fn ($request) => $request->url() === 'https://api.digiflazz.com/v1/price-list'
            && $request['cmd'] === 'prepaid'
            && $request['sign'] === $expectedSign);
    }

    /**
     * ADAPT-2: normalizes Digiflazz's own field names (buyer_sku_code,
     * product_name, price, buyer/seller_product_status as real booleans)
     * into the same canonical SupplierCatalogItem shape GamevionAdapter
     * produces — never mixed-in raw Digiflazz field names. ADR-067
     * decision 4 + region addendum: `groupLabel` is `brand` — `type`,
     * `type` is also carried raw.
     */
    public function test_list_products_normalizes_the_response_shape(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response([
                'data' => [
                    [
                        'product_name' => 'Mobile Legends 10 Diamonds',
                        'category' => 'Games',
                        'brand' => 'MOBILE LEGENDS',
                        'type' => 'Malaysia',
                        'buyer_sku_code' => 'xld10',
                        'price' => 3200,
                        'buyer_product_status' => true,
                        'seller_product_status' => true,
                        'start_cut_off' => '23:45',
                        'end_cut_off' => '0:15',
                    ],
                ],
            ], 200),
        ]);

        $result = $this->adapter()->listProducts();

        $this->assertTrue($result->success);
        $this->assertSame('xld10', $result->data[0]->productRef);
        $this->assertSame('Mobile Legends 10 Diamonds', $result->data[0]->name);
        $this->assertSame(3200.0, $result->data[0]->price);
        $this->assertSame('active', $result->data[0]->status);
        $this->assertSame('Games', $result->data[0]->category);
        // ADR-067 region addendum: MLBB Malaysia is its own group,
        // never merged with MLBB Indonesia / Global / Umum.
        $this->assertSame('MOBILE LEGENDS — Malaysia', $result->data[0]->groupLabel);
        $this->assertSame('Malaysia', $result->data[0]->type);
        // ADR-069 decision 10 — Digiflazz quotes in IDR; the raw
        // figure is kept for a Product Manager sanity line.
        $this->assertSame(3200.0, $result->data[0]->rawPrice);
        $this->assertSame('IDR', $result->data[0]->rawCurrency);
        // ADR-147 decision 1: raw for display, parsed once (prod sends it unpadded).
        $this->assertSame('23:45', $result->data[0]->cutOffStart);
        $this->assertSame('0:15', $result->data[0]->cutOffEnd);
        $this->assertSame(1425, $result->data[0]->cutoff->startMin);
        $this->assertSame(15, $result->data[0]->cutoff->endMin);
    }

    /**
     * ADR-100 — a product with no cutoff fields in the response at all
     * (Digiflazz omits them for some catalog entries, not just an
     * empty string) maps to null, not an empty/missing-key crash.
     */
    public function test_list_products_maps_absent_cutoff_fields_to_null(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response([
                'data' => [[
                    'product_name' => 'Racing Master 100 Gold', 'category' => 'Games',
                    'brand' => 'Racing Master', 'buyer_sku_code' => 'rm100', 'price' => 9000,
                    'buyer_product_status' => true, 'seller_product_status' => true,
                ]],
            ], 200),
        ]);

        $result = $this->adapter()->listProducts();

        $this->assertNull($result->data[0]->cutOffStart);
        $this->assertNull($result->data[0]->cutOffEnd);
        $this->assertNull($result->data[0]->cutoff);
    }

    /**
     * ADR-067 region addendum: a game Digiflazz lists with no `type`
     * falls back to the bare `brand` as its group label.
     */
    public function test_list_products_group_label_falls_back_to_brand_when_no_type(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response([
                'data' => [[
                    'product_name' => 'Racing Master 100 Gold', 'category' => 'Games',
                    'brand' => 'Racing Master', 'buyer_sku_code' => 'rm100', 'price' => 9000,
                    'buyer_product_status' => true, 'seller_product_status' => true,
                ]],
            ], 200),
        ]);

        $result = $this->adapter()->listProducts();

        $this->assertSame('Racing Master', $result->data[0]->groupLabel);
        $this->assertNull($result->data[0]->type);
    }

    /**
     * ADR-025's own floor/swing guard downstream depends on an
     * inactive-at-source item never masquerading as 'active' —
     * buyer_product_status=false must map to a distinct status string.
     * ADR-147 2026-12-18 addendum: switched off by us in the panel is
     * `off_in_panel`, whatever the seller says, so "Off at Supplier"
     * can tell our own choice from the supplier's.
     */
    public function test_list_products_maps_a_product_switched_off_in_our_panel(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response([
                'data' => [[
                    'product_name' => 'Retired SKU', 'category' => 'Games', 'brand' => 'X',
                    'buyer_sku_code' => 'old10', 'price' => 1000,
                    'buyer_product_status' => false, 'seller_product_status' => true,
                ], [
                    'product_name' => 'Retired, seller off too', 'category' => 'Games', 'brand' => 'X',
                    'buyer_sku_code' => 'old11', 'price' => 1000,
                    'buyer_product_status' => false, 'seller_product_status' => false,
                ]],
            ], 200),
        ]);

        $result = $this->adapter()->listProducts();

        $this->assertSame(['off_in_panel', 'off_in_panel'], [$result->data[0]->status, $result->data[1]->status]);
    }

    /**
     * ADR-067 decision 3: an item the seller has disabled is dead even
     * if we left it enabled in our buyer area — 'active' requires BOTH
     * buyer_product_status AND seller_product_status true.
     */
    public function test_list_products_maps_a_seller_disabled_product_as_inactive(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response([
                'data' => [[
                    'product_name' => 'Seller-pulled SKU', 'category' => 'Games', 'brand' => 'Y',
                    'buyer_sku_code' => 'y10', 'price' => 5000,
                    'buyer_product_status' => true, 'seller_product_status' => false,
                ]],
            ], 200),
        ]);

        $result = $this->adapter()->listProducts();

        $this->assertSame('inactive', $result->data[0]->status);
    }

    /**
     * ADR-030 decision 3 — testing:true sent only when the adapter is
     * constructed with testing mode on; never a stray key when off.
     */
    public function test_list_products_omits_testing_flag_when_not_in_testing_mode(): void
    {
        Http::fake(['api.digiflazz.com/*' => Http::response(['data' => []], 200)]);

        $this->adapter(testing: false)->listProducts();

        Http::assertSent(fn ($request) => ! array_key_exists('testing', $request->data()));
    }

    /**
     * Signature formula for the transaction endpoint (topup/checkStatus)
     * is md5(username + apiKey + ref_id) — the one endpoint where the
     * suffix is a real per-request value, not a literal word.
     */
    public function test_create_order_sends_the_ref_id_signature(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response([
                'data' => ['ref_id' => 'REF-1', 'status' => 'Sukses', 'rc' => '00', 'sn' => 'SN123', 'message' => 'Sukses'],
            ], 200),
        ]);

        $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'xld10',
            referenceNumber: 'REF-1',
            playerId: '123456789',
        ));

        $expectedSign = md5('test-username'.'test-api-key'.'REF-1');
        Http::assertSent(fn ($request) => $request->url() === 'https://api.digiflazz.com/v1/transaction'
            && $request['buyer_sku_code'] === 'xld10'
            && $request['ref_id'] === 'REF-1'
            && $request['sign'] === $expectedSign);
    }

    /**
     * ADR-030 decision 5: customer_no is playerId + optional serverId,
     * joined with a configurable separator — MLBB-style games need
     * both; a game with no server concept sends playerId alone.
     */
    public function test_create_order_joins_player_id_and_server_id_into_customer_no(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response(['data' => ['status' => 'Sukses', 'rc' => '00']], 200),
        ]);

        $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'xld10',
            referenceNumber: 'REF-1',
            playerId: '123456789',
            serverId: '1234',
        ));

        Http::assertSent(fn ($request) => $request['customer_no'] === '123456789|1234');
    }

    public function test_create_order_without_server_id_sends_player_id_only(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response(['data' => ['status' => 'Sukses', 'rc' => '00']], 200),
        ]);

        $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'xld10',
            referenceNumber: 'REF-1',
            playerId: '123456789',
        ));

        Http::assertSent(fn ($request) => $request['customer_no'] === '123456789');
    }

    /**
     * ADR-097 decision 2/15 — a per-game override translates to the
     * real wire character, overriding the supplier-level default
     * ('|' per this test file's own adapter() helper).
     */
    public function test_create_order_uses_a_per_game_separator_override_over_the_supplier_default(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response(['data' => ['status' => 'Sukses', 'rc' => '00']], 200),
        ]);

        $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'xld10',
            referenceNumber: 'REF-1',
            playerId: '51049607',
            serverId: '2005',
            customerNoSeparator: 'space',
        ));

        Http::assertSent(fn ($request) => $request['customer_no'] === '51049607 2005');
    }

    public function test_create_order_translates_the_pipe_separator_override(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response(['data' => ['status' => 'Sukses', 'rc' => '00']], 200),
        ]);

        $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'xld10', referenceNumber: 'REF-1', playerId: '51049607', serverId: '2005',
            customerNoSeparator: 'pipe',
        ));

        Http::assertSent(fn ($request) => $request['customer_no'] === '51049607|2005');
    }

    public function test_create_order_translates_the_concat_separator_override_to_no_separator(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response(['data' => ['status' => 'Sukses', 'rc' => '00']], 200),
        ]);

        $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'xld10', referenceNumber: 'REF-1', playerId: '51049607', serverId: '2005',
            customerNoSeparator: 'concat',
        ));

        Http::assertSent(fn ($request) => $request['customer_no'] === '510496072005');
    }

    /**
     * ADR-097 decision 3 — null (unset) inherits whatever the
     * supplier-level default currently resolves to, unchanged from
     * this ADR's own default '|' in this test file's adapter() helper.
     */
    public function test_create_order_falls_back_to_the_supplier_default_when_no_override_is_given(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response(['data' => ['status' => 'Sukses', 'rc' => '00']], 200),
        ]);

        $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'xld10', referenceNumber: 'REF-1', playerId: '51049607', serverId: '2005',
        ));

        Http::assertSent(fn ($request) => $request['customer_no'] === '51049607|2005');
    }

    /** ADR-030 decision 3. */
    public function test_create_order_sends_testing_flag_only_when_in_testing_mode(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response(['data' => ['status' => 'Sukses', 'rc' => '00']], 200),
        ]);

        $this->adapter(testing: true)->createOrder(new SupplierOrderRequest(
            productRef: 'xld10', referenceNumber: 'REF-1', playerId: '123456789',
        ));

        Http::assertSent(fn ($request) => $request['testing'] === true);
    }

    /**
     * Official test case 1: buyer_sku_code=xld10, customer_no=087800001230
     * -> Sukses, rc 00. ADR-032: maps to the normalized Success outcome.
     */
    public function test_create_order_maps_sukses_to_the_success_outcome(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response([
                'data' => ['status' => 'Sukses', 'rc' => '00', 'sn' => 'SN-REAL-123', 'message' => 'Transaksi Sukses', 'price' => 3200],
            ], 200),
        ]);

        $result = $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'xld10', referenceNumber: 'REF-1', playerId: '087800001230',
        ));

        $this->assertSame(SupplierOutcome::Success, $result->outcome);
        $this->assertTrue($result->success);
        $this->assertSame('SN-REAL-123', $result->data['supplier_ref']);
    }

    /**
     * Official test case 2: customer_no=087800001232 -> Gagal, rc 02.
     */
    public function test_create_order_maps_gagal_to_the_failure_outcome(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response([
                'data' => ['status' => 'Gagal', 'rc' => '02', 'message' => 'Transaksi Gagal'],
            ], 200),
        ]);

        $result = $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'xld10', referenceNumber: 'REF-1', playerId: '087800001232',
        ));

        $this->assertSame(SupplierOutcome::Failure, $result->outcome);
        $this->assertFalse($result->success);
        $this->assertSame('02', $result->errorCode);
        $this->assertSame('Transaksi Gagal', $result->errorMessage);
    }

    /**
     * ADR-098 — rc=02 "Transaksi Gagal" has Terbentuk Transaksi=Ya per
     * Digiflazz's own docs: a resubmit of the same ref_id can only
     * replay this result, never reprocess. Confirmed live, order
     * PG-JLOMUJ1H23NE.
     */
    public function test_create_order_flags_resend_unsafe_with_same_reference_for_a_terminal_rc(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response([
                'data' => ['status' => 'Gagal', 'rc' => '02', 'message' => 'Transaksi Gagal'],
            ], 200),
        ]);

        $result = $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'xld10', referenceNumber: 'REF-1', playerId: '087800001232',
        ));

        $this->assertTrue($result->resendUnsafeWithSameReference);
        // ADR-102 decision 4 — the actual fix: Digiflazz's own `status`
        // field confirmed Gagal here, so this is a KNOWN outcome, not
        // an ambiguous one, even though resubmitting is unsafe.
        $this->assertTrue($result->outcomeConfirmedFailed);
    }

    /**
     * ADR-098 — rc=44 "Saldo tidak cukup" has Terbentuk Transaksi=Tidak:
     * genuinely retriable once the underlying condition (balance)
     * changes. Confirmed live, order PG-PYAYMRYNUYV0 (3x rc=44, then
     * succeeded on a later attempt after the account was topped up).
     */
    public function test_create_order_does_not_flag_resend_unsafe_with_same_reference_for_a_retriable_rc(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response([
                'data' => ['status' => 'Gagal', 'rc' => '44', 'message' => 'Saldo tidak cukup'],
            ], 200),
        ]);

        $result = $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'xld10', referenceNumber: 'REF-1', playerId: '087800001232',
        ));

        $this->assertFalse($result->resendUnsafeWithSameReference);
        // ADR-102 decision 4 — still a confirmed Gagal (the `status`
        // field said so), just safe to resubmit.
        $this->assertTrue($result->outcomeConfirmedFailed);
    }

    /** ADR-098 decision 4 — an undocumented/future rc defaults to false, not a conservative true. */
    public function test_create_order_does_not_flag_resend_unsafe_with_same_reference_for_an_unknown_rc(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response([
                'data' => ['status' => 'Gagal', 'rc' => '77', 'message' => 'Some future undocumented code'],
            ], 200),
        ]);

        $result = $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'xld10', referenceNumber: 'REF-1', playerId: '087800001232',
        ));

        $this->assertFalse($result->resendUnsafeWithSameReference);
        $this->assertTrue($result->outcomeConfirmedFailed);
    }

    /** ADR-098 — checkStatus() shares submitTransaction(), so the same classification applies there too. */
    public function test_check_status_flags_resend_unsafe_with_same_reference_for_a_terminal_rc(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response([
                'data' => ['status' => 'Gagal', 'rc' => '02', 'message' => 'Transaksi Gagal'],
            ], 200),
        ]);

        $result = $this->adapter()->checkStatus(new SupplierStatusCheckRequest(
            supplierRef: 'REF-1', productRef: 'xld10', playerId: '087800001232',
        ));

        $this->assertTrue($result->resendUnsafeWithSameReference);
        $this->assertTrue($result->outcomeConfirmedFailed);
    }

    /**
     * ADR-102 2026-10-05 addendum (rc correction): a status check re-submits
     * a ref_id that may already exist. A Gagal whose rc is "Terbentuk
     * Transaksi = Tidak" (here 45, IP not recognised — found in the local
     * browser check) means Digiflazz rejected THIS request before looking
     * at the ref_id: it says nothing about the original transaction.
     */
    public function test_check_status_treats_a_request_rejection_gagal_as_unknown(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response([
                'data' => ['status' => 'Gagal', 'rc' => '45', 'message' => 'IP Anda tidak kami kenali'],
            ], 200),
        ]);

        $result = $this->adapter()->checkStatus(new SupplierStatusCheckRequest(
            supplierRef: 'REF-1', productRef: 'xld10', playerId: '087800001232',
        ));

        $this->assertSame(SupplierOutcome::Failure, $result->outcome);
        $this->assertFalse($result->outcomeConfirmedFailed);
        $this->assertTrue($result->resendUnsafeWithSameReference);
    }

    /** rc 85/86 are rate limits Digiflazz marks "Ya" — still not an answer about the original. */
    public function test_check_status_treats_a_rate_limit_gagal_as_unknown(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response([
                'data' => ['status' => 'Gagal', 'rc' => '85', 'message' => 'Anda telah mencapai limitasi transaksi'],
            ], 200),
        ]);

        $result = $this->adapter()->checkStatus(new SupplierStatusCheckRequest(
            supplierRef: 'REF-1', productRef: 'xld10', playerId: '087800001232',
        ));

        $this->assertFalse($result->outcomeConfirmedFailed);
    }

    /** A createOrder that re-submits a stored reference (a NeedsReview retry) is a check too. */
    public function test_a_resubmitted_create_order_treats_a_request_rejection_gagal_as_unknown(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response([
                'data' => ['status' => 'Gagal', 'rc' => '45', 'message' => 'IP Anda tidak kami kenali'],
            ], 200),
        ]);

        $result = $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'xld10', referenceNumber: 'REF-1', playerId: '087800001232', resubmit: true,
        ));

        $this->assertFalse($result->outcomeConfirmedFailed);
        $this->assertTrue($result->resendUnsafeWithSameReference);
    }

    /** A first submit is unchanged: a "Tidak" Gagal means no transaction formed, so Failed is right. */
    public function test_a_first_create_order_still_treats_a_request_rejection_gagal_as_confirmed(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response([
                'data' => ['status' => 'Gagal', 'rc' => '45', 'message' => 'IP Anda tidak kami kenali'],
            ], 200),
        ]);

        $result = $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'xld10', referenceNumber: 'REF-1', playerId: '087800001232',
        ));

        $this->assertTrue($result->outcomeConfirmedFailed);
        $this->assertFalse($result->resendUnsafeWithSameReference);
    }

    /**
     * Official test cases 3/4: customer_no=087800001233/087800001234
     * both start Pending, rc 03 — ADR-032's Pending outcome, the exact
     * path the whole async-delivery mechanism exists for.
     */
    public function test_create_order_maps_pending_to_the_pending_outcome(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response([
                'data' => ['status' => 'Pending', 'rc' => '03', 'message' => 'Transaksi Pending'],
            ], 200),
        ]);

        $result = $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'xld10', referenceNumber: 'REF-1', playerId: '087800001233',
        ));

        $this->assertSame(SupplierOutcome::Pending, $result->outcome);
        $this->assertFalse($result->success);
        $this->assertNull($result->errorCode);
    }

    /** A real transport-level failure (connection/5xx) is distinct from a business rc failure. */
    public function test_create_order_marks_a_real_server_error_as_such(): void
    {
        Http::fake(['api.digiflazz.com/*' => Http::response(['message' => 'Server error'], 500)]);

        $result = $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'xld10', referenceNumber: 'REF-1', playerId: '123456789',
        ));

        $this->assertSame(SupplierOutcome::Failure, $result->outcome);
        $this->assertTrue($result->isServerError);

        // 2026-09-28 audit finding M-3: a real server error means we
        // genuinely don't know whether Digiflazz processed the order
        // before failing — must route to NeedsReview, never a confirmed
        // Failed (which would let a resend/Issue Voucher act as if
        // non-delivery were certain).
        $this->assertTrue($result->resendUnsafeWithSameReference);
        $this->assertFalse($result->outcomeConfirmedFailed);
    }

    /**
     * ADR-030's 2026-09-03 addendum: Digiflazz wraps a business failure
     * in an HTTP 4xx — proven live, order PG-PYAYMRYNUYV0, HTTP 400 +
     * `rc 44` "Saldo tidak cukup". The envelope's own outcome wins; it
     * must NOT count against the circuit breaker.
     */
    public function test_create_order_reads_a_business_envelope_wrapped_in_a_4xx(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response([
                'data' => ['status' => 'Gagal', 'rc' => '44', 'sn' => '', 'message' => 'Saldo tidak cukup'],
            ], 400),
        ]);

        $result = $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'MLBB_MY_14_PG1', referenceNumber: 'REF-1', playerId: '51049607', serverId: '2005',
        ));

        $this->assertSame(SupplierOutcome::Failure, $result->outcome);
        $this->assertSame('44', $result->errorCode);
        $this->assertSame('Saldo tidak cukup', $result->errorMessage);
        $this->assertFalse($result->isServerError);
    }

    /** A Pending status is honoured even under a 4xx — the match, not the HTTP code, classifies. */
    public function test_create_order_honours_a_pending_status_under_a_4xx(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response([
                'data' => ['status' => 'Pending', 'rc' => '03', 'message' => 'Transaksi Pending'],
            ], 400),
        ]);

        $result = $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'xld10', referenceNumber: 'REF-1', playerId: '087800001233',
        ));

        $this->assertSame(SupplierOutcome::Pending, $result->outcome);
    }

    /** A 4xx with no usable envelope is a genuine transport error — but still not breaker-counting. */
    public function test_create_order_falls_back_to_a_transport_error_for_a_bodyless_4xx(): void
    {
        Http::fake(['api.digiflazz.com/*' => Http::response('<html>Bad Request</html>', 400)]);

        $result = $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'xld10', referenceNumber: 'REF-1', playerId: '123456789',
        ));

        $this->assertSame(SupplierOutcome::Failure, $result->outcome);
        $this->assertSame('400', $result->errorCode);
        $this->assertFalse($result->isServerError);

        // 2026-09-28 audit finding M-3: a bodyless transport error is
        // just as ambiguous as a real server error — same reasoning.
        $this->assertTrue($result->resendUnsafeWithSameReference);
        $this->assertFalse($result->outcomeConfirmedFailed);
    }

    /** A 5xx is a transport error regardless of what body it carries — the breaker must see it. */
    public function test_create_order_treats_a_5xx_as_a_server_error_even_with_a_business_body(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response([
                'data' => ['status' => 'Gagal', 'rc' => '44', 'message' => 'Saldo tidak cukup'],
            ], 503),
        ]);

        $result = $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'xld10', referenceNumber: 'REF-1', playerId: '123456789',
        ));

        $this->assertTrue($result->isServerError);
        // 2026-09-28 audit finding M-3.
        $this->assertTrue($result->resendUnsafeWithSameReference);
        $this->assertFalse($result->outcomeConfirmedFailed);
    }

    /**
     * 2026-09-28 audit finding M-3: a 2xx with no usable envelope at all
     * (no `status`, no `rc`) falls through to the generic 'unknown'
     * failure — equally ambiguous, must not be treated as confirmed.
     */
    public function test_create_order_treats_an_envelope_less_2xx_as_ambiguous_not_confirmed_failed(): void
    {
        Http::fake(['api.digiflazz.com/*' => Http::response(['unexpected' => 'shape'], 200)]);

        $result = $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'xld10', referenceNumber: 'REF-1', playerId: '123456789',
        ));

        $this->assertSame(SupplierOutcome::Failure, $result->outcome);
        $this->assertSame('unknown', $result->errorCode);
        $this->assertTrue($result->resendUnsafeWithSameReference);
        $this->assertFalse($result->outcomeConfirmedFailed);
    }

    /** cek-saldo / price-list carry only a bare `rc` — surface it whether it rides a 2xx or a 4xx. */
    public function test_check_balance_surfaces_an_rc_delivered_under_a_4xx(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response([
                'data' => ['rc' => '45', 'message' => 'IP kamu tidak dikenali'],
            ], 400),
        ]);

        $result = $this->adapter()->checkBalance();

        $this->assertFalse($result->success);
        $this->assertSame('45', $result->errorCode);
        $this->assertSame('IP kamu tidak dikenali', $result->errorMessage);
        $this->assertFalse($result->isServerError);
    }

    /**
     * ADR-030 decision 1 / the docs' own confirmed behavior: checkStatus
     * is a literal re-submit of the topup request with the same ref_id
     * — requires the original buyer_sku_code + customer_no too, not
     * just the ref_id (this is why SupplierStatusCheckRequest carries
     * more than a bare string, corrected from the ADR's original text
     * while building this adapter — see SupplierStatusCheckRequest's
     * own doc comment).
     */
    public function test_check_status_resubmits_with_the_same_ref_id_sku_and_customer_no(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response([
                'data' => ['status' => 'Sukses', 'rc' => '00', 'sn' => 'SN-FINAL'],
            ], 200),
        ]);

        $result = $this->adapter()->checkStatus(new SupplierStatusCheckRequest(
            supplierRef: 'REF-1',
            productRef: 'xld10',
            playerId: '087800001233',
        ));

        $expectedSign = md5('test-username'.'test-api-key'.'REF-1');
        Http::assertSent(fn ($request) => $request->url() === 'https://api.digiflazz.com/v1/transaction'
            && $request['ref_id'] === 'REF-1'
            && $request['buyer_sku_code'] === 'xld10'
            && $request['customer_no'] === '087800001233'
            && $request['sign'] === $expectedSign);

        $this->assertSame(SupplierOutcome::Success, $result->outcome);
        $this->assertSame('SN-FINAL', $result->data['supplier_ref']);
    }

    /**
     * ADR-097 decision 14 — the exact same customer_no a game's
     * createOrder() used must be re-sent on checkStatus() too, since
     * it's a literal re-submit; a mismatched separator here would
     * break the resubmit match.
     */
    public function test_check_status_uses_the_same_per_game_separator_override_as_create_order(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response(['data' => ['status' => 'Sukses', 'rc' => '00', 'sn' => 'SN-FINAL']], 200),
        ]);

        $this->adapter()->checkStatus(new SupplierStatusCheckRequest(
            supplierRef: 'REF-1',
            productRef: 'MLBB_MY_14_PG1',
            playerId: '51049607',
            serverId: '2005',
            customerNoSeparator: 'space',
        ));

        Http::assertSent(fn ($request) => $request['customer_no'] === '51049607 2005');
    }

    /**
     * ADR-030 decision 1: no player-validation endpoint exists at all
     * for Digiflazz (confirmed absent from the public docs) — ADR-005's
     * fallback applies to every game on this supplier, same as Gamevion.
     */
    public function test_validate_player_throws_not_supported(): void
    {
        $this->expectException(ValidationNotSupportedException::class);

        $this->adapter()->validatePlayer('087800001230', null);
    }

    /** ADR-014: same shared retry policy every other adapter uses. */
    public function test_retries_a_transient_server_error_then_succeeds(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::sequence()
                ->push(['message' => 'Server error'], 500)
                ->push(['message' => 'Server error'], 500)
                ->push(['data' => ['status' => 'Sukses', 'rc' => '00', 'sn' => 'SN-RETRIED']], 200),
        ]);

        $result = $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'xld10', referenceNumber: 'REF-1', playerId: '123456789',
        ));

        Http::assertSentCount(3);
        $this->assertTrue($result->success);
        $this->assertSame('SN-RETRIED', $result->data['supplier_ref']);
    }

    /**
     * A business rc failure (rc 02, real HTTP 200) must never be
     * retried — same discipline as Gamevion's 4xx guard, just a
     * different transport shape for the same "not transient" concept.
     */
    public function test_does_not_retry_a_business_level_failure(): void
    {
        Http::fake([
            'api.digiflazz.com/*' => Http::response(['data' => ['status' => 'Gagal', 'rc' => '02', 'message' => 'insufficient balance']], 200),
        ]);

        $this->adapter()->createOrder(new SupplierOrderRequest(
            productRef: 'xld10', referenceNumber: 'REF-1', playerId: '123456789',
        ));

        Http::assertSentCount(1);
    }

    /**
     * ADR-069 2026-10-15 addendum (item 99): a full price-list takes
     * 4.7s median, 8.5s p90 in production, so it gets its own 30s
     * timeout. Transactions keep the shorter one: they run inside the
     * order's row lock.
     */
    public function test_price_list_uses_its_own_longer_timeout_and_transactions_keep_theirs(): void
    {
        $timeouts = [];
        Http::fake(function ($request, array $options) use (&$timeouts) {
            $timeouts[parse_url($request->url(), PHP_URL_PATH)] = $options['timeout'];

            return Http::response(['data' => []], 200);
        });

        $adapter = new DigiflazzAdapter(
            baseUrl: 'https://api.digiflazz.com',
            username: 'test-username',
            apiKey: 'test-api-key',
            timeoutSeconds: 10,
            priceListTimeoutSeconds: 30,
        );
        $adapter->listProducts();
        $adapter->checkBalance();

        $this->assertSame(30, $timeouts['/v1/price-list']);
        $this->assertSame(10, $timeouts['/v1/cek-saldo']);
    }

    /**
     * Item 99: Digiflazz counts a price-list request it received even when
     * our side timed out, so an instant retry hit rc 83 ("limitasi
     * pengecekan pricelist") 7 times in 4 days. The next scheduled sync is
     * the retry.
     */
    public function test_a_price_list_connection_failure_is_not_retried(): void
    {
        Sleep::fake();
        Http::fake(['api.digiflazz.com/*' => Http::failedConnection()]);

        try {
            $this->adapter()->listProducts();
            $this->fail('A connection failure should surface to the caller.');
        } catch (ConnectionException) {
        }

        Http::assertSentCount(1);
    }

    public function test_other_calls_still_retry_a_connection_failure(): void
    {
        Sleep::fake();
        Http::fake(['api.digiflazz.com/*' => Http::failedConnection()]);

        try {
            $this->adapter()->checkBalance();
        } catch (ConnectionException) {
        }

        Http::assertSentCount(4);
    }
}
