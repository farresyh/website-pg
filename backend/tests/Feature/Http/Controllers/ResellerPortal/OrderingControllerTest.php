<?php

namespace Tests\Feature\Http\Controllers\ResellerPortal;

use App\Jobs\FulfillOrderJob;
use App\Models\AdminUser;
use App\Models\AffiliateUser;
use App\Models\Game;
use App\Models\Order;
use App\Models\Package;
use App\Models\PlatformSettings;
use App\Models\PlayerRegionMapping;
use App\Models\PlayerValidatorProfile;
use App\Models\Reseller;
use App\Models\ResellerTier;
use App\Models\Supplier;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PlacedVia;
use App\Services\PlayerValidation\PlayerValidationResult;
use App\Services\PlayerValidation\PlayerValidator;
use App\Services\PlayerValidation\ProviderUnavailableException;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/** ADR-159 decisions 10 to 17: ordering in the reseller portal. */
class OrderingControllerTest extends TestCase
{
    use RefreshDatabase;

    private Reseller $reseller;

    private Game $game;

    private Package $package;

    private string $token;

    private int $validatorCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->primaryAffiliate();

        $supplier = Supplier::query()->create(['name' => 'Gamevion', 'slug' => 'gamevion', 'api_config' => [], 'currency' => 'MYR']);
        $this->game = Game::query()->create(['name' => 'Mobile Legends Malaysia', 'slug' => 'mlbb-my', 'reseller_code' => 'MLMY', 'is_active' => true]);
        $this->package = Package::query()->create([
            'game_id' => $this->game->id, 'name' => '14 Diamond', 'denomination' => 14, 'cost_price' => 1000, 'standard_selling_price' => 1200,
            'supplier_id' => $supplier->id, 'supplier_package_ref' => 'A', 'is_active' => true,
        ]);

        $tier = ResellerTier::query()->create(['name' => 'Gold', 'markup_percent' => 10, 'is_active' => true, 'sort_order' => 1]);
        $this->reseller = Reseller::query()->create([
            'business_name' => 'Acme', 'reseller_tier_id' => $tier->id, 'is_active' => true, 'portal_ordering_pilot' => true,
        ]);
        app(LedgerService::class)->openAccount(LedgerOwnerType::ResellerWallet, $this->reseller->id);
        app(LedgerService::class)->credit(LedgerOwnerType::ResellerWallet, $this->reseller->id, 5000, 'wallet_topup');

