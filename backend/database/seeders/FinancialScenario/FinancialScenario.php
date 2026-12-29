<?php

namespace Database\Seeders\FinancialScenario;

use App\Models\AccountingPeriodClose;
use App\Models\AdminUser;
use App\Models\Affiliate;
use App\Models\AffiliateDomain;
use App\Models\BudgetEnvelope;
use App\Models\CashAccount;
use App\Models\CurrencyRate;
use App\Models\Game;
use App\Models\JokiSetting;
use App\Models\JokiTier;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\Package;
use App\Models\PaymentMethod;
use App\Models\Reseller;
use App\Models\ResellerTier;
use App\Models\Supplier;
use App\Models\Voucher;
use App\Models\WhatsAppGroup;
use App\Services\Accounting\AccountingEvidenceService;
use App\Services\Accounting\EvidenceSubject;
use App\Services\Accounting\MonthCloseService;
use App\Services\Accounting\PaidFrom;
use App\Services\Accounting\StatementFigures;
use App\Services\Accounting\SupplierFundingService;
use App\Services\Affiliate\AffiliateDomainStatus;
use App\Services\Fulfillment\ManualDeliveryService;
use App\Services\Fulfillment\OrderFulfillmentService;
use App\Services\Fulfillment\OrderSettlementService;
use App\Services\Joki\JokiAssignmentService;
use App\Services\Joki\JokiCatalog;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\Fake\FakePaymentGateway;
use App\Services\Payment\HitPay\HitPayGateway;
use App\Services\Payment\PaymentGateway;
use App\Services\Reseller\ResellerApiKeyService;
use App\Services\Reseller\ResellerClosureService;
use App\Services\Reseller\ResellerWalletService;
use App\Services\Supplier\SupplierOutcome;
use App\Services\Voucher\VoucherService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * ADR-127 decision 12: builds realistic money data by driving the real
 * system, never by writing order or ledger rows. Customer and partner
 * actions go through the real HTTP routes (checkout, the CHIP webhook,
 * the Reseller API), so prices are resolved server-side exactly as in
 * production; back-office actions call the admin's own services.
 *
 * Safe by construction: everything runs in this process (`sync` queue),
 * every outbound HTTP call is refused, mail and notifications are faked,
 * and the payment gateway and API supplier are zero-network fakes. It
 * refuses to run in production. Used by the invariant tests (a small
 * set) and by `FinancialScenarioSeeder` (the full local dev data set).
 *
 * Time is Malaysia wall-clock (`at('2026-09-30 23:59')`).
 */
final class FinancialScenario
{
    use HitPayFlows;
    use MoneyFlows;

    public readonly ScriptedSupplierAdapter $supplierAdapter;

    public readonly Supplier $apiSupplier;

    /** The IDR supplier (Digiflazz-like): prices in rupiah, funded in ringgit at its own deposit rate. */
    public readonly ScriptedSupplierAdapter $idrAdapter;

    public readonly Supplier $idrSupplier;

    /** @var list<Package> */
    public readonly array $idrPackages;

    public readonly Affiliate $platform;

    public readonly Affiliate $affiliate;

    public readonly Reseller $reseller;

    public readonly AdminUser $admin;

    /** @var list<Package> */
    public readonly array $packages;

    private readonly string $apiKey;

    private int $sequence = 0;

    /** The world (catalog, brands, the reseller's opening top-up) is created at `$startsAt`, Malaysia time. */
    public static function boot(string $startsAt): self
    {
        if (app()->isProduction()) {
            throw new RuntimeException('The financial scenario never runs in production.');
        }

        // The array cache keeps rate limits from leaking between runs on a
        // dev DB whose cache store is the database (the clock is replayed).
        config(['queue.default' => 'sync', 'broadcasting.default' => 'null', 'cache.default' => 'array']);
        Http::preventStrayRequests();
        Http::fake();
        Mail::fake();
        Notification::fake();
        Carbon::setTestNow(CarbonImmutable::parse($startsAt, 'Asia/Kuala_Lumpur')->utc());

        return new self;
    }

