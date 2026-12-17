<?php

namespace Tests\Feature\Http\Controllers;

use App\Jobs\SubmitIndexNowJob;
use App\Models\AdminUser;
use App\Models\Affiliate;
use App\Models\AffiliateBranding;
use App\Models\AffiliateDomain;
use App\Models\AffiliateGame;
use App\Models\Game;
use App\Models\PlatformSettings;
use App\Services\Affiliate\AffiliateDomainStatus;
use App\Services\Region\Region;
use App\Services\Seo\IndexNow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * ADR-140 2026-12-17 addendum (2): the primary brand's SEO/GEO. One gate for
 * the company identity, the served list behind the proxy's real 404, and
 * IndexNow for the primary only.
 */
class Adr140SeoGeoPrimaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        config(['services.storefront.url' => 'https://pekangame.com']);
        AffiliateBranding::query()->create(['affiliate_id' => $this->primaryAffiliate()->id, 'store_name' => 'PekanGame']);
        PlatformSettings::current()->update([
            'company_legal_name' => 'LWF Group Sdn. Bhd.', 'company_reg_no' => '202601038896 (1700991-K)', 'company_address' => 'Kuala Lumpur',
        ]);
    }

    private function affiliateHost(): string
    {
        $affiliate = Affiliate::query()->create(['business_name' => 'FixFast', 'is_primary' => false, 'status' => 'active', 'markup_pct' => 0]);
        AffiliateDomain::query()->create(['affiliate_id' => $affiliate->id, 'hostname' => 'fixfastapp.com', 'status' => AffiliateDomainStatus::Active]);

        return 'fixfastapp.com';
    }

    public function test_only_the_primary_brand_names_the_company(): void
    {
        $this->getJson('/api/catalog/branding')->assertOk()->assertJsonPath('company', [
            'name' => 'LWF Group Sdn. Bhd.', 'reg_no' => '202601038896 (1700991-K)', 'address' => 'Kuala Lumpur',
        ]);
        $this->getJson('/api/catalog/branding', ['X-Storefront-Host' => $this->affiliateHost()])->assertOk()->assertJsonPath('company', null);
        PlatformSettings::current()->update(['company_legal_name' => null]);
        $this->getJson('/api/catalog/branding')->assertOk()->assertJsonPath('company', null);
    }

    public function test_storefront_status_lists_what_the_brand_serves_in_the_region(): void
    {
        $shown = Game::query()->create(['name' => 'Valorant', 'slug' => 'valorant', 'is_active' => true]);
        Game::query()->create(['name' => 'Off', 'slug' => 'off-game', 'is_active' => false]);
        $hidden = Game::query()->create(['name' => 'Hidden', 'slug' => 'hidden-game', 'is_active' => true]);
        AffiliateGame::query()->create(['affiliate_id' => $this->primaryAffiliate()->id, 'game_id' => $hidden->id, 'is_visible' => false]);

        $served = $this->getJson('/api/catalog/storefront-status')->assertOk()->assertJsonPath('ok', true)->json('served');

        $this->assertSame([$shown->slug], $served['games']);
        // The same answers the pages read: the families list and the branding capabilities.
        $this->assertSame(array_column($this->getJson('/api/catalog/player-check/families')->json('families'), 'slug'), $served['check_id']);
        $this->assertSame($this->getJson('/api/catalog/branding')->json('capabilities'), $served['capabilities']);
    }

    public function test_storefront_status_still_refuses_a_region_the_brand_does_not_sell_in(): void
    {
        $this->getJson('/api/catalog/storefront-status', ['X-Storefront-Region' => 'SG'])->assertNotFound()->assertJsonPath('code', 'unknown_storefront_region');
    }

    public function test_the_indexnow_key_is_served_on_the_primary_only_and_only_when_set(): void
    {
        $this->get('/api/catalog/seo/indexnow-key')->assertNotFound();

        config(['services.indexnow.key' => 'abc123def456']);
        $this->getJson('/api/catalog/seo/indexnow-key')->assertOk()->assertExactJson(['key' => 'abc123def456']);
        $this->get('/api/catalog/seo/indexnow-key', ['X-Storefront-Host' => $this->affiliateHost()])->assertNotFound();
    }

    public function test_indexnow_names_the_primary_pages_in_every_region_it_sells_in(): void
    {
        Bus::fake();
        IndexNow::submit(['/order/valorant']);
        Bus::assertNotDispatched(SubmitIndexNowJob::class);

        config(['services.indexnow.key' => 'abc123def456']);
        $this->primaryAffiliate()->update(['regions' => ['SG']]);
        IndexNow::submit(['/', '/order/valorant']);

        Bus::assertDispatched(SubmitIndexNowJob::class, fn (SubmitIndexNowJob $job) => $job->host === 'pekangame.com'
            && $job->keyLocation === 'https://pekangame.com/indexnow-key.txt'
            && $job->urls === ['https://pekangame.com/', 'https://pekangame.com/order/valorant', 'https://pekangame.com/sg', 'https://pekangame.com/sg/order/valorant']);
    }

    public function test_publishing_content_submits_the_game_page_and_a_resave_does_not(): void
    {
        Bus::fake([SubmitIndexNowJob::class]);
        config(['services.indexnow.key' => 'abc123def456']);
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
        $game = Game::query()->create(['name' => 'Valorant', 'slug' => 'valorant', 'is_active' => true]);
        $body = ['summary' => 'S', 'about' => 'A', 'faq' => [], 'published' => true];

        $this->putJson("/api/seo/games/{$game->id}/content/ms", $body)->assertOk();
        $this->putJson("/api/seo/games/{$game->id}/content/ms", $body)->assertOk();

        Bus::assertDispatchedTimes(SubmitIndexNowJob::class, 1);
    }

    public function test_the_indexnow_job_posts_the_protocol_body(): void
    {
        config(['services.indexnow.key' => 'abc123def456', 'services.indexnow.endpoint' => 'https://api.indexnow.org/indexnow']);
        Http::fake(['api.indexnow.org/*' => Http::response('', 202)]);

        (new SubmitIndexNowJob('pekangame.com', 'https://pekangame.com/indexnow-key.txt', ['https://pekangame.com/']))->handle();

        Http::assertSent(fn ($request) => $request->url() === 'https://api.indexnow.org/indexnow' && $request->data() === [
            'host' => 'pekangame.com', 'key' => 'abc123def456', 'keyLocation' => 'https://pekangame.com/indexnow-key.txt', 'urlList' => ['https://pekangame.com/'],
        ]);
    }

    public function test_a_new_region_is_foreign_by_derivation_and_every_region_names_its_locale(): void
    {
        $this->assertSame(array_values(array_filter(Region::cases(), fn (Region $r) => $r !== Region::MY)), Region::foreign());
        foreach (Region::cases() as $region) {
            $this->assertContains($region->locale(), ['ms', 'en']);
        }
    }
}
