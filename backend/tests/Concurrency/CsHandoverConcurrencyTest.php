<?php

namespace Tests\Concurrency;

use App\Models\CsHandover;
use App\Models\CustomerNotification;
use App\Models\WhatsAppGroup;
use Illuminate\Support\Facades\Process;
use Tests\Concerns\FreshMigratedDatabase;
use Tests\TestCase;

/**
 * ADR-136 2026-12-26 addendum, decision 8: four workers hand over the same
 * chat at once. One handover opens, and the customer and the group are each
 * told once.
 *
 * Requires: docker compose up -d (backend/docker-compose.yml)
 * Run with: php artisan test -c phpunit.concurrency.xml
 */
class CsHandoverConcurrencyTest extends TestCase
{
    // Not RefreshDatabase — see LedgerWithdrawConcurrencyTest for why.
    use FreshMigratedDatabase;

    public function test_one_chat_is_handed_over_once(): void
    {
        WhatsAppGroup::query()->create(['owner_type' => WhatsAppGroup::OWNER_CS_STAFF, 'owner_id' => 0, 'whatsapp_group_id' => 'staff@g.us']);
        $env = [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
            'DB_DATABASE' => 'kerox', 'DB_USERNAME' => 'kerox', 'DB_PASSWORD' => 'kerox',
            'QUEUE_CONNECTION' => 'null',
        ];
        $files = array_map(fn () => tempnam(sys_get_temp_dir(), 'cs_handover_'), range(1, 4));
        $processes = array_map(
            fn (string $file) => Process::path(base_path())->env($env)->start([PHP_BINARY, 'artisan', 'app:cs-test-open-handover', str_repeat('a', 64), $file]),
            $files,
        );
        foreach ($processes as $process) {
            $result = $process->wait();
            $this->assertTrue($result->successful(), $result->output().$result->errorOutput());
        }
        $outcomes = array_map(fn (string $f) => file_get_contents($f), $files);
        array_map('unlink', $files);
        sort($outcomes);

        $this->assertSame(['already_open', 'already_open', 'already_open', 'opened'], $outcomes);
        $this->assertSame(1, CsHandover::query()->count());
        $this->assertSame(['cs_reply', 'cs_staff_post'], CustomerNotification::query()->orderBy('event')->pluck('event')->all());
    }
}