    private function __construct()
    {
        $this->supplierAdapter = new ScriptedSupplierAdapter;
        $gateway = new FakePaymentGateway;
        app()->instance(PaymentGateway::class, $gateway);
        app()->instance('payment-gateway.chip', $gateway);

        $this->apiSupplier = Supplier::query()->firstOrCreate(
            ['slug' => 'scenario-api'],
            ['name' => 'Scenario API Supplier', 'driver' => 'scenario-api', 'funding_mode' => Supplier::FUNDING_PREPAID, 'api_config' => [], 'currency' => 'MYR', 'is_active' => true],
        );
        app()->instance('supplier-adapter.scenario-api', $this->supplierAdapter);

        // ADR-022 2026-12-10 addendum: Touch 'n Go on HitPay, its payouts scripted in memory.
        app()->instance('payment-gateway.'.HitPayGateway::KEY, $gateway);
        $this->hitPayPayouts = new ScenarioPayoutSource;
        app()->instance('payout-source.'.HitPayGateway::KEY, $this->hitPayPayouts);
        PaymentMethod::query()->firstOrCreate(
            ['channel_code' => 'TNG_SCN'],
            ['label' => 'Scenario Touch n Go', 'category' => 'ewallet', 'gateway' => HitPayGateway::KEY, 'is_active' => true, 'percentage_rate' => 1.9, 'flat_fee_minor' => 0],
        );

        PaymentMethod::query()->firstOrCreate(
            ['channel_code' => 'FPX_SCN'],
            ['label' => 'Scenario FPX', 'category' => 'fpx', 'gateway' => 'chip', 'is_active' => true, 'percentage_rate' => 0.0, 'flat_fee_minor' => 100],
        );

        $this->admin = AdminUser::query()->firstOrCreate(
            ['email' => 'scenario-admin@pekangame.test'],
            ['name' => 'Scenario Admin', 'password' => Str::random(40), 'role' => 'super_admin', 'is_active' => true],
        );

        $this->platform = Affiliate::query()->firstOrCreate(
            ['is_primary' => true],
            ['business_name' => 'PekanGame', 'markup_pct' => 0, 'status' => 'active', 'is_owned' => true],
        );
        $this->affiliate = $this->affiliateBrand();
        $this->packages = $this->catalog();
        [$this->reseller, $this->apiKey] = $this->walletReseller();

        if (! CurrencyRate::query()->where('from', 'IDR')->where('to', 'MYR')->exists()) {
            $this->setIdrRate(0.000270);
        }
        $this->idrAdapter = new ScriptedSupplierAdapter(fn (int $sen) => round($sen / 100 / $this->idrRate()));
        $this->idrSupplier = Supplier::query()->firstOrCreate(
            ['slug' => 'scenario-idr'],
            ['name' => 'Scenario IDR Supplier', 'driver' => 'scenario-idr', 'funding_mode' => Supplier::FUNDING_PREPAID, 'api_config' => [], 'currency' => 'IDR', 'is_active' => true],
        );
        app()->instance('supplier-adapter.scenario-idr', $this->idrAdapter);
        $this->idrPackages = $this->idrCatalog();
    }

