<?php

namespace App\Console\Commands\Accounting;

use App\Services\Accounting\AccountingTaskService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** ADR-083 2026-12-29 addendum, decision 15. */
#[Signature('app:prune-accounting-tasks')]
#[Description('Delete finished background accounting work and its private files.')]
class PruneAccountingTasksCommand extends Command
{
    public function handle(AccountingTaskService $tasks): int
    {
        $this->info("Deleted {$tasks->prune()} accounting task(s).");

        return self::SUCCESS;
    }
}
