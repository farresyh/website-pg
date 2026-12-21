<?php

namespace Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Tests\TestCase;

/**
 * Every log line written while serving a request carries who sent it
 * (`ip`), how (`method`) and which route (`route`, the pattern only), set
 * once when the route matches. The pattern, never the path: a path holds
 * secrets (a payment hand-off token, a supplier login link, an order number).
 */
class RequestLogContextTest extends TestCase
{
    use RefreshDatabase;

    private string $logFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logFile = tempnam(sys_get_temp_dir(), 'log-context-');
        config([
            'logging.default' => 'context-test',
            'logging.channels.context-test' => ['driver' => 'single', 'path' => $this->logFile, 'level' => 'debug'],
        ]);
    }

    protected function tearDown(): void
    {
        @unlink($this->logFile);
        parent::tearDown();
    }

    public function test_a_rejected_webhook_log_line_names_the_sender(): void
    {
        $this->postJson('/api/webhooks/chip', ['id' => 'x'], ['REMOTE_ADDR' => '203.0.113.9'])->assertUnauthorized();

        $line = collect(file($this->logFile))->first(fn (string $l) => str_contains($l, 'Rejected payment webhook: invalid signature'));
        $this->assertNotNull($line, 'the rejection was not logged');
        $this->assertStringContainsString('"ip":"203.0.113.9"', $line);
        $this->assertStringContainsString('"method":"POST"', $line);
        $this->assertStringContainsString('"route":"api/webhooks/{gateway}"', $line);
    }

    public function test_the_route_pattern_is_kept_never_a_secret_in_the_path(): void
    {
        $token = str_repeat('aB3', 14).'x'; // the route's 43-character shape

        $this->get("/api/payments/handoff/{$token}");

        $this->assertSame('api/payments/handoff/{token}', Context::get('route'));
        $this->assertStringNotContainsString($token, json_encode(Context::all()));
    }
}
