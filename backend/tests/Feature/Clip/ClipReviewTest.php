<?php

namespace Tests\Feature\Clip;

use App\Jobs\SendClipReviewEmailJob;
use App\Models\AdminUser;
use App\Models\Clip;
use App\Models\ClipReview;
use App\Services\Clip\ClipStatus;
use App\Services\Clip\Platform\FakeClipPlatform;
use App\Services\Dashboard\DashboardService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Lottery;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ClipFixtures;
use Tests\TestCase;

/**
 * ADR-148 PR 4: the admin review queue (decisions 11, 12, 30, 42). Approve needs the
 * disclosure label seen; reject needs a reason and ends the clip for good.
 */
class ClipReviewTest extends TestCase
{
    use ClipFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 04:00:00');
        config(['clip.drivers.tiktok' => 'fake', 'services.resend.api_key' => 'sk_test', 'services.clippers.url' => 'https://clippers.example.test']);
        Storage::fake(config('filesystems.accounting_disk'));
        Lottery::alwaysLose();
    }

    protected function tearDown(): void
    {
        Lottery::determineResultNormally();
        parent::tearDown();
    }

    /** A first clip, so it is in the queue. */
    private function queuedClip(string $language = 'en'): Clip
    {
        $campaign = $this->openCampaign();
        $clipper = $this->clipper('Aina', $language);
        $account = $this->connect($clipper);
        $id = $this->tiktokId(CarbonImmutable::parse('2026-12-02 05:00:00'));
        FakeClipPlatform::publish($account, $id, '#PekanGame');
        Carbon::setTestNow('2026-12-02 06:00:00');
        $this->actingAsClipper($clipper);
        $this->postJson('/api/clipper/clips', ['campaign_id' => $campaign->id, 'link' => $this->tiktokLink($id), 'declared_disclosure' => true, 'declared_hashtag' => true, 'declared_own_public' => true])->assertCreated();

        return Clip::query()->latest('id')->firstOrFail();
    }

    private function actingAsAdmin(): AdminUser
    {
        $admin = AdminUser::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($admin);

        return $admin;
    }

    /** The Dashboard's count and the queue are one figure: it appears with the clip and goes with the decision. */
    public function test_the_dashboard_counts_the_clips_awaiting_review(): void
    {
        $waiting = fn () => collect(app(DashboardService::class)->health()['attention']['items'])->firstWhere('key', 'clips_to_review');
        $this->assertNull($waiting());

        $clip = $this->queuedClip();
        $this->actingAsAdmin();
        $this->assertSame(['key' => 'clips_to_review', 'level' => 'amber', 'count' => 1, 'subject' => null], $waiting());
        $this->getJson('/api/clips/review-queue')->assertJsonPath('meta.total', 1);

        Bus::fake([SendClipReviewEmailJob::class]);
        $this->postJson("/api/clips/{$clip->id}/review", ['decision' => 'approve', 'disclosure_label_seen' => true])->assertOk();
        $this->assertNull($waiting());
    }

    public function test_the_queue_lists_clips_awaiting_review_with_what_the_admin_needs(): void
    {
        $clip = $this->queuedClip();
        $this->actingAsAdmin();

        $this->getJson('/api/clips/review-queue')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.clip_id', $clip->id)
            ->assertJsonPath('data.0.reasons', ['first_clips'])
            ->assertJsonPath('data.0.campaign.hashtags', ['#PekanGame'])
            ->assertJsonPath('data.0.account', 'Aina tiktok')
            ->assertJsonPath('data.0.video_url', $clip->video_url);
    }

    public function test_approve_needs_the_label_seen_then_clears_the_review_and_emails(): void
    {
        Bus::fake([SendClipReviewEmailJob::class]);
        $clip = $this->queuedClip();
        $admin = $this->actingAsAdmin();

        $this->postJson("/api/clips/{$clip->id}/review", ['decision' => 'approve', 'disclosure_label_seen' => false])
            ->assertStatus(422)->assertJsonPath('reason', 'label_not_seen');

        $this->postJson("/api/clips/{$clip->id}/review", [
            'decision' => 'approve',
            'disclosure_label_seen' => true,
            'screenshot' => UploadedFile::fake()->image('label.png'),
        ])->assertOk()->assertJsonPath('decision', 'approved');

        $clip->refresh();
        $review = ClipReview::query()->sole();
        $this->assertNull($clip->open_review_id);
        $this->assertSame(ClipStatus::Tracking, $clip->status);
        $this->assertSame($admin->id, $review->decided_by);
        $this->assertTrue($review->disclosure_label_seen);
        Storage::disk(config('filesystems.accounting_disk'))->assertExists($review->screenshot_path);
        $this->get("/api/clip-reviews/{$review->id}/screenshot")->assertOk();
        Bus::assertDispatched(SendClipReviewEmailJob::class, fn ($job) => $job->reviewId === $review->id);

        $this->getJson('/api/clips/review-queue')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/clips/{$clip->id}/review", ['decision' => 'approve', 'disclosure_label_seen' => true])
            ->assertStatus(422)->assertJsonPath('reason', 'no_open_review');
    }

    public function test_reject_needs_a_reason_ends_the_clip_and_the_clipper_sees_why(): void
    {
        Bus::fake([SendClipReviewEmailJob::class]);
        $clip = $this->queuedClip();
        $this->actingAsAdmin();

        $this->postJson("/api/clips/{$clip->id}/review", ['decision' => 'reject', 'disclosure_label_seen' => false])
            ->assertStatus(422)->assertJsonValidationErrors('reject_reason');
        $this->postJson("/api/clips/{$clip->id}/review", ['decision' => 'reject', 'reject_reason' => 'Disclosure label is off', 'disclosure_label_seen' => false])
            ->assertOk()->assertJsonPath('decision', 'rejected');

        $clip->refresh();
        $this->assertSame(ClipStatus::Rejected, $clip->status);
        $this->assertNotNull($clip->rejected_at);

        $this->actingAsClipper($clip->clipper);
        $this->getJson('/api/clipper/clips')->assertOk()
            ->assertJsonPath('data.0.status', 'rejected')
            ->assertJsonPath('data.0.status_reason', 'Disclosure label is off')
            ->assertJsonPath('data.0.counting_day', null);
    }

    public function test_the_email_goes_out_in_the_clippers_language_with_the_reason(): void
    {
        Http::fake(['*' => Http::response(['success' => true])]);
        $clip = $this->queuedClip('ms');
        $this->actingAsAdmin();

        $this->postJson("/api/clips/{$clip->id}/review", ['decision' => 'reject', 'reject_reason' => 'Label tiada', 'disclosure_label_seen' => false])->assertOk();

        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'api.resend.com')
            && $r['subject'] === 'Klip anda tidak diluluskan'
            && str_contains($r['html'], 'Sebab: Label tiada')
            && str_contains($r['html'], 'https://clippers.example.test/clips'));
    }

    /** Y26: a missing label is asked for once, before anyone rejects; the clip stays in review and keeps its money. */
    public function test_an_admin_asks_the_clipper_to_fix_the_label_once(): void
    {
        Http::fake(['*' => Http::response(['success' => true])]);
        $clip = $this->queuedClip('ms');
        $this->postJson("/api/clips/{$clip->id}/ask-label")->assertUnauthorized();

        $this->actingAsAdmin();
        $this->getJson('/api/clips/review-queue')->assertJsonPath('data.0.label_asked_at', null);
        $this->postJson("/api/clips/{$clip->id}/ask-label")->assertOk();

        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'api.resend.com')
            && $r['subject'] === 'Sila hidupkan label pada klip anda'
            && str_contains($r['html'], 'Disclose commercial content')
            && str_contains($r['html'], 'https://clippers.example.test/clips'));
        $clip->refresh();
        $this->assertSame(ClipStatus::Tracking, $clip->status);
        $this->assertNull($clip->openReview->decided_at);
        $this->assertNotNull($this->getJson('/api/clips/review-queue')->json('data.0.label_asked_at'));

        $this->postJson("/api/clips/{$clip->id}/ask-label")->assertStatus(422)->assertJsonPath('reason', 'label_already_asked');
        Http::assertSentCount(1);

        // First clips alone would say "first_clips"; the thing to fix wins (Y24).
        $this->actingAsClipper($clip->clipper);
        $this->getJson('/api/clipper/clips')->assertJsonPath('data.0.status', 'in_review')->assertJsonPath('data.0.review_note', 'disclosure');

        $this->actingAsAdmin();
        $this->postJson("/api/clips/{$clip->id}/review", ['decision' => 'approve', 'disclosure_label_seen' => true])->assertOk();
        $this->postJson("/api/clips/{$clip->id}/ask-label")->assertStatus(422)->assertJsonPath('reason', 'no_open_review');
    }

    public function test_the_review_numbers_are_panel_settings_for_a_super_admin(): void
    {
        Sanctum::actingAs(AdminUser::factory()->superAdmin()->create());

        $this->patchJson('/api/pekanclip/settings', ['clip_review_first_n' => 5, 'clip_review_sample_percent' => 25])
            ->assertOk()->assertJsonPath('clip_review_first_n', 5)->assertJsonPath('clip_review_sample_percent', 25);
        $this->patchJson('/api/pekanclip/settings', ['clip_review_sample_percent' => 101])->assertStatus(422);

        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));
        $this->patchJson('/api/pekanclip/settings', ['clip_review_first_n' => 0])->assertForbidden();
    }

    public function test_only_admins_reach_the_queue(): void
    {
        $clip = $this->queuedClip();

        $this->getJson('/api/clips/review-queue')->assertUnauthorized();
        $this->postJson("/api/clips/{$clip->id}/review", ['decision' => 'approve', 'disclosure_label_seen' => true])->assertUnauthorized();
    }
}
