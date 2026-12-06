<?php

namespace Tests\Feature\Clip;

use App\Models\AdminUser;
use App\Models\BudgetEnvelope;
use App\Models\Clip;
use App\Models\ClipSnapshot;
use App\Models\PlatformSettings;
use App\Services\Clip\ClipCreditService;
use App\Services\Clip\ClipperPlatformAccountService;
use App\Services\Clip\ClipReviewService;
use App\Services\Clip\ClipStatus;
use App\Services\Clip\ClipTrackingService;
use App\Services\Clip\Platform\FakeClipPlatform;
use App\Services\Clipper\ClipperPayoutService;
use App\Services\Withdrawal\WithdrawalPayoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Lottery;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ClipPayoutFixtures;
use Tests\TestCase;

/**
 * ADR-148 PR 7 (M1, M8, M9): disconnecting a platform account. Its clips stop and keep what they
 * earned; a reconnect never reverses them; only a paid clip keeps its link and counted views.
 */
class ClipPlatformDisconnectTest extends TestCase
{
    use ClipPayoutFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpClipPayouts();
    }

    protected function tearDown(): void
    {
        Lottery::determineResultNormally();
        parent::tearDown();
    }

    private function disconnect(): void
    {
        app(ClipperPlatformAccountService::class)->disconnect($this->account->refresh());
    }

    public function test_a_reconnect_after_a_disconnect_never_reverses_the_clips_it_ended(): void
    {
        $clip = $this->earningClip(6_000);
        $openId = $this->account->refresh()->external_id;

        $this->disconnect();
        $this->assertSame(ClipStatus::Final, $clip->refresh()->status);
        $this->assertNull($clip->video_id);

        // The same TikTok account comes back (same open_id, so the same row): its old clips must
        // not read as missing on the next checks.
        $again = $this->connect($this->clipper, 'tiktok', $openId);
        $this->assertSame($this->account->id, $again->id);
        foreach (['2026-11-11 05:00:00', '2026-11-11 17:00:00', '2026-11-12 05:00:00'] as $at) {
            $this->at($at);
            app(ClipTrackingService::class)->run();
        }

        $this->assertSame(6_000, app(ClipCreditService::class)->netCreditedSen($clip->id));
        $this->assertSame(ClipStatus::Final, $clip->refresh()->status);
    }

    public function test_disconnect_deletes_the_platform_data_and_keeps_only_a_paid_clips_record(): void
    {
        Storage::fake(config('filesystems.accounting_disk'));
        $envelope = BudgetEnvelope::query()->firstOrCreate(['name' => 'Marketing Budget']);
        PlatformSettings::current()->update(['clip_payout_envelope_id' => $envelope->id]);
        $admin = AdminUser::factory()->superAdmin()->create();

        $paid = $this->earningClip(6_000);
        $this->at('2026-11-30 16:10:00'); // 1 Dec MYT: the December ticket's cut-off has passed
        $ticket = app(ClipperPayoutService::class)->openMonthly($this->clipper->refresh());
        $this->at('2026-12-03 02:00:00');
        app(WithdrawalPayoutService::class)->approve($ticket, $admin);
        app(WithdrawalPayoutService::class)->recordPayout($ticket->refresh(), $admin, '2026-12-03', 'TT-1', UploadedFile::fake()->image('t.png'), null);
        $unpaid = $this->earningClip(2_000); // credited after the cut-off: not in a paid ticket

        $hmac = $this->account->refresh()->account_hmac;
        $this->disconnect();

        $account = $this->account->refresh();
        $this->assertNotNull($account->disconnected_at);
        $this->assertSame([null, null, null, null, null], [$account->external_id, $account->display_name, $account->access_token, $account->refresh_token, $account->scopes]);
        $this->assertSame($hmac, $account->account_hmac);
        $this->assertSame(0, ClipSnapshot::query()->whereIn('clip_id', [$paid->id, $unpaid->id])->count());

        $paid->refresh();
        $unpaid->refresh();
        $this->assertNull($paid->video_id);
        $this->assertNotNull($paid->video_url);
        $this->assertSame(30_000, $paid->counted_views);
        $this->assertNull($unpaid->video_url);
        $this->assertNull($unpaid->counted_views);
        // Money is untouched either way.
        $this->assertSame(2_000, app(ClipCreditService::class)->netCreditedSen($unpaid->id));
    }

    public function test_the_clipper_disconnects_only_their_own_account_over_the_api(): void
    {
        $other = $this->clipper('Budi');
        $theirs = $this->connect($other);
        $this->actingAsClipper($this->clipper);

        $this->deleteJson("/api/clipper/accounts/{$theirs->id}")->assertNotFound();
        $this->assertNull($theirs->refresh()->disconnected_at);

        $this->getJson('/api/clipper/accounts')->assertOk()->assertJsonPath('accounts.0.id', $this->account->id);
        $this->deleteJson("/api/clipper/accounts/{$this->account->id}")->assertOk();
        $this->assertNotNull($this->account->refresh()->disconnected_at);
        $this->getJson('/api/clipper/accounts')->assertOk()->assertJsonCount(0, 'accounts');
    }

    public function test_a_video_published_on_a_disconnected_account_cannot_be_submitted(): void
    {
        $id = $this->tiktokId(now()->toImmutable()->subMinutes(5));
        FakeClipPlatform::publish($this->account, $id, 'Savage #PekanGame');
        $this->disconnect();
        $this->actingAsClipper($this->clipper);

        $this->postJson('/api/clipper/clips', ['campaign_id' => $this->campaign->id, 'link' => $this->tiktokLink($id), 'declared_disclosure' => true, 'declared_hashtag' => true, 'declared_own_public' => true])
            ->assertStatus(422)->assertJsonPath('reason', 'no_connected_account');
        $this->assertSame(0, Clip::query()->count());
    }

    /**
     * Security review 2026-12-06: a review screenshot of a TikTok clip's page goes with the
     * clip's TikTok data; the review itself (who, when, decision, label seen) stays.
     */
    public function test_disconnect_deletes_the_review_screenshots_and_keeps_the_review(): void
    {
        $disk = Storage::fake(config('filesystems.accounting_disk'));
        $clip = $this->earningClip(2_000);
        app(ClipCreditService::class)->sendToReview($clip->id);
        $review = app(ClipReviewService::class)->decide($clip->refresh(), AdminUser::factory()->superAdmin()->create(), true, null, true, UploadedFile::fake()->image('label.png'));
        $path = $review->refresh()->screenshot_path;
        $disk->assertExists($path);

        $this->disconnect();

        $disk->assertMissing($path);
        $review->refresh();
        $this->assertNull($review->screenshot_path);
        $this->assertSame('approved', $review->decision);
        $this->assertTrue($review->disclosure_label_seen);
    }

    /**
     * Terms §9, Privacy §4, TikTok's grant: closing an account deletes every platform's tokens
     * and data at once (through disconnect), ends sign-in, and still pays the balance.
     */
    public function test_closing_a_clipper_deletes_platform_data_ends_sign_in_and_still_pays(): void
    {
        $clip = $this->earningClip(6_000);
        $this->clipper->login()->firstOrFail()->createToken('clipper');
        Sanctum::actingAs(AdminUser::factory()->superAdmin()->create());

        $this->postJson("/api/pekanclip/clippers/{$this->clipper->id}/close", ['reason' => 'Asked by email 2026-12-06'])
            ->assertOk()->assertJsonPath('status', 'closed');
        $this->postJson("/api/pekanclip/clippers/{$this->clipper->id}/close", ['reason' => 'Again'])->assertOk(); // idempotent

        $this->assertNotNull($this->account->refresh()->disconnected_at);
        $this->assertNull($this->account->access_token);
        $this->assertSame(0, ClipSnapshot::query()->where('clip_id', $clip->id)->count());
        $this->assertSame(0, $this->clipper->login()->firstOrFail()->tokens()->count());
        $this->assertFalse($this->clipper->refresh()->isActive());

        // A closed account is never reopened or suspended by mistake.
        $this->postJson("/api/pekanclip/clippers/{$this->clipper->id}/reactivate")->assertStatus(422)->assertJsonPath('reason', 'closed');
        $this->postJson("/api/pekanclip/clippers/{$this->clipper->id}/suspend", ['reason' => 'x x x'])->assertStatus(422)->assertJsonPath('reason', 'closed');

        // Its approved earnings are still paid in the next payout (Terms §9).
        $this->at('2026-11-30 16:10:00');
        $this->assertNull(app(ClipperPayoutService::class)->plan($this->clipper->refresh())['skip']);
        $this->assertNotNull(app(ClipperPayoutService::class)->openMonthly($this->clipper));
    }
}
