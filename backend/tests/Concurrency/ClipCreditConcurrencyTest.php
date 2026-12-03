<?php

namespace Tests\Concurrency;

use App\Jobs\SendClipReviewEmailJob;
use App\Models\AdminUser;
use App\Models\Clip;
use App\Models\PlatformSettings;
use App\Services\Clip\ClipCreditService;
use App\Services\Clip\ClipStatus;
use App\Services\Clip\ClipSubmissionService;
use App\Services\Clip\ClipTermsService;
use App\Services\Clip\Platform\FakeClipPlatform;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Lottery;
use Tests\Concerns\FreshMigratedDatabase;
use Tests\Support\ClipFixtures;
use Tests\TestCase;

/**
 * ADR-148 PR 5: clip money under real concurrency (two OS processes, two DB connections).
 * 1. Two checks crediting different clips of one campaign never spend past its budget (S10:
 *    the terms-row lock, "budget used" read after it).
 * 2. A reject racing a check on the same clip ends with the clip rejected and nothing credited
 *    (T2: terms row, then clip, then ledger account, on both paths).
 *
 * Requires: docker compose up -d (backend/docker-compose.yml)
 * Run with: php artisan test -c phpunit.concurrency.xml
 */
class ClipCreditConcurrencyTest extends TestCase
{
    use ClipFixtures;
    use FreshMigratedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['clip.drivers.tiktok' => 'fake']);
        Bus::fake([SendClipReviewEmailJob::class]);
        Lottery::alwaysLose();
    }

    protected function tearDown(): void
    {
        Lottery::determineResultNormally();
        parent::tearDown();
    }

    public function test_two_checks_on_one_campaign_never_overspend_its_budget(): void
    {
        PlatformSettings::current()->update(['clip_review_first_n' => 0, 'clip_review_sample_percent' => 0]);
        $campaign = $this->openCampaign(['budget_sen' => 1_000]);
        [$a, $b] = [$this->clipOn($campaign), $this->clipOn($campaign)];

        // Each is owed 800 sen (4,000 views at RM2 per 1,000); the budget holds 1,000.
        $outcomes = $this->race(['check', $a->id, 4_000], ['check', $b->id, 4_000]);

        $this->assertSame(['ok', 'ok'], $outcomes);
        $this->assertSame(1_000, app(ClipTermsService::class)->usedSen($campaign->clipTerms()->firstOrFail()));
        $credits = app(ClipCreditService::class);
        $this->assertEqualsCanonicalizing([800, 200], [$credits->netCreditedSen($a->id), $credits->netCreditedSen($b->id)]);
    }

    public function test_a_reject_racing_a_check_leaves_the_clip_rejected_with_nothing_credited(): void
    {
        PlatformSettings::current()->update(['clip_review_first_n' => 1, 'clip_review_sample_percent' => 0]);
        $campaign = $this->openCampaign();
        $clip = $this->clipOn($campaign);
        app(ClipCreditService::class)->applyCheck($clip->id, 2_000, true); // 400 sen already credited

        $outcomes = $this->race(['reject', $clip->id, 0], ['check', $clip->id, 9_000]);

        $this->assertSame(['ok', 'ok'], $outcomes);
        $this->assertSame(ClipStatus::Rejected, $clip->refresh()->status);
        $this->assertSame(0, app(ClipCreditService::class)->netCreditedSen($clip->id));
    }

    private function clipOn($campaign): Clip
    {
        $clipper = $this->clipper('C'.random_int(100, 999));
        $account = $this->connect($clipper);
        $id = $this->tiktokId(CarbonImmutable::now()->addMinute());
        FakeClipPlatform::publish($account, $id, '#PekanGame');
        $this->travel(2)->minutes();

        return app(ClipSubmissionService::class)->submit($clipper, $campaign, $this->tiktokLink($id), true);
    }

    /** @return list<string> */
    private function race(array $a, array $b): array
    {
        $env = [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
            'DB_DATABASE' => 'kerox', 'DB_USERNAME' => 'kerox', 'DB_PASSWORD' => 'kerox', 'QUEUE_CONNECTION' => 'database',
        ];
        $admin = AdminUser::factory()->superAdmin()->create();
        $files = [tempnam(sys_get_temp_dir(), 'clip_race_a_'), tempnam(sys_get_temp_dir(), 'clip_race_b_')];
        $processes = [];
        foreach ([$a, $b] as $i => [$action, $clipId, $views]) {
            $processes[] = Process::path(base_path())->env($env)->start([
                PHP_BINARY, 'artisan', 'app:clip-test-act', $action, (string) $clipId, (string) $views, (string) $admin->id, $files[$i],
            ]);
        }
        foreach ($processes as $process) {
            $process->wait();
        }

        return array_map(function (string $file) {
            $outcome = (string) file_get_contents($file);
            unlink($file);

            return $outcome;
        }, $files);
    }
}