    /** Moves the clock to a Malaysia wall-clock time; every following action happens then. */
    /**
     * The admin sends the whole balance back by bank transfer, then records the closure on the same
     * Malaysia day (ADR-131 decisions 12-14): the ledger debit and the bank movement fall together.
     */
    public function closeResellerAccount(string $bankReference = 'SCENARIO-REFUND'): int
    {
        $refunded = app(ResellerClosureService::class)->close($this->reseller, $this->admin->id, now('Asia/Kuala_Lumpur')->toDateString(), $bankReference);
        // ADR-083 2026-11-25 addendum: a closure refund has no file field; its proof goes into the evidence store.
        $refund = LedgerEntry::query()->where('owner_id', $this->reseller->id)->where('type', 'wallet_closure_refund')->latest('id')->first();
        if ($refund !== null) {
            app(AccountingEvidenceService::class)->add(EvidenceSubject::WalletClosureRefund, $refund->id, UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf'), null, $this->admin->id);
        }
        $this->bank(-$refunded);

        return $refunded;
    }

    /** ADR-004 2026-11-12 addendum: the admin transfers a customer-cash voucher's balance today, then records it. */
    public function refundVoucherInCash(Voucher $voucher): int
    {
        $refund = app(VoucherService::class)->refundInCash($voucher, $this->admin->id, now('Asia/Kuala_Lumpur')->toDateString(), [
            'bank_name' => 'Maybank', 'bank_account_no' => '112233445566', 'bank_account_holder' => 'Scenario Buyer', 'bank_reference' => 'SCENARIO-CASH-REFUND',
        ], UploadedFile::fake()->create('transfer.pdf', 10, 'application/pdf'), 'Scenario cash refund');
        $this->bank(-$refund->amount_sen);

        return $refund->amount_sen;
    }

    public function at(string $malaysiaTime): self
    {
        Carbon::setTestNow(CarbonImmutable::parse($malaysiaTime, 'Asia/Kuala_Lumpur')->utc());

        return $this;
    }

    /** A guest checkout on the platform brand, or on the affiliate's own domain. */
    public function storefrontOrder(Package $package, bool $onAffiliateBrand = false, ?int $customer = null, ?string $voucherCode = null, bool $asMember = false, string $channel = 'FPX_SCN', ?string $promoCode = null): Order
    {
        $n = ++$this->sequence;
        $c = $customer ?? $n;
        $headers = $onAffiliateBrand ? ['X-Storefront-Host' => $this->affiliateHost()] : [];
        // A signed-in member gets member pricing (ADR-068); the token names the brand.
        if ($asMember) {
            $headers['Authorization'] = 'Bearer '.$this->memberToken($c);
        }

        $this->call('POST', '/api/checkout', array_filter([
            'game_id' => $package->game_id,
            'package_id' => $package->id,
            'customer_email' => "buyer{$c}@scenario.test",
            'customer_name' => "Buyer {$c}",
            'customer_phone' => '60123'.str_pad((string) $c, 6, '0', STR_PAD_LEFT),
            'player_id' => (string) (100000000 + $c),
            'channel_code' => $channel,
            'idempotency_key' => (string) Str::uuid(),
            'voucher_code' => $voucherCode,
            'promo_code' => $promoCode,
        ]), $headers);

        return Order::query()->latest('id')->firstOrFail();
    }

    /** CHIP reports the payment as paid; fulfillment runs in this process. */
    public function pay(Order $order): Order
    {
        // A voucher that covers the whole order pays it at checkout; CHIP never sees it.
        if ($order->payment_status !== PaymentStatus::Pending) {
            return $order->fresh();
        }

        $this->chipPaid($order->payment_ref, $order->order_number, $order->final_amount);

        return $order->fresh();
    }

    /** An order through the Reseller REST API, paid from the wallet at placement. */
    public function resellerApiOrder(Package $package): Order
    {
        $n = ++$this->sequence;
        $this->call('POST', '/api/reseller/v1/orders', [
            'product_code' => $package->game->reseller_code.'-'.$package->denomination,
            'player_id' => (string) (200000000 + $n),
            'idempotency_key' => (string) Str::uuid(),
        ], ['Authorization' => "Bearer {$this->apiKey}"]);

        return Order::query()->latest('id')->firstOrFail();
    }

    /** The supplier reports a Pending order delivered (its webhook or the poll), at the order's catalog cost. */
    public function supplierDelivers(Order $order): Order
    {
        return app(OrderFulfillmentService::class)->finalizePendingDelivery(
            $order->fresh(),
            SupplierOutcome::Success,
            $order->supplier_ref,
            ['supplier_ref' => $order->supplier_ref, 'status' => 'delivered', 'price' => $this->adapterFor($order->supplier)->price($order->cost_price)],
        );
    }

    /** The admin confirms a NeedsReview order on the supplier's dashboard: its invoice and the price charged, in ringgit. */
    public function adminConfirmsDelivered(Order $order, int $chargedSen): Order
    {
        return app(OrderFulfillmentService::class)->markDeliveredManually(
            $order->fresh(),
            'SCN-INV-'.$order->id,
            $chargedSen / 100,
            'Scenario: matched on the supplier dashboard',
            $this->admin->name,
        );
    }

    /**
     * Joki switched on as the admin does it (ADR-126): the catalog, the
     * panel switch (and the payout share, when given) and the platform brand. Returns the penjoki, each a
     * pay-after manual supplier with its own WhatsApp group.
     *
     * @return list<Supplier>
     */
    public function enableJoki(?float $payoutSharePct = null, int $penjokiCount = 2): array
    {
        app(JokiCatalog::class)->ensure();
        // A null share keeps the panel's own settings (the dev DB's).
        $settings = JokiSetting::current();
        $settings->update(array_filter([
            'is_enabled' => true,
            'payout_share_pct' => $payoutSharePct,
            'terms_html' => blank($settings->terms_html) ? '<p>Scenario terms.</p>' : null,
        ], fn ($v) => $v !== null));
        $this->platform->update(['joki_enabled' => true]);

        return array_map(function (int $i) {
            $penjoki = Supplier::query()->firstOrCreate(['slug' => "scenario-penjoki-{$i}"], [
                'name' => "Scenario Penjoki {$i}", 'driver' => Supplier::DRIVER_MANUAL, 'funding_mode' => Supplier::FUNDING_PAY_AFTER,
                'api_config' => [], 'currency' => 'MYR', 'joki_role' => Supplier::JOKI_PENJOKI, 'is_active' => true,
            ]);
            WhatsAppGroup::query()->firstOrCreate(['owner_type' => 'supplier', 'owner_id' => $penjoki->id], ['whatsapp_group_id' => "scenario-penjoki-{$i}@g.us"]);

            return $penjoki;
        }, range(1, $penjokiCount));
    }

    /**
     * A joki checkout on the platform brand through the one /checkout,
     * priced by the server from the climb (ADR-126). A rank is
     * [tier name, division or null, stars].
     *
     * @param  array{0: string, 1: ?int, 2: int}  $from
     * @param  array{0: string, 1: ?int, 2: int}  $to
     */
    public function jokiOrder(array $from, array $to, bool $express = false): Order
    {
        $calculator = app(JokiCatalog::class)->ensure();
        $n = ++$this->sequence;
        $rank = fn (array $r) => ['tier_id' => JokiTier::query()->where('name', $r[0])->value('id'), 'division' => $r[1], 'stars' => $r[2]];

        $this->call('POST', '/api/checkout', [
            'game_id' => $calculator->game_id,
            'package_id' => $calculator->id,
            'customer_email' => "joki{$n}@scenario.test",
            'customer_name' => "Joki Buyer {$n}",
            'customer_phone' => '60124'.str_pad((string) $n, 6, '0', STR_PAD_LEFT),
            'channel_code' => 'FPX_SCN',
            'idempotency_key' => (string) Str::uuid(),
            'credentials' => ['login_type' => 'Moonton', 'user_id' => (string) (300000000 + $n), 'login' => "player{$n}", 'password' => 'scenario-secret'],
            'credential_consent' => true,
            'joki' => ['from' => $rank($from), 'to' => $rank($to), 'is_express' => $express, 'hero_request' => 'Ling', 'role' => 'Jungler', 'play_window' => '8pm – 12am'],
        ]);

        return Order::query()->latest('id')->firstOrFail();
    }

    /** The admin gives a paid joki to a penjoki (or moves it to another). */
    public function assignJoki(Order $order, Supplier $penjoki): Order
    {
        return app(JokiAssignmentService::class)->assign($order->fresh(), $penjoki->id, $this->admin->name);
    }

    /** The penjoki sends `.done`: delivered at the agreed payout. */
    public function penjokiDelivers(Order $order): Order
    {
        $order = $order->fresh();

        return app(ManualDeliveryService::class)->confirmDelivered($order, null, null, 'penjoki', $order->supplier_id, 'supplier_bot');
    }

    /** The penjoki sends `.gagal`: the order fails and the penjoki is owed nothing. */
    public function penjokiFails(Order $order, string $reason = 'Scenario: could not climb'): Order
    {
        $order = $order->fresh();

        return app(ManualDeliveryService::class)->confirmFailed($order, $reason, 'penjoki', $order->supplier_id, 'supplier_bot');
    }

    /** The founder records a bank transfer to a supplier: funding an API supplier, or paying a penjoki what is owed (MYR). */
    public function supplierTransfer(Supplier $supplier, int $amountSen): void
    {
        app(SupplierFundingService::class)->recordTransfer(
            $supplier, now('Asia/Kuala_Lumpur')->toDateString(), 'bank', $amountSen, 0, 'MYR',
            number_format($amountSen / 100, 2, '.', ''), null, 'SCN-TRF-'.(++$this->sequence), UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf'), $this->admin->id, PaidFrom::CompanyAccount,
        );
        $this->bank(-$amountSen);
    }

    /** The admin credits the reseller's wallet after a bank transfer. */
    public function topUpWallet(int $amountSen): void
    {
        app(ResellerWalletService::class)->manualCredit($this->reseller, $amountSen, 'Scenario top-up', UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf'), $this->admin->id, 'scenario-topup-'.Str::uuid());
        $this->bank($amountSen);
    }

    /** The admin compensates a Failed order (store-credit voucher, ADR-024). */
    public function compensate(Order $order): Order
    {
        app(OrderSettlementService::class)->settle($order, $this->admin->id, 'Scenario compensation');

        return $order->fresh();
    }

    /** The admin closes a month as on the Monthly Summary: all profit to one envelope, the bank balance as counted. */
    public function closeMonth(int $year, int $month): AccountingPeriodClose
    {
        $closes = app(MonthCloseService::class);
        $preview = $closes->preview($year, $month);
        $envelope = BudgetEnvelope::query()->where('is_active', true)->orderBy('id')->firstOrFail();
        $bank = CashAccount::query()->firstOrCreate(['name' => 'Scenario Bank'], ['is_active' => true]);
        foreach (CashAccount::query()->where('is_active', true)->pluck('id') as $accountId) {
            app(AccountingEvidenceService::class)->add(EvidenceSubject::BankStatement, AccountingEvidenceService::bankStatementId($accountId, $year, $month), UploadedFile::fake()->create('scenario-statement.pdf', 1, 'application/pdf'), null, $this->admin->id);
        }

        return $closes->close(
            $year,
            $month,
            $preview['allocate_sen'] === 0 ? [] : [['budget_envelope_id' => $envelope->id, 'amount_sen' => $preview['allocate_sen']]],
            // The scenario's bank holds all the cash; any other account is counted at 0.
            array_map(function (array $a) use ($bank, $year, $month) {
                $opening = $a['last_balance_sen'] ?? 0;
                $closing = $a['id'] === $bank->id ? $this->bankAsOf(CarbonImmutable::create($year, $month, 1)->endOfMonth()->toDateString()) : 0;

                return ['cash_account_id' => $a['id'], 'opening_sen' => $opening, 'in_sen' => max(0, $closing - $opening), 'out_sen' => max(0, $opening - $closing), 'balance_sen' => $closing];
            }, app(StatementFigures::class)->asked($year, $month)),
            'Scenario: CHIP fee estimate on unsettled payments',
            $this->admin->id,
        );
    }

    /** The wallet balance as the Reseller API reports it to the reseller. */
    public function apiBalanceSen(): int
    {
        return $this->call('GET', '/api/reseller/v1/balance', [], ['Authorization' => "Bearer {$this->apiKey}"])['balance_sen'];
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, mixed>
     */
    private function call(string $method, string $uri, array $payload, array $headers = []): array
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => '10.0.'.intdiv($this->sequence, 250).'.'.($this->sequence % 250 + 1)];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        $request = Request::create($uri, $method, server: $server, content: json_encode($payload));
        $response = app(Kernel::class)->handle($request);

        if ($response->getStatusCode() >= 300) {
            throw new RuntimeException("Scenario {$method} {$uri} answered {$response->getStatusCode()}: ".$response->getContent());
        }

        return json_decode((string) $response->getContent(), true) ?? [];
    }

    private function affiliateHost(): string
    {
        return 'shop.scenario.test';
    }

    private function affiliateBrand(): Affiliate
    {
        $affiliate = Affiliate::query()->firstOrCreate(
            ['business_name' => 'Scenario Affiliate'],
            ['markup_pct' => 10, 'max_markup_pct' => 30, 'status' => 'active'],
        );
        AffiliateDomain::query()->firstOrCreate(
            ['hostname' => $this->affiliateHost()],
            ['affiliate_id' => $affiliate->id, 'status' => AffiliateDomainStatus::Active, 'is_primary' => true, 'payments_approved_at' => now()], // ADR-131: CHIP-approved
        );

        return $affiliate;
    }

    /** @return list<Package> */
    private function catalog(): array
    {
        $game = Game::query()->firstOrCreate(
            ['slug' => 'scenario-mlbb'],
            ['name' => 'Scenario MLBB', 'is_active' => true, 'reseller_code' => 'SCN'],
        );

        return array_map(fn (array $p) => Package::query()->firstOrCreate(
            ['game_id' => $game->id, 'denomination' => $p[0]],
            ['name' => "{$p[0]} Diamonds", 'cost_price' => $p[1], 'standard_selling_price' => $p[2], 'markup_percent' => 0, 'is_active' => true, 'supplier_id' => $this->apiSupplier->id, 'supplier_package_ref' => "SCN-{$p[0]}"],
        ), [[86, 421, 500], [172, 842, 990], [429, 2105, 2450], [878, 4210, 4890]]);
    }

    /**
     * Free Fire on the IDR supplier. Each package's ringgit cost is its
     * rupiah price at today's rate, as price sync would set it (ADR-033).
     *
     * @return list<Package>
     */
    private function idrCatalog(): array
    {
        $game = Game::query()->firstOrCreate(
            ['slug' => 'scenario-ff'],
            ['name' => 'Scenario Free Fire', 'is_active' => true, 'reseller_code' => 'SCF'],
        );

        return array_map(function (array $p) use ($game) {
            $cost = (int) round($p[1] * $this->idrRate() * 100);

            return Package::query()->firstOrCreate(
                ['game_id' => $game->id, 'denomination' => $p[0]],
                ['name' => "{$p[0]} Diamonds", 'cost_price' => $cost, 'standard_selling_price' => (int) round($cost * 1.15), 'markup_percent' => 15, 'is_active' => true, 'supplier_id' => $this->idrSupplier->id, 'supplier_package_ref' => "SCF-{$p[0]}"],
            );
        }, [[100, 15_000], [310, 46_000], [720, 105_000]]);
    }

    /** @return array{Reseller, string} */
    private function walletReseller(): array
    {
        $tier = ResellerTier::query()->firstOrCreate(['name' => 'Scenario Gold'], ['markup_percent' => 5, 'is_active' => true, 'sort_order' => 99]);
        $reseller = Reseller::query()->firstOrCreate(['business_name' => 'Scenario Reseller'], ['reseller_tier_id' => $tier->id, 'is_active' => true]);
        app(LedgerService::class)->openAccount(LedgerOwnerType::ResellerWallet, $reseller->id);

        if (app(ResellerWalletService::class)->balance($reseller) === 0) {
            app(ResellerWalletService::class)->manualCredit($reseller, 500_000, 'Scenario opening top-up', UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf'), $this->admin->id, 'scenario-opening-topup-'.$reseller->id);
            $this->bank(500_000);
        }

        return [$reseller, app(ResellerApiKeyService::class)->issue($reseller, 'Scenario key')['plainText']];
    }
}