        $user = AffiliateUser::query()->create([
            'owner_type' => 'reseller', 'owner_id' => $this->reseller->id, 'name' => 'Ali',
            'email' => 'ali@acme.test', 'password' => Hash::make('secret-password'), 'is_active' => true,
        ]);
        $this->token = $user->createToken('portal')->plainTextToken;
        PersonalAccessToken::query()->update(['email_code_at' => now()]);
    }

    /** @param array<string, mixed> $body */
    private function portal(string $method, string $path, array $body = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->token)->json($method, "/api/reseller-portal{$path}", $body);
    }

    /** @param array<string, mixed> $changes */
    private function order(array $changes = []): TestResponse
    {
        return $this->portal('POST', '/orders', $changes + [
            'product_code' => 'MLMY-14', 'player_id' => '123456789', 'max_price_sen' => 1100, 'idempotency_key' => (string) Str::uuid(),
        ]);
    }

    private function balance(): int
    {
        return app(LedgerService::class)->balance(LedgerOwnerType::ResellerWallet, $this->reseller->id);
    }

    /** @param Closure(): PlayerValidationResult $answer */
    private function checksIdsWith(Closure $answer): PlayerValidatorProfile
    {
        $this->app->bind('player-validator.mlbb', fn () => new class(function () use ($answer) {
            $this->validatorCalls++;

            return $answer();
        }) implements PlayerValidator
        {

            public function __construct(private readonly Closure $answer) {}

            public function validate(string $playerId, ?string $serverId): PlayerValidationResult
            {
                return ($this->answer)();
            }
        });
        $profile = PlayerValidatorProfile::query()->create(['name' => 'ML', 'key' => 'mlbb']);
        $this->game->update(['player_validator_enabled' => true, 'player_validator_profile_id' => $profile->id]);

        return $profile;
    }

    public function test_an_order_charges_the_tier_price_once_and_goes_to_delivery(): void
    {
        $this->order()->assertCreated();

        $order = Order::query()->sole();
        $this->assertSame(PlacedVia::ResellerPortal, $order->placed_via);
        $this->assertSame(1100, $order->final_amount);
        $this->assertSame(3900, $this->balance());
        Queue::assertPushed(FulfillOrderJob::class, 1);
    }

    public function test_a_closed_portal_shows_no_prices_and_takes_no_order(): void
    {
        $this->reseller->update(['portal_ordering_pilot' => false]);

        $this->portal('GET', '/ordering')->assertOk()->assertExactJson(['open' => false]);
        $this->portal('GET', '/ordering/catalog')->assertForbidden();
        $this->portal('POST', '/ordering/quote', ['product_code' => 'MLMY-14', 'player_id' => '123456789'])->assertForbidden()->assertJsonPath('code', 'ordering_closed');
        $this->order()->assertForbidden()->assertJsonPath('code', 'ordering_closed');
        $this->assertSame(5000, $this->balance());

        PlatformSettings::current()->update(['portal_ordering_open' => true]);
        $this->portal('GET', '/ordering')->assertExactJson(['open' => true]);
        $this->portal('GET', '/ordering/catalog')->assertOk()->assertJsonPath('games.0.packages.0.price_sen', 1100);
        $this->order()->assertCreated();
    }

    public function test_the_first_order_of_a_sign_in_needs_the_emailed_code(): void
    {
        PersonalAccessToken::query()->update(['email_code_at' => null]);

        $this->order()->assertForbidden()->assertJsonPath('code', 'email_code_required');
        $this->assertSame(0, Order::query()->count());
        $this->portal('POST', '/ordering/quote', ['product_code' => 'MLMY-14', 'player_id' => '123456789'])->assertOk();
    }

    public function test_a_password_reset_holds_ordering(): void
    {
        AffiliateUser::query()->update(['actions_held_until' => now()->addHours(5)]);

        $this->order()->assertForbidden()->assertJsonPath('code', 'password_reset_hold');
        $this->assertSame(0, Order::query()->count());
    }

    public function test_the_quote_shows_the_name_price_and_balance_and_places_nothing(): void
    {
        $this->checksIdsWith(fn () => PlayerValidationResult::valid('mlbb', 'TestNick', 'MY'));

        $this->portal('POST', '/ordering/quote', ['product_code' => 'mlmy-14', 'player_id' => '123456789'])->assertOk()->assertExactJson([
            'product_code' => 'MLMY-14', 'game_name' => 'Mobile Legends Malaysia', 'package_name' => '14 Diamond',
            'player_id' => '123456789', 'server_id' => null, 'id_checked' => true, 'nickname' => 'TestNick',
            'price_sen' => 1100, 'balance_sen' => 5000, 'repeat_of' => null,
        ]);
        $this->assertSame(0, Order::query()->count());

        // The confirmed order does not ask the provider again for the ID it just passed.
        $this->order()->assertCreated();
        $this->assertSame(1, $this->validatorCalls);
    }

    public function test_a_wrong_id_is_refused_even_when_the_quote_was_skipped(): void
    {
        $this->checksIdsWith(fn () => PlayerValidationResult::invalid('mlbb'));

        $this->order()->assertUnprocessable()->assertJsonPath('code', 'invalid_player')->assertJsonStructure(['errors' => ['player_id']]);
        $this->order(['player_id' => 'abc'])->assertUnprocessable()->assertJsonPath('code', 'invalid_player');
        $this->assertSame(0, Order::query()->count());
    }

    public function test_an_id_from_another_region_names_the_right_game(): void
    {
        $profile = $this->checksIdsWith(fn () => PlayerValidationResult::valid('mlbb', 'TestNick', 'ID'));
        $indonesia = Game::query()->create(['name' => 'Mobile Legends Indonesia', 'slug' => 'ml-id', 'reseller_code' => 'MLID', 'is_active' => true]);
        PlayerRegionMapping::query()->create(['player_validator_profile_id' => $profile->id, 'country_code' => 'ID', 'country_name' => 'Indonesia', 'game_id' => $indonesia->id]);

        $response = $this->order()->assertUnprocessable();
        $this->assertStringContainsString('Mobile Legends Indonesia', $response->json('message'));
        $this->assertSame(0, Order::query()->count());
    }

    public function test_an_id_check_that_cannot_answer_does_not_stop_the_order(): void
    {
        $this->checksIdsWith(fn () => throw new ProviderUnavailableException('down'));

        $this->portal('POST', '/ordering/quote', ['product_code' => 'MLMY-14', 'player_id' => '123456789'])->assertOk()->assertJsonPath('id_checked', false);
        $this->order()->assertCreated();
    }

    public function test_a_retry_returns_the_same_order_even_if_the_package_is_gone(): void
    {
        $key = (string) Str::uuid();
        $first = $this->order(['idempotency_key' => $key])->assertCreated()->json('order_number');

        $this->package->update(['is_active' => false]);
        $this->order(['idempotency_key' => $key])->assertOk()->assertJsonPath('order_number', $first);

        $this->order(['idempotency_key' => $key, 'player_id' => '987654321'])->assertConflict()->assertJsonPath('code', 'order_changed');
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(3900, $this->balance());
        Queue::assertPushed(FulfillOrderJob::class, 1);
    }

    public function test_a_higher_price_is_refused_and_shown(): void
    {
        $this->package->update(['cost_price' => 1100]);

        $this->order()->assertConflict()->assertJsonPath('code', 'price_changed')->assertJsonPath('details.price_sen', 1210);
        $this->assertSame(5000, $this->balance());
    }

    public function test_a_repeat_on_any_channel_is_asked_about_not_blocked(): void
    {
        $number = $this->order()->assertCreated()->json('order_number');
        // Placed by the bot, on another supplier's package for the same product.
        $other = $this->package->replicate()->fill(['supplier_package_ref' => 'B', 'is_active' => false]);
        $other->save();
        Order::query()->update(['placed_via' => PlacedVia::ResellerBot->value, 'checkout_idempotency_key' => 'wa:1:1', 'package_id' => $other->id]);

        $this->portal('POST', '/ordering/quote', ['product_code' => 'MLMY-14', 'player_id' => '123456789'])->assertJsonPath('repeat_of.order_number', $number);
        $this->order()->assertConflict()->assertJsonPath('code', 'repeat_order')->assertJsonPath('details.repeat_of.order_number', $number);
        $this->assertSame(1, Order::query()->count());

        $this->order(['player_id' => '555555555'])->assertCreated();
        $this->order(['accept_repeat' => true])->assertCreated();
    }

    public function test_a_failed_or_older_order_is_not_a_repeat(): void
    {
        $this->order()->assertCreated();
        Order::query()->update(['delivery_status' => DeliveryStatus::Failed->value]);
        $this->order()->assertCreated();

        Order::query()->update(['delivery_status' => DeliveryStatus::Delivered->value, 'created_at' => now()->subMinutes(11)]);
        $this->order()->assertCreated();
    }

    public function test_an_order_above_the_balance_charges_nothing(): void
    {
        app(LedgerService::class)->debit(LedgerOwnerType::ResellerWallet, $this->reseller->id, 4000, 'debit');

        $this->order()->assertUnprocessable()->assertJsonPath('code', 'insufficient_balance');
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(1000, $this->balance());
    }

    public function test_an_admin_opens_it_for_one_reseller_then_for_all(): void
    {
        $this->reseller->update(['portal_ordering_pilot' => false]);
        $this->app['auth']->forgetGuards();
        $this->actingAsSteppedUp(AdminUser::factory()->superAdmin()->create());

        $this->putJson("/api/resellers/{$this->reseller->id}/portal-ordering", ['portal_ordering_pilot' => true])->assertOk()->assertJsonPath('portal_ordering_pilot', true);
        $this->assertTrue($this->reseller->fresh()->portal_ordering_pilot);
        $this->putJson('/api/settings/portal-ordering', ['portal_ordering_open' => true])->assertOk()->assertJsonPath('portal_ordering_open', true);
        $this->getJson('/api/resellers')->assertJsonPath('portal_ordering_open', true);
    }
}
