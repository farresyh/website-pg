<?php

namespace Tests\Feature\Services\Accounting;

use App\Jobs\RunAccountingTaskJob;
use App\Mcp\Tools\AccountingMonth;
use App\Models\AccountingPeriodClose;
use App\Models\AccountingTask;
use App\Models\AdminUser;
use App\Models\BudgetEnvelope;
use App\Models\BudgetEnvelopePosting;
use App\Models\CampaignMonthStatement;
use App\Models\CashAccount;
use App\Models\MonthEndPack;
use App\Models\Order;
use App\Services\Accounting\AccountingTaskService;
use App\Services\Accounting\MonthCloseService;
use App\Services\Campaign\CampaignFeeSchedule;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Mcp\Request;
use Laravel\Sanctum\Sanctum;
use Mockery;
use ReflectionMethod;
use RuntimeException;
use Tests\Concerns\ProvesBankStatements;
use Tests\TestCase;

/** ADR-083 2026-12-29 addendum, decisions 15 and 16: work too long for a web request, and a close of exactly what was shown. */
class AccountingTaskTest extends TestCase
{
    use ProvesBankStatements;
    use RefreshDatabase;

    private AdminUser $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->proveBankStatements(2026, 9);
        Storage::fake(config('filesystems.accounting_disk'));
        Carbon::setTestNow('2026-10-05 10:00:00');
        config(['accounting.request_limits' => ['orders' => 0, 'export_rows' => 0, 'statement_lines' => 0]]);
        Sanctum::actingAs($this->admin = AdminUser::factory()->superAdmin()->create());
        $this->order(1200);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function order(int $sen): Order
    {
        return Order::factory()->delivered()->create(['selling_price' => $sen, 'cost_price' => 0, 'paid_at' => '2026-09-10 02:00:00', 'delivered_at' => '2026-09-10 02:00:00']);
    }

    /** @return array<string, mixed> */
    private function payload(int $sen = 1200): array
    {
        return [
            'year' => 2026, 'month' => 9,
            'lines' => [['budget_envelope_id' => BudgetEnvelope::query()->where('name', 'Capital Rolling')->value('id'), 'amount_sen' => $sen]],
            'cash_balances' => [['cash_account_id' => CashAccount::query()->value('id'), 'balance_sen' => 0]],
            'gap_note' => 'CHIP payout lands in October',
            'figures_key' => app(MonthCloseService::class)->preview(2026, 9)['figures_key'],
        ];
    }

    private function work(AccountingTask $task): AccountingTask
    {
        app(AccountingTaskService::class)->run($task->id);

        return $task->refresh();
    }

    private function queuedClose(): AccountingTask
    {
        Queue::fake([RunAccountingTaskJob::class]);

        return AccountingTask::query()->findOrFail($this->postJson('/api/accounting/month-close', $this->payload())->assertAccepted()->json('task.id'));
    }

    private function assertNothingClosed(): void
    {
        $this->assertSame([0, 0, 0], [AccountingPeriodClose::query()->count(), BudgetEnvelopePosting::query()->count(), MonthEndPack::query()->count()]);
    }

    public function test_the_preview_and_the_close_give_the_same_answer_in_the_background(): void
    {
        $direct = json_decode((string) json_encode(app(AccountingTaskService::class)->preview(2026, 9)), true);

        $task = $this->getJson('/api/accounting/month-close?year=2026&month=9')->assertAccepted()->json('task');
        $this->assertSame('ready', $task['status']);
        $this->assertEquals($direct, $task['result']);
        // A look at the figures closes nothing.
        $this->assertNothingClosed();

        $wrong = $this->postJson('/api/accounting/month-close', $this->payload(1000))->assertAccepted()->json('task');
        $this->assertSame('failed', $wrong['status']);
        $this->assertStringContainsString('must total exactly RM12.00', $wrong['error']);
        $this->assertNothingClosed();
        $this->assertSame($wrong['error'], $this->getJson('/api/accounting/month-close?year=2026&month=9')->json('task.result.last_close_error'));

        $done = $this->postJson('/api/accounting/month-close', $this->payload())->assertAccepted()->json('task');
        $this->assertSame('ready', $done['status']);
        $close = AccountingPeriodClose::query()->sole();
        $this->assertSame([$close->id, 1200, $this->admin->id], [$done['result']['close']['id'], $close->allocated_sen, $close->closed_by]);
        $this->assertNull($this->getJson('/api/accounting/month-close?year=2026&month=9')->json('task.result.last_close_error'));
    }

    public function test_a_change_while_the_close_waits_stops_it(): void
    {
        $task = $this->queuedClose();
        // The total to share out stays RM12.00, so only the comparison with what was shown can tell.
        Order::factory()->create(['selling_price' => 900, 'cost_price' => 0, 'payment_status' => 'paid', 'paid_at' => '2026-09-20 02:00:00']);

        $this->assertStringContainsString('figures changed', (string) $this->work($task)->error);
        $this->assertNothingClosed();
    }

