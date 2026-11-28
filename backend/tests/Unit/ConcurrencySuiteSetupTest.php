<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Every concurrency test starts from a fresh migrated database through
 * `FreshMigratedDatabase` (tests/Concerns): `RefreshDatabase` hides rows from
 * the spawned process, and `DatabaseMigrations` doubles the suite's time.
 */
class ConcurrencySuiteSetupTest extends TestCase
{
    public function test_every_concurrency_test_uses_fresh_migrated_database(): void
    {
        $wrong = [];
        foreach (glob(__DIR__.'/../Concurrency/*Test.php') as $file) {
            $code = (string) file_get_contents($file);
            if (! str_contains($code, 'use FreshMigratedDatabase;') || preg_match('/use (DatabaseMigrations|RefreshDatabase|DatabaseTransactions)\b/', $code)) {
                $wrong[] = basename($file);
            }
        }

        $this->assertNotEmpty(glob(__DIR__.'/../Concurrency/*Test.php'));
        $this->assertSame([], $wrong);
    }
}
