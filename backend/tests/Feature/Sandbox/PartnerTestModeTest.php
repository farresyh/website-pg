<?php

namespace Tests\Feature\Sandbox;

use App\Http\Middleware\RequirePortalEmailCode;
use App\Jobs\Reseller\DeliverResellerWebhook;
use App\Models\AdminUser;
use App\Models\AffiliateUser;
use App\Models\Game;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\Package;
use App\Models\PartnerApplication;
use App\Models\Reseller;
use App\Models\ResellerApiKey;
use App\Models\ResellerTier;
use App\Models\ResellerWebhookDelivery;
use App\Models\Supplier;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Partner\PartnerReadinessService;
use App\Services\Reseller\ResellerApiKeyService;
use App\Services\Reseller\Webhook\ResellerWebhookService;
use App\Services\Sandbox\SandboxOrderService;
use App\Services\Sandbox\SandboxScenario;
use App\Services\Sandbox\SandboxWallet;
use App\Services\Sandbox\TestPlayer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** ADR-161: what a partner's test key does, end to end, and that nothing real moves. */
class PartnerTestModeTest extends TestCase
{
    use RefreshDatabase;

    private const LIVE_BALANCE = 10_000;

    private const PRICE = 1100;

    private Reseller $reseller;

    private Game $game;

    private string $testKey;

    private string $liveKey;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->fakeOutboundDns();
        $this->primaryAffiliate();

        $supplier = Supplier::query()->create(['name' => 'S', 'slug' => 's', 'api_config' => [], 'currency' => 'MYR']);
        $this->game = Game::query()->create(['name' => 'Mobile Legends Malaysia', 'slug' => 'mlbb-my', 'reseller_code' => 'MLMY', 'is_active' => true]);
        $this->package(14, $supplier->id);

        $tier = ResellerTier::query()->create(['name' => 'Gold', 'markup_percent' => 10, 'is_active' => true, 'sort_order' => 1]);
        $this->reseller = Reseller::query()->create(['business_name' => 'Acme', 'reseller_tier_id' => $tier->id, 'is_active' => true]);
        app(LedgerService::class)->openAccount(LedgerOwnerType::ResellerWallet, $this->reseller->id);
        app(LedgerService::class)->credit(LedgerOwnerType::ResellerWallet, $this->reseller->id, self::LIVE_BALANCE, 'wallet_topup');