    public function test_the_same_applies_to_a_close_inside_the_request(): void
    {
        config(['accounting.request_limits.orders' => 1000]);
        $payload = $this->payload();
        Order::factory()->create(['selling_price' => 900, 'cost_price' => 0, 'payment_status' => 'paid', 'paid_at' => '2026-09-20 02:00:00']);

        $this->postJson('/api/accounting/month-close', $payload)->assertUnprocessable()->assertJsonValidationErrors('period');
        $this->postJson('/api/accounting/month-close', [...$payload, 'figures_key' => null])->assertUnprocessable()->assertJsonValidationErrors('figures_key');
        $this->assertNothingClosed();
        $this->postJson('/api/accounting/month-close', $this->payload())->assertCreated();
    }

    public function test_orders_after_the_month_do_not_stop_its_close(): void
    {
        $task = $this->queuedClose();
        Order::factory()->delivered()->create(['selling_price' => 700, 'cost_price' => 0, 'paid_at' => '2026-10-05 02:00:00', 'delivered_at' => '2026-10-05 02:00:00']);

        $this->assertSame('ready', $this->work($task)->status, (string) $task->error);
    }

    public function test_asking_twice_makes_one_close(): void
    {
        $task = $this->queuedClose();

        // A double click shares it; other figures are refused, and the page shows the close under way.
        $this->assertSame($task->id, $this->postJson('/api/accounting/month-close', $task->params)->assertAccepted()->json('task.id'));
        $this->postJson('/api/accounting/month-close', [...$task->params, 'gap_note' => 'other'])->assertUnprocessable()->assertJsonValidationErrors('period');
        $this->getJson('/api/accounting/month-close?year=2026&month=9')->assertAccepted()->assertJsonPath('task.id', $task->id)->assertJsonPath('task.kind', 'close');
        Queue::assertPushed(RunAccountingTaskJob::class, 1);

        // The queue hands the job out again after it finished.
        $this->work($task);
        $this->work($task);
        (new RunAccountingTaskJob($task->id))->failed(new RuntimeException('attempted too many times'));
        $this->assertSame(['ready', 1, 1], [$task->refresh()->status, AccountingPeriodClose::query()->count(), BudgetEnvelopePosting::query()->count()]);
    }

    public function test_a_dead_worker_is_told_and_the_close_can_be_asked_for_again(): void
    {
        $task = $this->queuedClose();
        $task->update(['status' => 'running', 'started_at' => now()]);
        $this->assertSame('running', $this->getJson("/api/accounting/tasks/{$task->id}")->json('task.status'));

        Carbon::setTestNow(now()->addMinutes(7));
        $this->getJson("/api/accounting/tasks/{$task->id}")->assertOk()->assertJsonPath('task.status', 'failed')
            ->assertJsonPath('task.error', 'The server stopped before this finished. Nothing was saved. Try again.');

        $again = $this->postJson('/api/accounting/month-close', $task->params)->assertAccepted()->json('task.id');
        $this->assertNotSame($task->id, $again);
        $this->assertSame('ready', $this->work(AccountingTask::query()->findOrFail($again))->status);
        $this->assertSame(1, AccountingPeriodClose::query()->count());
    }

    public function test_running_out_of_time_says_so(): void
    {
        $task = $this->queuedClose();
        $task->update(['status' => 'running', 'started_at' => now()]);

        (new RunAccountingTaskJob($task->id))->failed(new TimeoutExceededException);

        $this->assertStringContainsString('took longer than the server allows, and nothing was saved', (string) $task->refresh()->error);
        $this->assertNull($task->active_key);
    }

    public function test_a_close_never_runs_long_after_it_was_asked_for(): void
    {
        $task = $this->queuedClose();
        Carbon::setTestNow(now()->addMinutes(16));

        $this->assertStringContainsString('did not start this within 15 minutes', (string) $this->work($task)->error);
        $this->assertNothingClosed();
    }

    public function test_a_close_given_up_on_cannot_commit(): void
    {
        $task = $this->queuedClose();
        AccountingPeriodClose::created(fn () => app(AccountingTaskService::class)->stopped($task->id));

        $this->work($task);

        // One database here, so the give-up rolls back with the close and the task reports the failure itself.
        $this->assertSame('failed', $task->refresh()->status);
        $this->assertNothingClosed();
    }

    public function test_a_queue_that_does_not_answer_leaves_no_task_waiting(): void
    {
        config(['queue.default' => 'missing']);

        $this->getJson('/api/accounting/month-close?year=2026&month=9')->assertServerError();
        $this->assertSame(['failed', null], array_values(AccountingTask::query()->sole()->only('status', 'active_key')));
    }

