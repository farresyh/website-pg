<?php

namespace Tests\Feature\Http\Requests;

use App\Models\AdminUser;
use App\Models\AffiliateBranding;
use App\Models\Faq;
use App\Models\Game;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-140 2026-11-22 addendum (2): text every brand renders never names the
 * primary brand, in any form, so another brand's page never names it to
 * search. Brand-scoped text and the legal pages are not held to this.
 */
class SharedBrandTextTest extends TestCase
{
    use RefreshDatabase;

    private const NAMED = ['Top up at PekanGame', 'Top up at Pekan Game', 'Email business@pekangame.com', 'See pekangame.com'];

    protected function setUp(): void
    {
        parent::setUp();
        Faq::query()->delete();
        AffiliateBranding::query()->create(['affiliate_id' => $this->primaryAffiliate()->id, 'store_name' => 'PekanGame']);
        $this->actingAsSteppedUp(AdminUser::factory()->create(['role' => 'super_admin']));
    }

    public function test_a_faq_answer_naming_the_primary_in_any_form_is_refused(): void
    {
        foreach (self::NAMED as $text) {
            $this->postJson('/api/seo/faqs', $this->faq($text))->assertUnprocessable()->assertJsonValidationErrors('answer');
        }

        $this->postJson('/api/seo/faqs', $this->faq('Top up at {store_name}'))->assertCreated();
    }

    public function test_the_central_seo_text_and_a_games_seo_cannot_name_the_primary(): void
    {
        $this->putJson('/api/seo/settings', ['meta_description_template' => 'Top up {game_name} at PekanGame'])
            ->assertUnprocessable()->assertJsonValidationErrors('meta_description_template');
        $this->putJson('/api/seo/settings', ['default_meta_title' => 'Pekan Game Top Up'])
            ->assertUnprocessable()->assertJsonValidationErrors('default_meta_title');

        $game = Game::query()->create(['name' => 'Mobile Legends', 'slug' => 'mobile-legends', 'is_active' => true]);
        $this->putJson("/api/seo/games/{$game->id}", ['seo_description' => 'Cheapest at PekanGame'])
            ->assertUnprocessable()->assertJsonValidationErrors('seo_description');
        $this->putJson("/api/seo/games/{$game->id}", ['seo_description' => 'Cheapest at {store_name}'])->assertOk();
    }

    public function test_the_platform_storefront_facts_cannot_name_the_primary(): void
    {
        $this->putJson('/api/settings/platform', [
            'maintenance_mode' => false, 'vip_spend_threshold_sen' => 500_000,
            'support_hours' => 'PekanGame team, 11am – 2am',
        ])->assertUnprocessable()->assertJsonValidationErrors('support_hours');

        $this->putJson('/api/settings/platform', [
            'maintenance_mode' => false, 'vip_spend_threshold_sen' => 500_000,
            'support_hours' => '11am – 2am daily', 'delivery_estimate' => 'Average delivery: 1–5 minutes',
        ])->assertOk()->assertJsonPath('support_hours', '11am – 2am daily');
    }

    public function test_a_shared_cs_entry_cannot_name_the_primary_but_the_primarys_own_entry_can(): void
    {
        $entry = fn (?int $affiliateId) => [
            'category' => 'partner', 'questions' => ['Nak jadi reseller?'],
            'answer' => 'Boleh, isi borang PekanGame ya.', 'affiliate_id' => $affiliateId,
        ];

        $this->postJson('/api/cs-knowledge/entries', $entry(null))->assertUnprocessable()->assertJsonValidationErrors('answer');
        $this->postJson('/api/cs-knowledge/entries', $entry($this->primaryAffiliate()->id))->assertCreated();
    }

    public function test_a_rename_of_the_primary_moves_the_rule_with_it(): void
    {
        AffiliateBranding::query()->where('affiliate_id', $this->primaryAffiliate()->id)->update(['store_name' => 'GameHub']);

        $this->postJson('/api/seo/faqs', $this->faq('Top up at Game Hub'))->assertUnprocessable();
        $this->postJson('/api/seo/faqs', $this->faq('Top up at PekanGame'))->assertCreated();
    }

    private function faq(string $answer): array
    {
        return ['question' => 'Where do I top up?', 'answer' => $answer, 'sort_order' => 1, 'is_active' => true];
    }
}
