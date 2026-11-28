<?php

namespace Tests\Feature\NightMarket;

use App\Models\AdminUser;
use App\Models\Affiliate;
use App\Models\AffiliateGame;
use App\Models\Game;
use App\Models\NightMarketCard;
use App\Models\Order;
use App\Models\Package;
use App\Models\PlatformSettings;
use App\Models\Supplier;
use App\Services\Membership\MembershipSessionTokenService;
use App\Services\NightMarket\NightMarketCardService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * ADR-141 decisions 3, 6–11, 24, 25 and 28 (item 187 PR 3b): dealing,
 * showing and rerolling a verified email's weekly cards.
 */
class NightMarketCardsTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'buyer@example.com';

    private Game $mlbb;

    private Game $pubg;

    /** @var array<string, Package> */
    private array $p = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        // Saturday 13:00 Malaysia: inside the 2026-11-27 window.
        $this->travelTo(CarbonImmutable::parse('2026-11-28 13:00:00', 'Asia/Kuala_Lumpur'));

        PlatformSettings::current()->update(['night_market_enabled' => true]);
        $this->primaryAffiliate()->update(['night_market_enabled' => true, 'is_owned' => true]);

        $this->mlbb = Game::query()->create(['name' => 'MLBB', 'slug' => 'mlbb', 'is_active' => true]);
        $this->pubg = Game::query()->create(['name' => 'PUBG', 'slug' => 'pubg', 'is_active' => true]);

        foreach ([86 => 1000, 172 => 2000, 257 => 3000, 344 => 4000, 429 => 5000, 514 => 6000] as $diamonds => $cost) {
            $this->p["m{$diamonds}"] = $this->package($this->mlbb, $diamonds, $cost);
        }
        foreach ([60 => 1000, 325 => 5000] as $uc => $cost) {
            $this->p["u{$uc}"] = $this->package($this->pubg, $uc, $cost);
        }
    }

    private function package(Game $game, int $denomination, int $cost, array $overrides = []): Package
    {
        $supplier = Supplier::query()->firstOrCreate(['slug' => 'digiflazz'], ['name' => 'Digiflazz', 'api_config' => [], 'currency' => 'IDR']);

        return Package::query()->create(array_merge([
            'game_id' => $game->id,
            'name' => "{$denomination} pack",
            'denomination' => $denomination,
            'cost_price' => $cost,
            'standard_selling_price' => (int) round($cost * 1.15),
            'markup_percent' => 15,
            'is_active' => true,
            'supplier_id' => $supplier->id,
            'supplier_package_ref' => "{$game->slug}-{$denomination}-".uniqid(),
        ], $overrides));
    }

    private function bought(Package $package, int $times, string $email = self::EMAIL, ?Affiliate $brand = null): void
    {
        Order::factory()->count($times)->delivered()->create([
            'affiliate_id' => ($brand ?? $this->primaryAffiliate())->id,
            'customer_email' => $email,
            'game_id' => $package->game_id,
            'package_id' => $package->id,
        ]);
    }

    private function headers(string $email = self::EMAIL, ?int $brandId = null): array
    {
        return ['Authorization' => 'Bearer '.app(MembershipSessionTokenService::class)->issue($brandId ?? $this->primaryAffiliate()->id, $email)];
    }

    public function test_cards_follow_purchase_share_with_one_upsize_card(): void
    {
        $this->bought($this->p['m172'], 5);
        $this->bought($this->p['m86'], 2);
        $this->bought($this->p['u60'], 3);

        $response = $this->getJson('/api/night-market/cards', $this->headers())->assertOk();

        $this->assertSame('cards', $response->json('state'));
        $cards = collect($response->json('cards'));
        $this->assertCount(4, $cards);
        // 7 MLBB to 3 PUBG: three MLBB cards and one PUBG card.
        $this->assertSame(3, $cards->where('game.id', $this->mlbb->id)->count());
        $this->assertSame(1, $cards->where('game.id', $this->pubg->id)->count());
        // The upsize is the next MLBB package by price above the most-bought (172).
        $upsize = $cards->where('is_upsize', true);
        $this->assertCount(1, $upsize);
        $this->assertSame($this->p['m257']->id, $upsize->first()['package']['id']);
        // Beside the upsize: the usual pack, one "try this" MLBB pack never bought, and the PUBG pack.
        $ids = $cards->pluck('package.id');
        $this->assertContains($this->p['m172']->id, $ids);
        $this->assertContains($this->p['u60']->id, $ids);
        $try = $ids->diff([$this->p['m172']->id, $this->p['m257']->id, $this->p['u60']->id])->values();
        $this->assertCount(1, $try);
        $this->assertContains($try[0], [$this->p['m344']->id, $this->p['m429']->id, $this->p['m514']->id]);
        $this->assertSame(4, $ids->unique()->count());
        // Decision 22: each card says why it was dealt.
        $kinds = $cards->pluck('kind', 'package.id');
        $this->assertSame('upsize', $kinds[$this->p['m257']->id]);
        $this->assertSame('usual', $kinds[$this->p['m172']->id]);
        $this->assertSame('usual', $kinds[$this->p['u60']->id]);
        $this->assertSame('try', $kinds[$try[0]]);

        foreach (NightMarketCard::all() as $card) {
            // A buyer with a Delivered order: the whole 60–90% range, in 5% steps.
            $this->assertTrue($card->cut_permille >= 600 && $card->cut_permille <= 900 && $card->cut_permille % 50 === 0);
            $this->assertSame(self::EMAIL, $card->email);
            $this->assertSame('2026-11-27', $card->week_key->format('Y-m-d'));
        }

        // Customer-facing prices only: never a cost or profit field.
        $first = $cards->first();
        $this->assertSame(['id', 'game', 'package', 'is_upsize', 'kind', 'status', 'buyable', 'normal_price_sen', 'price_sen', 'saving_sen', 'revealed'], array_keys($first));
        $this->assertLessThan($first['normal_price_sen'], $first['price_sen']);
        $this->assertSame($first['normal_price_sen'] - $first['price_sen'], $first['saving_sen']);
    }

    public function test_the_cards_flip_once_then_show_directly_and_are_stored_not_redealt(): void
    {
        $this->bought($this->p['m172'], 2);

        $first = $this->getJson('/api/night-market/cards', $this->headers())->assertOk();
        $this->assertFalse($first->json('cards.0.revealed'));

        $second = $this->getJson('/api/night-market/cards', $this->headers())->assertOk();
        $this->assertTrue($second->json('cards.0.revealed'));
        $this->assertSame($first->json('cards.*.id'), $second->json('cards.*.id'));

        Cache::flush();
        $third = $this->getJson('/api/night-market/cards', $this->headers())->assertOk();
        $this->assertTrue($third->json('cards.0.revealed'));
        $this->assertSame($first->json('cards.*.id'), $third->json('cards.*.id'));
        $this->assertSame(count($first->json('cards')), NightMarketCard::query()->count());
    }

    public function test_no_history_asks_for_a_game_then_deals_its_best_sellers_from_the_shallow_half(): void
    {
        // Someone else's orders make 344 and 429 the best sellers.
        $this->bought($this->p['m344'], 3, 'other@example.com');
        $this->bought($this->p['m429'], 2, 'other@example.com');

        $ask = $this->getJson('/api/night-market/cards', $this->headers())->assertOk();
        $this->assertSame('pick_game', $ask->json('state'));
        $this->assertEqualsCanonicalizing([$this->mlbb->id, $this->pubg->id], $ask->json('games.*.id'));
        $this->assertSame(0, NightMarketCard::query()->count());

        $dealt = $this->postJson('/api/night-market/cards', ['game_id' => $this->mlbb->id], $this->headers())->assertOk();

        $cards = collect($dealt->json('cards'));
        $this->assertCount(4, $cards);
        $this->assertTrue($cards->every(fn ($c) => $c['game']['id'] === $this->mlbb->id));
        $this->assertSame(4, $cards->pluck('package.id')->unique()->count());
        // No upsize without a usual pack.
        $this->assertFalse($cards->contains('is_upsize', true));
        // No Delivered order behind this email: only 60–75%.
        $this->assertTrue(NightMarketCard::all()->every(fn ($c) => $c->cut_permille >= 600 && $c->cut_permille <= 750));

        // A second pick does not deal again.
        $this->postJson('/api/night-market/cards', ['game_id' => $this->pubg->id], $this->headers())->assertOk();
        $this->assertSame(4, NightMarketCard::query()->count());
    }

    public function test_history_counts_across_owned_brands_but_never_a_third_party_brand(): void
    {
        $owned = Affiliate::query()->create(['business_name' => 'Ohaha', 'email' => 'o@x.test', 'markup_pct' => 0, 'status' => 'active', 'is_owned' => true]);
        $thirdParty = Affiliate::query()->create(['business_name' => 'Pajo', 'email' => 'p@x.test', 'markup_pct' => 0, 'status' => 'active', 'is_owned' => false]);
        $this->bought($this->p['u60'], 2, brand: $owned);
        $this->bought($this->p['m86'], 5, brand: $thirdParty);

        $cards = collect($this->getJson('/api/night-market/cards', $this->headers())->assertOk()->json('cards'));

        $this->assertTrue($cards->every(fn ($c) => $c['game']['id'] === $this->pubg->id));
    }

    public function test_never_deals_a_package_the_storefront_does_not_sell_or_that_saves_too_little(): void
    {
        $this->p['m257']->update(['is_active' => false]);
        // Margin too small: 15% of RM1 is under the RM0.50 minimum saving at 75%.
        $tiny = $this->package($this->mlbb, 5, 100);
        // A dearer sibling of 86 (same denomination): the catalog lists the cheaper one.
        $sibling = $this->package($this->mlbb, 86, 1100);
        $this->bought($tiny, 3);
        $this->bought($this->p['m86'], 2);

        $hidden = Game::query()->create(['name' => 'Hidden', 'slug' => 'hidden', 'is_active' => true]);
        AffiliateGame::withoutAffiliateScope()->create(['affiliate_id' => $this->primaryAffiliate()->id, 'game_id' => $hidden->id, 'is_visible' => false]);
        $this->bought($this->package($hidden, 10, 5000), 4);
        $login = Game::query()->create(['name' => 'Roblox', 'slug' => 'roblox', 'is_active' => true, 'validation_rules' => ['credential_fields' => [['key' => 'username']]]]);
        $this->bought($this->package($login, 10, 5000), 4);

        $ids = collect($this->getJson('/api/night-market/cards', $this->headers())->assertOk()->json('cards'))->pluck('package.id');

        $this->assertNotContains($this->p['m257']->id, $ids);
        $this->assertNotContains($tiny->id, $ids);
        $this->assertNotContains($sibling->id, $ids);
        $this->assertTrue(NightMarketCard::query()->whereIn('game_id', [$hidden->id, $login->id])->doesntExist());
        $this->assertContains($this->p['m86']->id, $ids);
    }

    public function test_one_free_reroll_replaces_only_the_cards_not_bought(): void
    {
        $this->bought($this->p['m172'], 3);
        $this->bought($this->p['u60'], 1);

        $before = collect($this->getJson('/api/night-market/cards', $this->headers())->json('cards'));
        $this->assertTrue($this->getJson('/api/night-market/cards', $this->headers())->json('reroll_available'));
        $held = NightMarketCard::query()->findOrFail($before->first()['id']);
        $held->update(['status' => NightMarketCard::STATUS_RESERVED, 'order_id' => Order::query()->first()->id]);

        $after = collect($this->postJson('/api/night-market/cards/reroll', [], $this->headers())->assertOk()->json('cards'));

        $this->assertCount(4, $after);
        $this->assertContains($held->id, $after->pluck('id'));
        $this->assertSame(3, NightMarketCard::query()->where('status', NightMarketCard::STATUS_REPLACED)->count());
        $this->assertEmpty(array_intersect($before->pluck('id')->slice(1)->all(), $after->pluck('id')->all()));
        $this->assertSame(4, $after->pluck('package.id')->unique()->count());
        $this->assertFalse($after->firstWhere('id', '!=', $held->id)['revealed']);

        $this->postJson('/api/night-market/cards/reroll', [], $this->headers())->assertStatus(422);
        $this->assertFalse($this->getJson('/api/night-market/cards', $this->headers())->json('reroll_available'));
    }

    public function test_a_newcomer_swap_deals_four_new_cards_from_the_picked_game(): void
    {
        // Prod 2026-11-28: a newcomer's swap dealt nothing (no history, no game), so the
        // four cards were replaced by none and the next open asked for a game again.
        $before = $this->postJson('/api/night-market/cards', ['game_id' => $this->mlbb->id], $this->headers())->assertOk()->json('cards.*.id');

        $after = collect($this->postJson('/api/night-market/cards/reroll', [], $this->headers())->assertOk()->json('cards'));

        $this->assertCount(4, $after);
        $this->assertTrue($after->every(fn ($c) => $c['game']['id'] === $this->mlbb->id));
        $this->assertEmpty(array_intersect($before, $after->pluck('id')->all()));
        $this->assertSame('cards', $this->getJson('/api/night-market/cards', $this->headers())->json('state'));
    }

    public function test_a_swap_that_can_deal_nothing_keeps_the_cards_and_the_swap(): void
    {
        $this->bought($this->p['m172'], 3);
        $before = $this->getJson('/api/night-market/cards', $this->headers())->json('cards.*.id');
        // Every package now saves too little to deal.
        NightMarketCard::query()->update(['status' => NightMarketCard::STATUS_AVAILABLE]);
        Package::query()->update(['is_active' => false]);

        $this->postJson('/api/night-market/cards/reroll', [], $this->headers())->assertStatus(422);

        $this->assertSame(0, NightMarketCard::query()->where('status', NightMarketCard::STATUS_REPLACED)->count());
        $this->assertSame($before, NightMarketCard::query()->orderBy('id')->pluck('id')->all());
    }

    public function test_a_checkout_change_to_a_card_drops_the_cached_answer(): void
    {
        $this->bought($this->p['m172'], 2);
        $cardId = $this->getJson('/api/night-market/cards', $this->headers())->json('cards.0.id');
        $order = Order::factory()->create(['affiliate_id' => $this->primaryAffiliate()->id, 'customer_email' => self::EMAIL, 'game_id' => $this->mlbb->id, 'package_id' => NightMarketCard::query()->find($cardId)->package_id, 'night_market_card_id' => $cardId]);

        $this->assertTrue(app(NightMarketCardService::class)->reserve($order));

        $card = collect($this->getJson('/api/night-market/cards', $this->headers())->json('cards'))->firstWhere('id', $cardId);
        $this->assertSame('reserved', $card['status']);
        $this->assertFalse($card['buyable']);
    }

    public function test_closed_off_and_unverified(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Kuala_Lumpur'));
        $this->getJson('/api/night-market/cards')
            ->assertOk()
            ->assertJson(['state' => 'closed', 'opens_at' => CarbonImmutable::parse('2026-12-04 20:00:00', 'Asia/Kuala_Lumpur')->toISOString()]);

        $this->travelTo(CarbonImmutable::parse('2026-11-28 13:00:00', 'Asia/Kuala_Lumpur'));
        $this->getJson('/api/night-market/cards')->assertUnauthorized();
        $other = Affiliate::query()->create(['business_name' => 'Ohaha', 'email' => 'o@x.test', 'markup_pct' => 0, 'status' => 'active', 'is_owned' => true]);
        $this->getJson('/api/night-market/cards', $this->headers(brandId: $other->id))->assertUnauthorized();

        PlatformSettings::current()->update(['night_market_enabled' => false]);
        $this->getJson('/api/night-market/cards', $this->headers())->assertForbidden();

        PlatformSettings::current()->update(['night_market_enabled' => true]);
        $this->primaryAffiliate()->update(['is_owned' => false]);
        $this->getJson('/api/night-market/cards', $this->headers())->assertForbidden();
        $this->assertSame(0, NightMarketCard::query()->count());
    }

    public function test_a_newcomer_gets_four_of_the_top_eight_best_sellers_at_random(): void
    {
        // Ten MLBB products; four more beyond the six from setUp, with sales on eight of them.
        foreach ([600, 700, 800, 900] as $d) {
            $this->p["m{$d}"] = $this->package($this->mlbb, $d, 1000 + $d);
        }
        $unsold = [$this->p['m800']->id, $this->p['m900']->id];
        $this->withoutMiddleware(ThrottleRequests::class);
        foreach (['m86', 'm172', 'm257', 'm344', 'm429', 'm514', 'm600', 'm700'] as $key) {
            $this->bought($this->p[$key], 1, 'other@example.com');
        }

        $sets = [];
        foreach (range(1, 12) as $i) {
            $email = "new{$i}@example.com";
            $ids = $this->postJson('/api/night-market/cards', ['game_id' => $this->mlbb->id], $this->headers($email))->assertOk()->json('cards.*.package.id');
            $this->assertCount(4, $ids);
            $this->assertEmpty(array_intersect($unsold, $ids));
            sort($ids);
            $sets[implode(',', $ids)] = true;
        }

        // 70 possible sets of 4 from 8: twelve newcomers almost surely don't all share one.
        $this->assertGreaterThan(1, count($sets));
    }

    public function test_the_try_this_card_is_never_a_pack_the_customer_bought(): void
    {
        foreach (['m86', 'm172', 'm257'] as $key) {
            $this->bought($this->p[$key], 2);
        }

        foreach (range(1, 6) as $i) {
            NightMarketCard::query()->delete();
            Cache::flush();
            $ids = collect($this->getJson('/api/night-market/cards', $this->headers())->assertOk()->json('cards'))->pluck('package.id');

            // Every card but one is a pack bought before (the usual packs and the upsize);
            // the one left is a pack never bought.
            $bought = [$this->p['m86']->id, $this->p['m172']->id, $this->p['m257']->id];
            $this->assertCount(1, $ids->diff($bought)->filter(fn ($id) => in_array($id, [$this->p['m344']->id, $this->p['m429']->id, $this->p['m514']->id], true)));
        }
    }

    /** Decision 27: the admin order detail carries the card (week, dealt cut, upsize). */
    public function test_the_admin_order_detail_shows_the_card(): void
    {
        $card = NightMarketCard::query()->create(['affiliate_id' => $this->primaryAffiliate()->id, 'email' => self::EMAIL, 'week_key' => '2026-11-27', 'game_id' => $this->mlbb->id, 'package_id' => $this->p['m172']->id, 'cut_permille' => 750, 'is_upsize' => true]);
        $order = Order::factory()->create(['pricing_basis' => 'night-market', 'game_id' => $this->mlbb->id, 'package_id' => $this->p['m172']->id, 'night_market_card_id' => $card->id]);
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));

        $this->getJson("/api/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('night_market_card.id', $card->id)
            ->assertJsonPath('night_market_card.week_key', '2026-11-27')
            ->assertJsonPath('night_market_card.cut_permille', 750)
            ->assertJsonPath('night_market_card.is_upsize', true);
    }
}
