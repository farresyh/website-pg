<?php

namespace Tests\Concurrency;

use App\Jobs\SendClipperEmailJob;
use App\Jobs\SendClipReviewEmailJob;
use App\Models\AdminUser;
use App\Models\BudgetEnvelope;
use App\Models\BudgetEnvelopePosting;
use App\Models\Clip;
use App\Models\Clipper;
use App\Models\PlatformSettings;
use App\Models\Withdrawal;
use App\Services\Clip\ClipCreditService;
use App\Services\Clip\ClipSubmissionService;
use App\Services\Clip\Platform\FakeClipPlatform;
use App\Services\Clipper\ClipperBankDetailsService;
use App\Services\Clipper\ClipperPayoutService;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Withdrawal\WithdrawalPayoutService;
use App\Services\Withdrawal\WithdrawalStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Lottery;
use Tests\Concerns\FreshMigratedDatabase;
use Tests\Support\ClipFixtures;
use Tests\TestCase;

/**
 * ADR-148 PR 6 (T19, S14, W7): clipper payouts under real concurrency (two OS processes, two DB
 * connections). The clipper has clips X and Y, 6,000 sen each, credited last month.
 * A reversal here is LedgerService::clawback(), the locked path every clip reversal ends in (T1).
 * 1. A reversal racing the monthly opener: whichever wins, approve pays only what is left.
 * 2. A reversal racing approve: no 422 and no deadlock; the ledger ends exact either way.
 * 3. Two openers: one ticket.
 * 4. Two completions of one ticket: one Envelope posting (one cash record per payout).
 *
 * Requires: docker compose up -d (backend/docker-compose.yml)
 * Run with: php artisan test -c phpunit.concurrency.xml
 */
class ClipperPayoutConcurrencyTest extends TestCase
{
    use ClipFixtures;
    use FreshMigratedDatabase;

    private Clipper $clipper;

