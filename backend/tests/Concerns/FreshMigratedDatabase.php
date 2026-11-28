<?php

namespace Tests\Concerns;

use Illuminate\Contracts\Console\Kernel;

/**
 * Each concurrency test (a real second process proves a lock) starts from a
 * freshly migrated, committed MySQL database.
 *
 *  - Not `RefreshDatabase`: its wrapping transaction hides the test's rows
 *    from the spawned process.
 *  - Not `DatabaseMigrations`: it also rolls every migration back after each
 *    test, a second full pass that doubled the suite's time. `--drop-views`
 *    does the one job that rollback did for the next test: removing the
 *    `llm_report_*` views, which `migrate:fresh` leaves otherwise. CI's
 *    `backend-concurrency` job runs every `down()` once instead.
 *  - When `database/schema/mysql-schema.sql` exists (CI generates it from the
 *    migrated database, data included), `migrate:fresh` loads that one file
 *    instead of running every migration. It is never committed.
 */
trait FreshMigratedDatabase
{
    protected function setUpFreshMigratedDatabase(): void
    {
        $this->artisan('migrate:fresh', ['--drop-views' => true]);
        $this->app[Kernel::class]->setArtisan(null);
    }
}
