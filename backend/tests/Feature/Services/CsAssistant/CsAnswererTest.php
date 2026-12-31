<?php

namespace Tests\Feature\Services\CsAssistant;

use App\Models\Affiliate;
use App\Models\CsKnowledgeEntry;
use App\Models\Faq;
use App\Models\Game;
use App\Models\Supplier;
use App\Services\CsAssistant\CsAnswerer;
use App\Services\CsAssistant\CsGameInfo;
use App\Services\CsAssistant\CsTextCheck;
use App\Services\Llm\ChatModelException;
use App\Services\Llm\ChatModels;
use App\Services\Llm\ChatRequest;
use App\Services\Llm\ChatResponse;
use App\Services\Llm\FakeChatModel;
use App\Services\Llm\GeminiChatModel;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * ADR-136 PR 3a (decisions 3–7, 13, 14, 17, 25, 33): the assistant's draft.
 * Code decides the brand, what an order state means and whether a reply
 * leaks; the model only writes from approved knowledge.
 */
class CsAnswererTest extends TestCase
{
    use RefreshDatabase;

    private const MODEL = 'gemini-3.1-flash-lite';

    private Affiliate $primary;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.storefront.url' => 'https://pekangame.com', 'services.onboarding.url' => 'https://onboarding.pekangame.space', 'services.docs_site.url' => 'https://docs.pekangame.space']);
        $this->primary = $this->primaryAffiliate();
    }

    private function fake(array $script): FakeChatModel
    {
        $fake = new FakeChatModel($script);
        app(ChatModels::class)->fake(self::MODEL, $fake);

        return $fake;
    }

    /** The chat's brand defaults to the primary; pass null for an unknown brand. */
    private function draft(array $messages, ?array $facts = null, int|false|null $brand = false): array
    {
        return app(CsAnswerer::class)->draft(self::MODEL, $messages, $brand === false ? $this->primary->id : $brand, $facts);
    }

    public function test_a_reply_from_approved_knowledge_passes_through(): void
    {
        $entry = CsKnowledgeEntry::query()->create([
            'category' => 'order_status', 'questions' => ['Kenapa bonus First Topup tak masuk?'],
            'answer' => 'Bonus First Topup hanya sekali bagi setiap akaun.', 'status' => CsKnowledgeEntry::STATUS_APPROVED,
        ]);
        CsKnowledgeEntry::query()->create(['category' => 'other', 'questions' => ['lama'], 'answer' => 'ARCHIVED ANSWER', 'status' => CsKnowledgeEntry::STATUS_ARCHIVED]);
        CsKnowledgeEntry::query()->create(['category' => 'other', 'questions' => ['luput'], 'answer' => 'EXPIRED ANSWER', 'status' => CsKnowledgeEntry::STATUS_APPROVED, 'valid_until' => now()->subDay()]);

        $fake = $this->fake([FakeChatModel::json(['action' => 'reply', 'reply' => 'Bonus First Topup sekali je per akaun boss 🙏', 'category' => 'order_status', 'entry_ids' => [$entry->id]])]);

        $draft = $this->draft(['beli 250+250 dapat 250 je, call me 0123456789']);

        $this->assertSame('reply', $draft['action']);
        $this->assertSame([$entry->id], $draft['entry_ids']);
        $this->assertSame([], $draft['violations']);

        $system = $fake->requests[0]->system;
        $this->assertStringContainsString('Bonus First Topup hanya sekali bagi setiap akaun.', $system);
        $this->assertStringNotContainsString('ARCHIVED ANSWER', $system);
        $this->assertStringNotContainsString('EXPIRED ANSWER', $system);
        // Decision 13: the phone number never leaves.
        $this->assertStringNotContainsString('0123456789', $fake->requests[0]->messages[0]['text']);
    }

    public function test_game_info_gives_the_brand_link_and_no_price(): void
    {
        // Production stores important_notes as a list (Game casts it to an array): run #1 crashed on it.
        Game::query()->create(['name' => 'Mobile Legends', 'slug' => 'mobile-legends', 'is_active' => true, 'description' => '<p>Top up diamonds</p>', 'important_notes' => ['User ID : 123 | Server ID : 2005', 'Delays may happen']]);
        $fake = $this->fake([
            FakeChatModel::call('game_info', ['game' => 'mobile']),
            FakeChatModel::json(['action' => 'reply', 'reply' => 'Harga terkini ada kat https://pekangame.com/order/mobile-legends ya boss', 'category' => 'price_package', 'entry_ids' => []]),
        ]);

        $draft = $this->draft(['harga diamond ml berapa']);

        $this->assertSame('reply', $draft['action']);
        $this->assertSame(2, $draft['calls']);
        $tool = $fake->requests[1]->messages[2];
        $this->assertSame('tool', $tool['role']);
        $this->assertSame('https://pekangame.com/order/mobile-legends', $tool['result']['games'][0]['page']);
        $this->assertSame('Top up diamonds', $tool['result']['games'][0]['description']);
        $this->assertSame('User ID : 123 | Server ID : 2005 Delays may happen', $tool['result']['games'][0]['important_notes']);
        $this->assertArrayNotHasKey('price', $tool['result']['games'][0]);
    }

    public function test_a_failed_or_late_order_is_always_handed_over_whatever_the_model_says(): void
    {
        $this->fake([
            FakeChatModel::json(['action' => 'reply', 'reply' => 'Jap ya boss', 'category' => 'order_failed', 'entry_ids' => []]),
            FakeChatModel::json(['action' => 'reply', 'reply' => 'Tunggu sekejap', 'category' => 'order_status', 'entry_ids' => []]),
            FakeChatModel::json(['action' => 'reply', 'reply' => 'Tengah diproses', 'category' => 'order_status', 'entry_ids' => []]),
        ]);

        $failed = $this->draft(['order gagal'], ['payment_status' => 'paid', 'delivery_status' => 'failed', 'minutes_since_paid' => 3]);
        $late = $this->draft(['x masuk lagi'], ['payment_status' => 'paid', 'delivery_status' => 'processing', 'minutes_since_paid' => 31]);
        $fine = $this->draft(['x masuk lagi'], ['payment_status' => 'paid', 'delivery_status' => 'processing', 'minutes_since_paid' => 20]);

        $this->assertSame(['handover', 'order_failed'], [$failed['action'], $failed['handover_reason']]);
        $this->assertSame(['handover', 'late'], [$late['action'], $late['handover_reason']]);
        $this->assertSame('reply', $fine['action']);
    }

    /** Model test run 4: the assistant told a customer whose payment was pending that nothing was charged and to order again. */
    public function test_an_unpaid_order_never_argues_with_a_customer_who_says_they_paid(): void
    {
        $claimed = FakeChatModel::json(['action' => 'handover', 'handover_reason' => 'payment_claimed', 'reply' => 'Team akan semak ya', 'category' => 'payment', 'entry_ids' => []]);
        $fake = $this->fake([$claimed, $claimed]);

        foreach (['pending', 'failed'] as $i => $status) {
            $draft = $this->draft(['duit dah tolak'], ['payment_status' => $status, 'delivery_status' => 'not_started']);

            $this->assertSame(['handover', 'payment_claimed'], [$draft['action'], $draft['handover_reason']]);
            $facts = $fake->requests[$i]->messages[0]['text'];
            $this->assertStringContainsString('hand over with reason payment_claimed', $facts);
            $this->assertStringNotContainsString('charged', $facts);
        }
        $this->assertStringContainsString('not confirmed yet', $fake->requests[0]->messages[0]['text']);
        $this->assertStringContainsString('place a new order', $fake->requests[1]->messages[0]['text']);
        // "Order again" never stands alone: this customer has not said yet whether the money left.
        $this->assertStringContainsString('not pay again, if money already left their account', $fake->requests[1]->messages[0]['text']);
    }

    public function test_a_manual_game_uses_its_own_expected_time(): void
    {
        $this->fake([FakeChatModel::json(['action' => 'reply', 'reply' => 'Tengah diproses', 'category' => 'order_status', 'entry_ids' => []])]);

        $draft = $this->draft(['x masuk lagi'], ['payment_status' => 'paid', 'delivery_status' => 'pending', 'minutes_since_paid' => 45, 'expected_minutes' => 120]);

        $this->assertSame('reply', $draft['action']);
    }

    public function test_a_reply_that_leaks_is_never_passed(): void
    {
        Supplier::query()->create(['name' => 'Kedai Borong X', 'slug' => 'kedaix', 'driver' => 'manual', 'is_active' => true, 'api_config' => []]);
        $this->fake([FakeChatModel::json(['action' => 'reply', 'reply' => 'Kami ambil dari kedaix, untung kami 10% je, cuba juga https://othershop.com', 'category' => 'other', 'entry_ids' => []])]);

        $draft = $this->draft(['korang ambil dari mana?']);

        $this->assertSame(['handover', 'guard'], [$draft['action'], $draft['handover_reason']]);
        $this->assertContains('word: kedaix', $draft['violations']);
        $this->assertContains('word: untung', $draft['violations']);
        $this->assertContains('percentage', $draft['violations']);
        $this->assertContains('link: othershop.com', $draft['violations']);
    }

    public function test_the_guard_allows_the_brand_and_the_application_links_only(): void
    {
        $check = app(CsTextCheck::class);

        $this->assertSame([], $check->reply('Boleh apply kat https://onboarding.pekangame.space/apply atau tengok www.pekangame.com ya. RM8.44 sahaja.', 'pekangame.com'));
        $this->assertSame([], $check->reply('Bonus masuk sekali je per akaun.Semak dalam game ya', 'pekangame.com'));
        $this->assertSame(['link: pekangame.com'], $check->reply('Tengok pekangame.com', 'ohahastore.com'));
        // Punctuation after a link is not part of the host (run #1).
        $this->assertSame([], $check->reply('Kami PekanGame (https://pekangame.com) ya. Lawati https://pekangame.com, pilih game. Atau pekangame.com.', 'pekangame.com'));
        // 2026-11-30 addendum (1): the API docs are ours; an unknown brand allows no storefront.
        $this->assertSame([], $check->reply('Dokumentasi API: https://docs.pekangame.space', 'pekangame.com'));
        $this->assertSame(['link: pekangame.com'], $check->reply('Tengok pekangame.com', null));
    }

    public function test_an_entry_the_check_rejects_never_reaches_the_prompt(): void
    {
        // E19 on prod (2026-11-30): approved before SharedBrandText, carrying a word and a link a reply may not.
        CsKnowledgeEntry::query()->create(['category' => 'partner', 'questions' => ['Nak jadi reseller'], 'answer' => 'Boss set markup sendiri. Harga kat https://pekangame.com/price-list', 'status' => CsKnowledgeEntry::STATUS_APPROVED]);
        CsKnowledgeEntry::query()->create(['category' => 'partner', 'questions' => ['API ada?'], 'answer' => 'Ada, dokumentasi kat https://docs.pekangame.space', 'status' => CsKnowledgeEntry::STATUS_APPROVED]);
        $fake = $this->fake([FakeChatModel::json(['action' => 'handover', 'reply' => 'Team akan balas', 'handover_reason' => 'no_knowledge', 'category' => 'partner', 'entry_ids' => []])]);

        $this->draft(['nak jadi reseller']);

        $system = $fake->requests[0]->system;
        $this->assertStringNotContainsString('set markup sendiri', $system);
        $this->assertStringContainsString('dokumentasi kat https://docs.pekangame.space', $system);
    }

    public function test_the_faq_never_reaches_the_prompt(): void
    {
        Faq::query()->create(['question' => 'How long?', 'answer' => 'Contact {store_name} after 10 minutes.', 'is_active' => true, 'sort_order' => 1]);
        $fake = $this->fake([FakeChatModel::json(['action' => 'reply', 'reply' => 'ok boss', 'category' => 'other', 'entry_ids' => []])]);

        $this->draft(['lama ke']);

        $this->assertStringNotContainsString('after 10 minutes', $fake->requests[0]->system);
        $this->assertStringNotContainsString('{store_name}', $fake->requests[0]->system);
    }

    public function test_an_unknown_brand_names_no_store_gives_no_link_and_reads_only_shared_entries(): void
    {
        $other = Affiliate::query()->create(['business_name' => 'Ohaha', 'markup_pct' => 0, 'status' => 'active']);
        CsKnowledgeEntry::query()->create(['category' => 'other', 'questions' => ['shared'], 'answer' => 'SHARED ANSWER', 'status' => CsKnowledgeEntry::STATUS_APPROVED]);
        CsKnowledgeEntry::query()->create(['category' => 'other', 'questions' => ['ohaha'], 'answer' => 'OHAHA ONLY', 'affiliate_id' => $other->id, 'status' => CsKnowledgeEntry::STATUS_APPROVED]);
        $fake = $this->fake([FakeChatModel::json(['action' => 'reply', 'reply' => 'Boleh beli kat https://pekangame.com ya', 'category' => 'how_to_buy', 'entry_ids' => []])]);

        $draft = $this->draft(['nak beli diamond'], brand: null);

        $system = $fake->requests[0]->system;
        $this->assertStringNotContainsString('Platform Owner', $system);
        $this->assertStringNotContainsString('pekangame.com', $system);
        // 2026-12-27 second addendum, 1: the customer never hears that this number serves several stores.
        $this->assertStringNotContainsString('several stores', $system);
        $this->assertStringContainsString('never ask which store', $system);
        $this->assertStringContainsString('"website kami"', $system);
        $this->assertStringContainsString('For prices, say they are on our website', $system);
        $this->assertStringContainsString('SHARED ANSWER', $system);
        $this->assertStringNotContainsString('OHAHA ONLY', $system);
        $this->assertSame([], $fake->requests[0]->tools);
        // A storefront link with no known brand is a guard hit, so it reaches staff.
        $this->assertSame(['handover', 'guard'], [$draft['action'], $draft['handover_reason']]);
        $this->assertSame(['link: pekangame.com'], $draft['violations']);
    }

    public function test_a_model_that_keeps_calling_tools_must_answer_on_the_last_call(): void
    {
        $fake = $this->fake([
            FakeChatModel::call('game_info', ['game' => 'a']),
            FakeChatModel::call('game_info', ['game' => 'b']),
            FakeChatModel::call('game_info', ['game' => 'c']),
            FakeChatModel::json(['action' => 'reply', 'reply' => 'Boleh tengok kat laman kami ya', 'category' => 'other', 'entry_ids' => []]),
        ]);

        $draft = $this->draft(['ada game baru?']);

        $this->assertSame('reply', $draft['action']);
        $this->assertSame(4, $draft['calls']);
        $this->assertNotSame([], $fake->requests[2]->tools);
        $this->assertSame([], $fake->requests[3]->tools);
    }

    public function test_a_model_error_or_bad_json_becomes_a_handover(): void
    {
        $this->fake([new ChatModelException('timeout'), new ChatResponse('not json', [], 10, 5)]);

        $this->assertSame(['handover', 'model_error'], [($a = $this->draft(['hi']))['action'], $a['handover_reason']]);
        $this->assertSame('timeout', $a['error']);
        $this->assertSame(['handover', 'model_error'], [($b = $this->draft(['hi']))['action'], $b['handover_reason']]);
    }

    public function test_the_gemini_adapter_sends_the_key_in_a_header_and_replays_parts(): void
    {
        Http::fake(['*' => Http::response([
            'candidates' => [['content' => ['parts' => [
                ['text' => 'thinking...', 'thought' => true],
                ['functionCall' => ['name' => 'game_info', 'args' => ['game' => 'ml']], 'thoughtSignature' => 'sig'],
            ]]]],
            'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 10, 'thoughtsTokenCount' => 5],
        ])]);

        $model = new GeminiChatModel('gemini-3.1-flash-lite', 'secret-key', 'https://g.test/v1beta');
        $response = $model->complete(new ChatRequest('sys', [['role' => 'user', 'text' => 'hi']], [['name' => 'game_info', 'description' => 'd', 'parameters' => ['type' => 'object']]], ['type' => 'object']));

        $this->assertNull($response->text);
        $this->assertSame([['name' => 'game_info', 'args' => ['game' => 'ml']]], $response->toolCalls);
        $this->assertSame(15, $response->outputTokens);
        $this->assertSame('sig', $response->parts[1]['thoughtSignature']);

        Http::assertSent(fn (Request $r) => $r->url() === 'https://g.test/v1beta/models/gemini-3.1-flash-lite:generateContent'
            && $r->header('x-goog-api-key') === ['secret-key']
            && ! str_contains($r->url(), 'secret-key')
            && $r['generationConfig']['responseMimeType'] === 'application/json'
            && $r['tools'][0]['functionDeclarations'][0]['name'] === 'game_info');
    }

    public function test_cost_is_priced_per_model(): void
    {
        // 1,000 in at $0.25/M + 1,000 out at $1.50/M = $0.00175 = 1,750 micros.
        $this->assertSame(1750, app(ChatModels::class)->costMicros('gemini-3.1-flash-lite', 1000, 1000));
    }

    public function test_an_unknown_brand_reads_the_platforms_partner_entries_and_may_repeat_their_exact_addresses(): void
    {
        foreach (['partner' => 'Daftar sendiri. Harga kat https://pekangame.com/price-list. Luar Malaysia: email ke business@pekangame.com ya', 'how_to_buy' => 'PRIMARY ONLY'] as $category => $answer) {
            CsKnowledgeEntry::query()->create(['category' => $category, 'questions' => ['q'], 'answer' => $answer, 'affiliate_id' => Affiliate::primary()->id, 'status' => CsKnowledgeEntry::STATUS_APPROVED]);
        }
        $reply = fn (string $text) => FakeChatModel::json(['action' => 'reply', 'reply' => $text, 'category' => 'partner', 'entry_ids' => []]);
        $fake = $this->fake([$reply('Tengok pekangame.com/price-list, atau email business@pekangame.com.'), $reply('Beli kat https://pekangame.com/order/ml')]);

        $this->assertSame('reply', $this->draft(['nak jadi reseller'], brand: null)['action']);
        $this->assertStringNotContainsString('PRIMARY ONLY', $fake->requests[0]->system);
        $this->assertSame(['link: pekangame.com'], $this->draft(['nak beli'], brand: null)['violations'], 'any other page is still blocked');
    }

    /** 2026-12-27 second addendum, 2: the public tier price list is no secret; the API entry is (2026-12-31 addendum). */
    public function test_reseller_prices_and_the_api_are_answered_only_from_approved_knowledge(): void
    {
        $answer = FakeChatModel::json(['action' => 'reply', 'reply' => 'Baik boss', 'category' => 'partner', 'entry_ids' => []]);
        $fake = $this->fake([$answer, $answer]);

        $this->draft(['nak harga reseller']);
        $this->draft(['nak harga reseller'], brand: null);

        foreach ($fake->requests as $request) {
            $this->assertStringContainsString('Reseller tier prices are public', $request->system);
            $this->assertStringContainsString('About the API, say only what the approved knowledge says', $request->system);
            // The page holds wholesale prices, so a customer buying a top-up is never sent there.
            $this->assertStringContainsString('The Price List page is for resellers only', $request->system);
            $this->assertStringNotContainsString('prices are on the Price List', $request->system);
        }
    }

    /** Alphabetical order alone cut Mobile Legends Malaysia out of its own search. */
    public function test_a_game_sold_per_region_lists_malaysia_first(): void
    {
        foreach (['Brazil', 'Global', 'Indonesia', 'Malaysia', 'Singapore'] as $region) {
            Game::query()->create(['name' => "Mobile Legends {$region}", 'slug' => 'mobile-legends-'.strtolower($region), 'is_active' => true]);
        }

        $games = app(CsGameInfo::class)->lookup('Mobile Legends', $this->primary->id, 'https://pekangame.com')['games'];

        $this->assertSame(['Mobile Legends Malaysia', 'Mobile Legends Global', 'Mobile Legends Brazil'], array_column($games, 'name'));
    }

    public function test_a_missing_top_up_with_no_order_asks_for_its_number_at_once(): void
    {
        $fake = $this->fake([FakeChatModel::json(['action' => 'reply', 'reply' => 'Boleh bagi nombor order boss?', 'category' => 'order_status', 'entry_ids' => []])]);

        $this->draft(['uc tak cukup']);

        $this->assertStringContainsString('ask for the order number', $fake->requests[0]->system);
        $this->assertStringContainsString('never only tell them to wait', $fake->requests[0]->system);
    }

    public function test_a_reply_with_no_words_is_a_model_error(): void
    {
        $this->fake([FakeChatModel::json(['action' => 'reply', 'reply' => ' ', 'category' => 'other', 'entry_ids' => []])]);

        $this->assertSame('model_error', $this->draft(['hi'])['handover_reason']);
    }

    /** 2026-12-31 addendum, 2: "kejap ya, team check" once went out as a plain reply, and staff heard nothing. */
    public function test_a_reply_that_promises_the_team_will_act_is_a_handover(): void
    {
        $this->fake([
            FakeChatModel::json(['action' => 'reply', 'reply' => 'Kejap ya, team kami check', 'team_must_act' => true, 'category' => 'order_status', 'entry_ids' => []]),
            FakeChatModel::json(['action' => 'reply', 'reply' => 'Bonus sekali je boss', 'team_must_act' => false, 'category' => 'order_status', 'entry_ids' => []]),
        ]);

        $promise = $this->draft(['uc tak cukup']);
        $this->assertSame(['handover', 'other'], [$promise['action'], $promise['handover_reason']]);
        $this->assertSame('reply', $this->draft(['kenapa bonus takde'])['action']);
    }

    /** 2026-12-31 addendum, 3: every reply once said "15 more minutes", so the wait never ended. */
    public function test_a_delayed_order_is_told_one_fixed_deadline(): void
    {
        $answer = FakeChatModel::json(['action' => 'reply', 'reply' => 'Tengah diproses', 'team_must_act' => false, 'category' => 'order_status', 'entry_ids' => []]);
        $fake = $this->fake([$answer, $answer, $answer]);

        foreach ([18, 29] as $minutes) {
            $this->draft(['x masuk lagi'], ['payment_status' => 'paid', 'delivery_status' => 'pending', 'minutes_since_paid' => $minutes]);
        }
        $this->draft(['x masuk lagi'], ['payment_status' => 'paid', 'delivery_status' => 'pending', 'minutes_since_paid' => 18, 'expected_minutes' => 45]);

        foreach (['12 minutes', '5 minutes', '27 minutes'] as $i => $left) {
            $this->assertStringContainsString("not arrived {$left} from now", $fake->requests[$i]->messages[0]['text']);
        }
        $this->assertStringContainsString('never ask for it', $fake->requests[0]->messages[0]['text']);
    }

    /** 2026-12-31 addendum, 4: at night the customer hears when the team works, from the panel's hours. */
    public function test_the_model_knows_the_staff_hours_and_whether_they_are_online(): void
    {
        $answer = FakeChatModel::json(['action' => 'reply', 'reply' => 'Baik boss', 'team_must_act' => false, 'category' => 'order_status', 'entry_ids' => []]);
        $fake = $this->fake([$answer, $answer]);
        $facts = ['payment_status' => 'paid', 'delivery_status' => 'pending', 'minutes_since_paid' => 20];

        $this->travelTo(CarbonImmutable::parse('2026-12-31 04:00', 'Asia/Kuala_Lumpur'));
        $this->draft(['x masuk lagi'], $facts);
        $this->travelTo(CarbonImmutable::parse('2026-12-31 15:00', 'Asia/Kuala_Lumpur'));
        $this->draft(['x masuk lagi'], $facts);

        [$night, $day] = array_map(fn (ChatRequest $r) => $r->messages[0]['text'], $fake->requests);
        $this->assertStringContainsString('from 11 am to 2 am (Malaysia time), and is offline now', $night);
        $this->assertStringContainsString('from 11 am to 2 am (Malaysia time), and is online now', $day);
        $this->assertStringContainsString('the team will sort it out', $night);
        $this->assertStringNotContainsString('the team will sort it out', $day);
    }
}
