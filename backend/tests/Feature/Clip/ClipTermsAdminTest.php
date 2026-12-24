<?php

namespace Tests\Feature\Clip;

use App\Models\AdminUser;
use App\Models\Campaign;
use App\Models\CampaignClipKolOk;
use App\Models\CampaignClipTerms;
use App\Models\PlatformSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PromoCodeFixtures;
use Tests\TestCase;

/**
 * ADR-148 PR 3: a campaign's clip terms in the admin (decisions 5, 24, 25, 27; S22; B5; F7).
 * Super admin only, like the rest of the Campaigns page.
 */
class ClipTermsAdminTest extends TestCase
{
    use PromoCodeFixtures;
    use RefreshDatabase;

    private Campaign $campaign;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 04:00:00');
        Storage::fake(config('filesystems.accounting_disk'));
        Sanctum::actingAs(AdminUser::factory()->superAdmin()->create());
        $this->campaign = Campaign::query()->create(['affiliate_id' => $this->primaryAffiliate()->id, 'name' => 'KOL 1']);
    }

    /** @return array<string, mixed> */
    private function terms(array $overrides = []): array
    {
        return [
            'title' => 'Best plays of the week',
            'kol_name' => 'KOL 1',
            'cover_image_url' => null,
            'brief' => 'Cut the best moments.',
            'must_include' => null,
            'source_links' => ['https://youtu.be/abc'],
            'hashtags' => ['#PekanGame'],
            'platforms' => ['tiktok', 'youtube'],
            'budget_sen' => 20_000,
            'rate_per_1k_sen' => 200,
            'min_views' => 5_000,
            'max_per_clip_sen' => 10_000,
            'is_open' => false,
            ...$overrides,
        ];
    }

    private function url(string $suffix = ''): string
    {
        return "/api/campaigns/{$this->campaign->id}/clip-terms{$suffix}";
    }

    private function uploadOk(): void
    {
        $this->post($this->url('/kol-oks'), ['file' => UploadedFile::fake()->image('ok.png'), 'ok_on' => '2026-12-01'])
            ->assertCreated();
    }

    public function test_a_campaign_without_terms_shows_the_defaults(): void
    {
        $this->getJson($this->url())
            ->assertOk()
            ->assertJsonPath('terms', null)
            ->assertJsonPath('defaults.budget_sen', 100_000)
            ->assertJsonPath('defaults.rate_per_1k_sen', 100)
            ->assertJsonPath('defaults.min_views', 5_000)
            ->assertJsonPath('defaults.max_per_clip_sen', 10_000)
            ->assertJsonPath('defaults.hashtags', ['#PekanGame'])
            ->assertJsonPath('accepting_clips', false);
    }

    public function test_a_new_campaign_starts_with_only_the_platforms_that_take_clips(): void
    {
        config(['clip.drivers' => ['tiktok' => 'fake', 'youtube' => null]]);
        $this->getJson($this->url())->assertJsonPath('defaults.platforms', ['tiktok']);

        config(['clip.drivers' => ['tiktok' => 'fake', 'youtube' => 'fake']]);
        $this->getJson($this->url())->assertJsonPath('defaults.platforms', ['tiktok']); // Y10: the switch is off
        PlatformSettings::current()->update(['clip_youtube_open' => true]);
        $this->getJson($this->url())->assertJsonPath('defaults.platforms', ['tiktok', 'youtube']);
    }

    public function test_terms_are_created_then_updated_and_record_who(): void
    {
        $this->putJson($this->url(), $this->terms())->assertOk()->assertJsonPath('terms.budget_sen', 20_000);
        $this->putJson($this->url(), $this->terms(['budget_sen' => 50_000]))->assertOk();

        $this->assertSame(1, CampaignClipTerms::query()->count());
        $row = CampaignClipTerms::query()->firstOrFail();
        $this->assertSame(50_000, $row->budget_sen);
        $this->assertNotNull($row->created_by);
        $this->assertNotNull($row->updated_by);
    }

    public function test_the_rate_is_held_to_rm1_to_rm5(): void
    {
        $this->putJson($this->url(), $this->terms(['rate_per_1k_sen' => 99]))->assertJsonValidationErrors('rate_per_1k_sen');
        $this->putJson($this->url(), $this->terms(['rate_per_1k_sen' => 501]))->assertJsonValidationErrors('rate_per_1k_sen');
        $this->putJson($this->url(), $this->terms(['rate_per_1k_sen' => 100]))->assertOk();
        $this->putJson($this->url(), $this->terms(['rate_per_1k_sen' => 500]))->assertOk();
    }

    public function test_the_cap_is_never_below_what_the_minimum_views_are_worth(): void
    {
        // 5,000 views at RM2 are worth RM10.
        $this->putJson($this->url(), $this->terms(['max_per_clip_sen' => 999]))->assertJsonValidationErrors('max_per_clip_sen');
        $this->putJson($this->url(), $this->terms(['max_per_clip_sen' => 1_000]))->assertOk()->assertJsonPath('terms.max_per_clip_sen', 1_000);
        $this->putJson($this->url(), $this->terms(['min_views' => 0, 'max_per_clip_sen' => 0]))->assertOk()->assertJsonPath('terms.min_views', 0);
    }

    public function test_fields_are_validated(): void
    {
        $this->putJson($this->url(), $this->terms([
            'hashtags' => ['PekanGame'],
            'platforms' => ['instagram'],
            'source_links' => ['not a url'],
            'cover_image_url' => 'javascript:alert(1)',
        ]))->assertJsonValidationErrors(['hashtags.0', 'platforms.0', 'source_links.0', 'cover_image_url']);

        $this->putJson($this->url(), $this->terms(['platforms' => []]))->assertJsonValidationErrors('platforms');
        $this->putJson($this->url(), $this->terms(['platforms' => ['tiktok', 'tiktok']]))->assertJsonValidationErrors('platforms.0');
        $this->putJson($this->url(), $this->terms(['hashtags' => ['#KempenRaya2026', '#MLBB']]))->assertOk();
        // G5: one to three tags, each once.
        $this->putJson($this->url(), $this->terms(['hashtags' => []]))->assertJsonValidationErrors('hashtags');
        $this->putJson($this->url(), $this->terms(['hashtags' => ['#a', '#b', '#c', '#d']]))->assertJsonValidationErrors('hashtags');
        $this->putJson($this->url(), $this->terms(['hashtags' => ['#MLBB', '#mlbb']]))->assertJsonValidationErrors('hashtags.1');
    }

    public function test_opening_needs_the_kol_ok_file(): void
    {
        $this->putJson($this->url(), $this->terms(['is_open' => true]))->assertJsonValidationErrors('is_open');
        $this->assertSame(0, CampaignClipTerms::query()->count());

        $this->uploadOk();
        $this->putJson($this->url(), $this->terms(['is_open' => true]))
            ->assertOk()
            ->assertJsonPath('terms.is_open', true)
            ->assertJsonPath('accepting_clips', true);
    }

    public function test_opening_needs_a_budget_and_a_running_campaign(): void
    {
        $this->uploadOk();
        $this->putJson($this->url(), $this->terms(['is_open' => true, 'budget_sen' => 0]))->assertJsonValidationErrors('is_open');

        $this->campaign->forceFill(['ended_at' => now()->subMinute()])->save();
        $this->putJson($this->url(), $this->terms(['is_open' => true]))->assertJsonValidationErrors('is_open');
    }

    public function test_an_ended_campaign_stops_accepting_clips_without_touching_the_flag(): void
    {
        $this->uploadOk();
        $this->putJson($this->url(), $this->terms(['is_open' => true]))->assertOk();

        // B5: read live from the campaign, never copied; an admin can un-end it.
        $this->campaign->forceFill(['ended_at' => now()->subMinute()])->save();
        $this->getJson($this->url())->assertJsonPath('terms.is_open', true)->assertJsonPath('accepting_clips', false);

        $this->campaign->forceFill(['ended_at' => null])->save();
        $this->getJson($this->url())->assertJsonPath('accepting_clips', true);
    }

    public function test_closing_is_always_allowed(): void
    {
        $this->uploadOk();
        $this->putJson($this->url(), $this->terms(['is_open' => true]))->assertOk();
        $this->campaign->forceFill(['ended_at' => now()->subMinute()])->save();

        $this->putJson($this->url(), $this->terms(['is_open' => false]))->assertOk()->assertJsonPath('terms.is_open', false);
    }

    public function test_a_replaced_kol_ok_keeps_the_old_file(): void
    {
        $this->uploadOk();
        $this->post($this->url('/kol-oks'), ['file' => UploadedFile::fake()->create('ok.pdf', 10, 'application/pdf'), 'ok_on' => '2026-12-02'])->assertCreated();

        $oks = CampaignClipKolOk::query()->orderBy('id')->get();
        $this->assertCount(2, $oks);
        $oks->each(fn (CampaignClipKolOk $ok) => Storage::disk(config('filesystems.accounting_disk'))->assertExists($ok->path));

        $this->getJson($this->url())
            ->assertJsonCount(2, 'kol_oks')
            ->assertJsonPath('kol_oks.0.id', $oks[1]->id)
            ->assertJsonPath('kol_oks.0.ok_on', '2026-12-02');

        $this->get($this->url("/kol-oks/{$oks[0]->id}"))->assertOk();
    }

    public function test_a_kol_ok_is_an_image_or_pdf_dated_no_later_than_today(): void
    {
        $this->post($this->url('/kol-oks'), ['file' => UploadedFile::fake()->create('ok.exe', 10), 'ok_on' => '2026-12-01'], ['Accept' => 'application/json'])
            ->assertJsonValidationErrors('file');
        $this->post($this->url('/kol-oks'), ['file' => UploadedFile::fake()->image('ok.png'), 'ok_on' => '2026-12-03'], ['Accept' => 'application/json'])
            ->assertJsonValidationErrors('ok_on');
    }

    public function test_a_kol_ok_of_another_campaign_is_not_found(): void
    {
        $this->uploadOk();
        $other = Campaign::query()->create(['affiliate_id' => $this->primaryAffiliate()->id, 'name' => 'KOL 2']);
        $ok = CampaignClipKolOk::query()->firstOrFail();

        $this->get("/api/campaigns/{$other->id}/clip-terms/kol-oks/{$ok->id}")->assertNotFound();
    }

    public function test_only_a_super_admin_manages_clip_terms(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));

        $this->getJson($this->url())->assertForbidden();
        $this->putJson($this->url(), $this->terms())->assertForbidden();
    }
}