        $keys = app(ResellerApiKeyService::class);
        $this->testKey = $keys->issue($this->reseller, 'Staging', isTest: true)['plainText'];
        $this->liveKey = $keys->issue($this->reseller, 'Live')['plainText'];
    }

    private function package(int $denomination, int $supplierId, array $with = []): Package
    {
        return Package::query()->create([
            'game_id' => $this->game->id, 'name' => "{$denomination} Diamond", 'denomination' => $denomination,
            'cost_price' => 1000, 'standard_selling_price' => 1200,
            'supplier_id' => $supplierId, 'supplier_package_ref' => "A{$denomination}", 'is_active' => true, ...$with,
        ]);
    }

    private function order(string $key, string $playerId = TestPlayer::Delivered->value, string $idempotencyKey = 'same-key-1', array $with = []): TestResponse
    {
        return $this->postJson('/api/reseller/v1/orders', ['product_code' => 'MLMY-14', 'player_id' => $playerId, 'idempotency_key' => $idempotencyKey, ...$with], ['Authorization' => "Bearer {$key}"]);
    }

    private function read(string $path, string $key): TestResponse
    {
        return $this->getJson("/api/reseller/v1{$path}", ['Authorization' => "Bearer {$key}"]);
    }

    private function assertNothingRealMoved(): void
    {
        $this->assertSame(self::LIVE_BALANCE, app(LedgerService::class)->balance(LedgerOwnerType::ResellerWallet, $this->reseller->id));
        $this->assertSame(1, LedgerEntry::query()->where('owner_type', '!=', LedgerOwnerType::ResellerTestWallet->value)->count());
        $this->assertSame(0, Order::query()->real()->count());
        Http::assertNothingSent();
    }

    /** @return array<string, array{TestPlayer, string, string, bool}> player, at once, in the end, refunded */
    public static function players(): array
    {
        return [
            'delivered' => [TestPlayer::Delivered, 'delivered', 'delivered', false],
            'failed' => [TestPlayer::Failed, 'failed', 'failed', true],
            'pending then delivered' => [TestPlayer::PendingDelivered, 'pending', 'delivered', false],
            'pending then failed' => [TestPlayer::PendingFailed, 'pending', 'failed', true],
            'needs review' => [TestPlayer::NeedsReview, 'needs_review', 'needs_review', false],
            'cutoff' => [TestPlayer::Cutoff, 'not_started', 'delivered', false],
        ];
    }

    #[DataProvider('players')]
    public function test_a_test_player_plays_its_story_on_play_money(TestPlayer $player, string $first, string $last, bool $refunded): void
    {
        $number = $this->order($this->testKey, $player->value)->assertCreated()->assertHeader('X-Test-Mode', 'true')
            ->assertJsonPath('is_test', true)->assertJsonPath('price_sen', self::PRICE)->json('order_number');
        $this->read("/orders/{$number}", $this->testKey)->assertOk()->assertJsonPath('delivery_status', $first);

        // As the scheduler does, a few minutes on.
        foreach (range(1, 4) as $_) {
            $this->travel(2)->minutes();
            $this->artisan('app:advance-sandbox-orders')->assertSuccessful();
        }

        $this->read("/orders/{$number}", $this->testKey)->assertJsonPath('delivery_status', $last)->assertJsonPath('wallet_refunded', $refunded);
        $this->read('/balance', $this->testKey)->assertJsonPath('balance_sen', SandboxWallet::OPENING_BALANCE_SEN - ($refunded ? 0 : self::PRICE));
        $this->assertNothingRealMoved();
    }

    public function test_a_test_key_refuses_a_real_player_so_it_cannot_run_a_live_shop(): void
    {
        $this->order($this->testKey, '123456789')->assertUnprocessable()->assertHeader('X-Test-Mode', 'true')
            ->assertJsonPath('error', 'VALIDATION_FAILED')->assertJsonStructure(['details' => ['player_id']]);
        // A story that needs a package of several parts, on a single one.
        $this->order($this->testKey, TestPlayer::ComboPartial->value)->assertUnprocessable()->assertJsonStructure(['details' => ['player_id']]);

        $this->assertSame(0, Order::query()->count());
    }

    public function test_the_partner_docs_list_every_test_player(): void
    {
        $page = (string) file_get_contents(base_path('../docs-site/src/content/docs/testing.md'));

        foreach (TestPlayer::cases() as $player) {
            $this->assertStringContainsString("| `{$player->value}` |", $page);
        }
    }

    /** The finding that would have broken a sale: one unique index holds both. */
    public function test_the_same_idempotency_key_works_once_in_test_and_once_live(): void
    {
        Queue::fake();
        $test = $this->order($this->testKey)->assertCreated()->json('order_number');
        $live = $this->order($this->liveKey)->assertCreated()->assertHeaderMissing('X-Test-Mode')->assertJsonPath('is_test', false)->json('order_number');

        $this->assertNotSame($test, $live);
        $this->order($this->testKey)->assertOk()->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('order_number', $test);
        $this->order($this->liveKey)->assertOk()->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('order_number', $live);
        $this->order($this->testKey, TestPlayer::Failed->value)->assertConflict()->assertJsonPath('error', 'IDEMPOTENCY_KEY_CONFLICT');
        $this->assertSame(self::LIVE_BALANCE - self::PRICE, app(LedgerService::class)->balance(LedgerOwnerType::ResellerWallet, $this->reseller->id));
    }

    public function test_each_key_sees_only_its_own_side(): void
    {
        Queue::fake();
        $test = $this->order($this->testKey)->json('order_number');
        $live = $this->order($this->liveKey)->json('order_number');
        // One we placed for ourselves on this account is the partner's to see on neither side.
        $ours = app(SandboxOrderService::class)->place(Package::query()->firstOrFail(), SandboxScenario::Delivered, $this->reseller)->order_number;

        $this->assertSame([$test], array_column($this->read('/orders', $this->testKey)->json('items'), 'order_number'));
        $this->assertSame([$live], array_column($this->read('/orders', $this->liveKey)->json('items'), 'order_number'));
        $this->read("/orders/{$live}", $this->testKey)->assertNotFound();
        $this->read("/orders/{$test}", $this->liveKey)->assertNotFound();
        $this->read("/orders/{$ours}", $this->testKey)->assertNotFound();
        $this->read('/balance', $this->liveKey)->assertJsonPath('balance_sen', self::LIVE_BALANCE - self::PRICE)->assertHeaderMissing('X-Test-Mode');
        // The same prices as live, so a partner's margin check is tested on real ones.
        $this->assertSame($this->read('/catalog', $this->liveKey)->json(), $this->read('/catalog', $this->testKey)->json());
    }

    public function test_a_price_ceiling_and_too_little_balance_refuse_as_live_does(): void
    {
        $this->order($this->testKey, with: ['max_price_sen' => 1])->assertUnprocessable()->assertJsonPath('error', 'PRICE_CHANGED');
        $this->order($this->testKey, TestPlayer::InsufficientBalance->value)->assertUnprocessable()->assertHeader('X-Test-Mode', 'true')->assertJsonPath('error', 'INSUFFICIENT_BALANCE');
        $this->assertSame(0, Order::query()->count());
    }

    /** The partner has no screen to add play money, so running out must not stop a test. */
    public function test_a_used_up_test_balance_starts_again_by_itself(): void
    {
        $this->package(5000, Supplier::query()->firstOrFail()->id, ['cost_price' => 200_000, 'standard_selling_price' => 240_000]);
        app(SandboxWallet::class)->setBalance($this->reseller, self::PRICE - 1, null);
        $this->order($this->testKey)->assertCreated();
        $this->read('/balance', $this->testKey)->assertJsonPath('balance_sen', SandboxWallet::OPENING_BALANCE_SEN - self::PRICE);

        // Dearer than what it starts with: refilled to the price itself.
        $this->order($this->testKey, idempotencyKey: 'dear-key-1', with: ['product_code' => 'MLMY-5000'])->assertCreated();
        $this->read('/balance', $this->testKey)->assertJsonPath('balance_sen', 0);
        $this->assertNothingRealMoved();
    }

    public function test_test_orders_have_their_own_limits(): void
    {
        Queue::fake();
        for ($i = 0; $i < 20; $i++) {
            $this->order($this->testKey, with: ['product_code' => ''])->assertUnprocessable()->assertHeader('X-RateLimit-Limit', '20');
        }
        $this->order($this->testKey)->assertStatus(429)->assertHeader('X-Test-Mode', 'true')->assertHeader('Retry-After');
        $this->order($this->liveKey)->assertCreated()->assertHeader('X-RateLimit-Limit', '60')->assertHeader('X-RateLimit-Remaining', '59');
    }

    public function test_events_of_a_test_order_go_to_the_test_endpoint_only(): void
    {
        Http::fake(['*' => Http::response()]);
        $webhooks = app(ResellerWebhookService::class);
        $webhooks->setEndpoint($this->reseller, 'https://live.example.test/hook');
        $this->order($this->testKey, TestPlayer::Delivered->value, 'no-endpoint-yet')->assertCreated();
        Http::assertNothingSent();

        $secret = $webhooks->setEndpoint($this->reseller->fresh(), 'https://staging.example.test/hook', isTest: true)['secret'];
        $number = $this->order($this->testKey, TestPlayer::Failed->value, 'with-endpoint')->json('order_number');
        app(SandboxOrderService::class)->place(Package::query()->firstOrFail(), SandboxScenario::Delivered, $this->reseller->fresh());
        $this->travel(2)->minutes();
        $this->artisan('app:advance-sandbox-orders')->assertSuccessful();

        $this->assertEqualsCanonicalizing(['order.failed', 'order.refunded'], Http::recorded()
            ->map(function (array $pair) use ($secret, $number) {
                $this->assertSame('https://staging.example.test/hook', $pair[0]->url());
                $this->assertSame(ResellerWebhookService::sign($secret, $pair[0]->body()), $pair[0]->header('X-Hub-Signature-256')[0]);
                $this->assertSame([$number, true], [$pair[0]['order_number'], $pair[0]['is_test']]);

                return $pair[0]['event'];
            })->all());
    }

    public function test_a_test_event_waits_behind_every_live_one(): void
    {
        $this->assertSame(['reseller-webhooks', 'reseller-test-webhooks'], config('horizon.defaults.supervisor-reseller-webhooks.queue'));
        $this->assertSame('reseller-test-webhooks', (new DeliverResellerWebhook(1, isTest: true))->queue);
        $this->assertSame('reseller-webhooks', (new DeliverResellerWebhook(1))->queue);
    }

    public function test_a_test_key_does_not_wait_for_the_documents_but_dies_with_the_account(): void
    {
        PartnerApplication::query()->forceCreate([
            'reseller_id' => $this->reseller->id, 'self_serve' => true, 'status' => 'approved', 'source' => 'public',
            'applicant_type' => 'individual', 'owner_name' => 'Aina', 'email' => 'aina@example.test', 'phone' => '0123456789',
        ]);
        $keys = app(ResellerApiKeyService::class);
        $this->assertStringStartsWith('pgrk_test_', $keys->issue($this->reseller, 'Another', isTest: true)['plainText']);
        try {
            $keys->issue($this->reseller, 'Live');
            $this->fail('A live key waits for the review.');
        } catch (ValidationException) {
        }

        $this->reseller->forceFill(['is_active' => false])->save();
        $this->order($this->testKey)->assertForbidden()->assertJsonPath('error', 'RESELLER_INACTIVE');
    }

    public function test_a_test_key_and_endpoint_do_not_count_as_being_set_up(): void
    {
        ResellerApiKey::query()->where('is_test', false)->delete();
        app(ResellerWebhookService::class)->setEndpoint($this->reseller, 'https://staging.example.test/hook', isTest: true);

        $steps = collect(app(PartnerReadinessService::class)->forResellers([$this->reseller])[$this->reseller->id]->toArray()['steps'])->keyBy('key');
        $this->assertStringNotContainsString('api_key', (string) $steps['order_channel']['detail']);
        $this->assertNull($this->reseller->fresh()->webhook);
    }

    public function test_our_delete_all_leaves_a_partners_test_orders(): void
    {
        $theirs = $this->order($this->testKey)->json('order_number');
        app(SandboxOrderService::class)->place(Package::query()->firstOrFail(), SandboxScenario::Delivered, $this->reseller);
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));

        $this->deleteJson('/api/middleware/sandbox')->assertOk();
        $this->assertSame([$theirs], Order::query()->pluck('order_number')->all());
    }

    public function test_the_portal_manages_test_keys_apart_from_live_ones(): void
    {
        $user = AffiliateUser::query()->create(['owner_type' => 'reseller', 'owner_id' => $this->reseller->id, 'name' => 'S', 'email' => 's@acme.test', 'password' => 'x', 'is_active' => true]);
        $portal = fn (string $method, string $path, array $body = []) => $this->withToken($user->createToken('affiliate')->plainTextToken)->json($method, "/api/reseller-portal{$path}", $body);
        $liveId = ResellerApiKey::query()->where('is_test', false)->sole()->id;
        $testId = ResellerApiKey::query()->where('is_test', true)->sole()->id;

        // No emailed code for a test key, and still one for a live key.
        $portal('POST', '/test-mode/api-keys', ['name' => 'Second'])->assertCreated();
        $portal('POST', '/test-mode/api-keys', ['name' => 'Third'])->assertUnprocessable();
        $portal('POST', '/api-keys', ['name' => 'Live'])->assertForbidden()->assertJsonPath('code', 'email_code_required');
        // The way round the code that must stay shut.
        $portal('PATCH', "/test-mode/api-keys/{$liveId}", ['allowed_ips' => []])->assertNotFound();
        $portal('DELETE', "/test-mode/api-keys/{$liveId}")->assertNotFound();
        $this->withoutMiddleware(RequirePortalEmailCode::class);
        $portal('PATCH', "/api-keys/{$testId}", ['allowed_ips' => []])->assertNotFound();

        $this->assertSame([$liveId], array_column($portal('GET', '/api-keys')->json(), 'id'));
        $this->assertCount(2, $portal('GET', '/test-mode/api-keys')->json());

        $portal('POST', '/test-mode/webhook', ['url' => 'https://staging.example.test/hook'])->assertCreated();
        $portal('GET', '/webhook')->assertJsonPath('webhook', null);
        $portal('GET', '/test-mode/webhook')->assertJsonPath('webhook.url', 'https://staging.example.test/hook');

        Queue::fake([DeliverResellerWebhook::class]);
        $this->order($this->testKey)->assertCreated();
        $this->assertSame(1, ResellerWebhookDelivery::query()->count());
        $portal('GET', '/test-mode/webhook/deliveries')->assertJsonPath('total', 1);
        $portal('GET', '/webhook/deliveries')->assertJsonPath('total', 0);
        $portal('GET', '/orders')->assertJsonPath('total', 0);
    }
}