    public function test_a_long_export_is_a_private_file_kept_for_a_day(): void
    {
        $disk = Storage::disk(config('filesystems.accounting_disk'));
        $task = $this->getJson('/api/accounting/transactions/export?from=2026-09-01&to=2026-09-30')->assertAccepted()->json('task');
        config(['accounting.request_limits.export_rows' => 1000]);
        $direct = $this->get('/api/accounting/transactions/export?from=2026-09-01&to=2026-09-30')->assertOk()->streamedContent();

        $this->assertStringContainsString('12.00', $direct);
        $file = $this->get("/api/accounting/tasks/{$task['id']}/file")->assertOk()->assertDownload('transaction-register.csv');
        $this->assertSame($direct, $file->streamedContent());

        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));
        $this->getJson("/api/accounting/tasks/{$task['id']}")->assertForbidden();
        $this->getJson("/api/accounting/tasks/{$task['id']}/file")->assertForbidden();

        $this->artisan('app:prune-accounting-tasks');
        $this->assertCount(1, $disk->allFiles('accounting/tasks'));
        Carbon::setTestNow(now()->addHours(25));
        $this->artisan('app:prune-accounting-tasks');
        $this->assertSame([[], 0], [$disk->allFiles('accounting/tasks'), AccountingTask::query()->count()]);
    }

    public function test_a_failed_export_leaves_no_file(): void
    {
        // The bucket takes half the file, then fails.
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('put')->once()->andThrow(new RuntimeException('disk full'));
        $disk->shouldReceive('delete')->once()->with(Mockery::pattern('#^accounting/tasks/\\d+-\\w{40}$#'))->andReturnTrue();
        Storage::set(config('filesystems.accounting_disk'), $disk);

        $task = $this->getJson('/api/accounting/transactions/export')->assertAccepted()->json('task');

        $this->assertSame('failed', $task['status']);
        $this->assertStringNotContainsString('disk full', $task['error']);
        $this->getJson("/api/accounting/tasks/{$task['id']}/file")->assertNotFound();
    }

    public function test_the_file_of_a_killed_worker_is_removed(): void
    {
        Queue::fake([RunAccountingTaskJob::class]);
        $id = $this->getJson('/api/accounting/transactions/export')->assertAccepted()->json('task.id');
        Storage::disk(config('filesystems.accounting_disk'))->put('accounting/tasks/half', 'half');
        AccountingTask::query()->findOrFail($id)->update(['status' => 'running', 'started_at' => now(), 'path' => 'accounting/tasks/half']);
        Carbon::setTestNow(now()->addHours(2));

        $this->artisan('app:prune-accounting-tasks');

        $this->assertSame('failed', AccountingTask::query()->findOrFail($id)->status);
        $this->assertSame([], Storage::disk(config('filesystems.accounting_disk'))->allFiles('accounting/tasks'));
    }

    public function test_a_long_kol_statement_is_drawn_in_the_background(): void
    {
        app(CampaignFeeSchedule::class)->createCampaign('Big KOL', 10000, '2026-09', null, $this->admin->id);
        $this->postJson('/api/accounting/month-close', $this->payload())->assertAccepted()->assertJsonPath('task.status', 'ready');
        $statement = CampaignMonthStatement::query()->sole();
        // Written past the model: a frozen statement refuses it.
        DB::table('campaign_month_statements')->update(['lines' => json_encode([['order' => 'PG-1', 'date' => '2026-09-10', 'game' => 'MLBB', 'package' => '86', 'player' => '12***', 'sales_sen' => 1200]])]);

        $task = $this->getJson("/api/campaign-statements/{$statement->id}/pdf")->assertAccepted()->json('task');

        $this->assertSame('ready', $task['status'], (string) $task['error']);
        $this->get("/api/accounting/tasks/{$task['id']}/file")->assertOk()->assertDownload('statement-big-kol-2026-09.pdf');
    }

    /** @return array<string, mixed> the tool's own answer; its sign-in and log are AdminMcpToolsTest's */
    private static function agentsAnswer(): array
    {
        return (new ReflectionMethod(AccountingMonth::class, 'answer'))->invoke(new AccountingMonth, new Request(['year' => 2026, 'month' => 9]));
    }

    public function test_the_overview_and_the_agents_tool_read_it_from_the_background(): void
    {
        Queue::fake([RunAccountingTaskJob::class]);
        $tool = fn () => app(AccountingTaskService::class)->recentOverview(2026, 9);
        $this->assertNull($tool());
        $this->assertNull($tool());
        $task = AccountingTask::query()->sole();
        $this->assertSame($task->id, $this->getJson('/api/accounting/overview?year=2026&month=9')->assertAccepted()->json('task.id'));

        $this->work($task);

        $this->assertSame(1200, $tool()['operating_profit_sen']);
        $this->assertSame(1200, self::agentsAnswer()['operating_profit_sen']);
        Carbon::setTestNow(now()->addMinutes(20));
        $this->assertSame('preparing', self::agentsAnswer()['status']);
    }
}
