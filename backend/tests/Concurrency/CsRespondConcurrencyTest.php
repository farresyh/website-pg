<?php

namespace Tests\Concurrency;

use App\Models\CsAssistantSettings;
use App\Models\CsBotDraft;
use App\Models\CsMessage;
use App\Models\CustomerNotification;
use Illuminate\Support\Facades\Process;
use Tests\Concerns\FreshMigratedDatabase;
use Tests\TestCase;

/**
 * ADR-136 2026-12-26 addendum: four workers take the same customer message
 * at once. The draft's unique message id lets one of them answer.
 *
 * Requires: docker compose up -d (backend/docker-compose.yml)
 * Run with: php artisan test -c phpunit.concurrency.xml
 */
class CsRespondConcurrencyTest extends TestCase
{
    // Not RefreshDatabase — see LedgerWithdrawConcurrencyTest for why.
    use FreshMigratedDatabase;

    public function test_one_message_is_answered_once(): void
    {
        CsAssistantSettings::current()->update(['mode' => CsAssistantSettings::MODE_LIVE]);
        // A picture: answered by code, so no model is needed.
        $message = CsMessage::query()->create([
            'wa_message_id' => 'M1', 'chat_hash' => str_repeat('b', 64), 'direction' => 'in', 'sender' => CsMessage::SENDER_CUSTOMER,
            'type' => 'image', 'source' => CsMessage::SOURCE_WEBHOOK, 'sent_at' => now(),
        ]);
        $env = [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
            'DB_DATABASE' => 'kerox', 'DB_USERNAME' => 'kerox', 'DB_PASSWORD' => 'kerox',
            'QUEUE_CONNECTION' => 'null',
        ];
        $processes = array_map(
            fn () => Process::path(base_path())->env($env)->start([PHP_BINARY, 'artisan', 'app:cs-test-respond', (string) $message->id]),
            range(1, 4),
        );
        foreach ($processes as $process) {
            $result = $process->wait();
            $this->assertTrue($result->successful(), $result->output().$result->errorOutput());
        }

        $draft = CsBotDraft::query()->sole();
        $this->assertSame([$draft->customer_notification_id], CustomerNotification::query()->pluck('id')->all());
    }
}
