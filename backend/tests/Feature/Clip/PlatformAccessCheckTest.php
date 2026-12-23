<?php

namespace Tests\Feature\Clip;

use App\Models\Clipper;
use App\Models\ClipperPlatformAccount;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Clip\ClipPlatformAccessCheck;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery;
use Tests\Support\ClipFixtures;
use Tests\Support\FakeClipOAuth;
use Tests\TestCase;

/**
 * ADR-148 2026-12-23 addendum, Y4: every connected account's access is checked daily. A grant
 * the platform says is gone (`invalid_grant`) disconnects the account through disconnect(), the
 * one deletion path (§III.D.2.3's 7 days, §III.E.4's 30-day check, T4). Anything else changes
 * nothing. A fuse holds every deletion when too many grants look gone in one run: `invalid_grant`
 * also means "issued to another client", which a swapped client key would give every account.
 */
class PlatformAccessCheckTest extends TestCase
{
    use ClipFixtures;
    use RefreshDatabase;

    private Clipper $clipper;

    private FakeClipOAuth $oauth;

    /** @var list<string> */
    private array $alerts = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-23 04:00:00'));
        $this->oauth = FakeClipOAuth::install('youtube');
        $alerter = Mockery::mock(BackupFailureAlerter::class);
        $alerter->shouldReceive('alert')->andReturnUsing(function (string $context) {
            $this->alerts[] = $context;
        });
        $this->app->instance(BackupFailureAlerter::class, $alerter);
        $this->clipper = $this->clipper();
    }

    public function test_an_account_not_checked_for_a_day_is_refreshed_and_marked_checked(): void
    {
        $stale = $this->account('UC-1', checkedAt: now()->subHours(25));
        $fresh = $this->account('UC-2', checkedAt: now()->subHours(23));

        $this->artisan('clip:check-platform-access')->assertSuccessful();

        $this->assertSame(['refresh-UC-1'], $this->oauth->refreshed);
        $stale->refresh();
        $this->assertSame(['access-2', 'refresh-UC-1'], [$stale->access_token, $stale->refresh_token]);
        $this->assertTrue($stale->access_checked_at->eq(now()));
        $this->assertSame('access-UC-2', $fresh->refresh()->access_token);
    }

    public function test_a_grant_that_is_gone_disconnects_the_account(): void
    {
        $this->oauth->refresh = 'gone';
        $account = $this->account('UC-1');

        $this->artisan('clip:check-platform-access')->assertSuccessful();

        $account->refresh();
        $this->assertNotNull($account->disconnected_at);
        $this->assertSame([null, null, null], [$account->access_token, $account->refresh_token, $account->external_id]);
        $this->assertSame([], $this->alerts);
    }

    public function test_a_flagged_account_is_still_checked_and_cleared_or_disconnected(): void
    {
        $healed = $this->account('UC-1', flagged: true);

        $this->artisan('clip:check-platform-access')->assertSuccessful();
        $this->assertNull($healed->refresh()->reauth_required_at);

        $this->oauth->refresh = 'gone';
        $gone = $this->account('UC-2', flagged: true);
        $this->artisan('clip:check-platform-access')->assertSuccessful();
        $this->assertNotNull($gone->refresh()->disconnected_at);
    }

    public function test_another_refusal_or_an_outage_changes_nothing(): void
    {
        foreach (['refused', 'down'] as $mode) {
            $this->oauth->refresh = $mode;
            $account = $this->account("UC-{$mode}");

            $this->artisan('clip:check-platform-access')->assertSuccessful();

            $account->refresh();
            $this->assertSame([null, null, "access-UC-{$mode}"], [$account->disconnected_at, $account->reauth_required_at, $account->access_token], $mode);
            $account->forceFill(['disconnected_at' => now()])->save(); // out of the next round
        }
    }

    public function test_too_many_gone_grants_in_one_run_hold_every_deletion_and_alert_once(): void
    {
        $this->oauth->refresh = 'gone';
        $accounts = array_map(fn ($i) => $this->account("UC-{$i}", clipper: $this->clipper("C{$i}")), range(1, ClipPlatformAccessCheck::MAX_DISCONNECTS_PER_RUN + 1));

        $this->artisan('clip:check-platform-access')->assertSuccessful();
        $this->artisan('clip:check-platform-access')->assertSuccessful();

        foreach ($accounts as $account) {
            $this->assertNull($account->refresh()->disconnected_at);
        }
        $this->assertCount(1, $this->alerts);
    }

    public function test_an_account_without_a_real_provider_is_left_alone(): void
    {
        $fake = $this->connect($this->clipper, 'tiktok', 'open-1'); // no tiktok driver configured

        $this->artisan('clip:check-platform-access')->assertSuccessful();

        $this->assertNull($fake->refresh()->disconnected_at);
        $this->assertSame([], $this->oauth->refreshed);
    }

    private function account(string $channel, ?Carbon $checkedAt = null, bool $flagged = false, ?Clipper $clipper = null): ClipperPlatformAccount
    {
        $account = $this->connect($clipper ?? $this->clipper, 'youtube', $channel);
        $account->forceFill([
            'access_token' => "access-{$channel}", 'access_expires_at' => now()->addHour(), 'refresh_token' => "refresh-{$channel}",
            'scopes' => 'yt', 'access_checked_at' => $checkedAt, 'reauth_required_at' => $flagged ? now()->subDay() : null,
        ])->save();

        return $account;
    }
}