    private AdminUser $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['clip.drivers.tiktok' => 'fake']);
        Bus::fake([SendClipReviewEmailJob::class, SendClipperEmailJob::class]);
        Http::fake();
        Lottery::alwaysLose();
        PlatformSettings::current()->update(['clip_review_first_n' => 0, 'clip_review_sample_percent' => 0, 'clip_review_earnings_sen' => 1_000_000, 'clip_spike_hold_sen' => 1_000_000]);
        $this->admin = AdminUser::factory()->superAdmin()->create();
    }

    protected function tearDown(): void
    {
        Lottery::determineResultNormally();
        parent::tearDown();
    }

    /** @return array{0: Clip, 1: Clip} X and Y, 6,000 sen each, credited last month (before this month's cut-off). */
    private function earnedLastMonth(): array
    {
        $campaign = $this->openCampaign(['budget_sen' => 100_000]);
        $this->clipper = $this->clipper();
        $account = $this->connect($this->clipper);
        app(ClipperBankDetailsService::class)->change($this->clipper, [
            'legal_name' => 'Aina binti Ali', 'bank_name' => 'Maybank', 'bank_account_no' => '1234567890', 'bank_account_holder' => 'AINA BINTI ALI', 'bank_country' => 'MY',
        ], $this->clipper->login()->firstOrFail());

        $clips = [];
        foreach ([1, 2] as $_) {
            $id = $this->tiktokId(CarbonImmutable::now()->addMinute());
            FakeClipPlatform::publish($account, $id, '#PekanGame');
            $this->travel(2)->minutes();
            $clip = app(ClipSubmissionService::class)->submit($this->clipper, $campaign, $this->tiktokLink($id), true);
            app(ClipCreditService::class)->applyCheck($clip->id, 30_000, true);
            $clips[] = $clip;
        }
        $this->travelBack();
        DB::table('ledger_entries')->where('owner_type', LedgerOwnerType::Clipper->value)->update(['created_at' => now()->subMonthNoOverflow()]);

        return $clips;
    }

    private function balance(): int
    {
        return app(LedgerService::class)->balance(LedgerOwnerType::Clipper, $this->clipper->id);
    }

    public function test_a_reversal_racing_the_opener_never_pays_more_than_is_left(): void
    {
        $this->earnedLastMonth();

        $this->assertSame(['ok', 'ok'], $this->race(['clawback', $this->clipper->id, 6_000], ['open', $this->clipper->id]));

        // Either the ticket opened at 12,000 before the reversal, or at 6,000 after it; approve
        // re-plans, so it pays 6,000 either way.
        $ticket = Withdrawal::query()->sole();
        $approved = app(WithdrawalPayoutService::class)->approve($ticket, $this->admin);
        $this->assertSame([WithdrawalStatus::Approved, 6_000, 0], [$approved->status, $approved->amount, $this->balance()]);
    }

    public function test_a_reversal_racing_approve_ends_exact_without_a_refusal(): void
    {
        $this->earnedLastMonth();
        $ticket = app(ClipperPayoutService::class)->openMonthly($this->clipper);
        $this->assertSame(12_000, $ticket->amount);

        $this->assertSame(['ok', 'ok'], $this->race(['clawback', $this->clipper->id, 6_000], ['approve', $ticket->id]));

        // Approve first: 12,000 paid, then the reversal leaves −6,000 (decision 37's clawback).
        // Reversal first: approve shrinks the ticket to 6,000 and the balance ends at 0.
        $ticket->refresh();
        $this->assertSame(WithdrawalStatus::Approved, $ticket->status);
        $this->assertContains($ticket->amount, [6_000, 12_000]);
        $this->assertSame(6_000 - $ticket->amount, $this->balance());
    }

    public function test_two_openers_open_one_ticket(): void
    {
        $this->earnedLastMonth();

        $this->race(['open', $this->clipper->id], ['open', $this->clipper->id]);

        $this->assertSame(12_000, (int) Withdrawal::query()->sole()->amount);
    }

    public function test_two_completions_of_one_ticket_write_one_posting(): void
    {
        $this->earnedLastMonth();
        PlatformSettings::current()->update(['clip_payout_envelope_id' => BudgetEnvelope::query()->firstOrCreate(['name' => 'Marketing Budget'])->id]);
        $ticket = app(ClipperPayoutService::class)->openMonthly($this->clipper);
        app(WithdrawalPayoutService::class)->approve($ticket, $this->admin);

        $outcomes = $this->raceCommand(['app:withdrawal-test-complete', (string) $ticket->id], ['app:withdrawal-test-complete', (string) $ticket->id]);

        $this->assertEqualsCanonicalizing(['success', 'failed'], array_map(fn ($o) => explode(':', $o)[0], $outcomes));
        $this->assertSame(12_000, BudgetEnvelopePosting::query()->where('withdrawal_id', $ticket->id)->sole()->amount_sen);
    }

    /** @return list<string> */
    private function race(array $a, array $b): array
    {
        $cmd = fn (array $x) => ['app:clip-test-act', $x[0], (string) $x[1], (string) ($x[2] ?? 0), (string) $this->admin->id];

        return $this->raceCommand($cmd($a), $cmd($b));
    }

    /** @return list<string> each process's result file */
    private function raceCommand(array $a, array $b): array
    {
        $env = [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
            'DB_DATABASE' => 'kerox', 'DB_USERNAME' => 'kerox', 'DB_PASSWORD' => 'kerox', 'QUEUE_CONNECTION' => 'database',
        ];
        $files = [tempnam(sys_get_temp_dir(), 'clip_pay_a_'), tempnam(sys_get_temp_dir(), 'clip_pay_b_')];
        $processes = [];
        foreach ([$a, $b] as $i => $args) {
            $processes[] = Process::path(base_path())->env($env)->start([PHP_BINARY, 'artisan', ...$args, $files[$i]]);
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
