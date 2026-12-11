<?php

namespace Tests\Feature\Supplier\Digiflazz;

use App\Http\Controllers\Middleware\SellerOptimizerController;
use App\Models\DigiflazzRelayDevice;
use App\Models\DigiflazzSellerRun;
use App\Models\Supplier;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Supplier\Digiflazz\Seller\PanelException;
use App\Services\Supplier\Digiflazz\Seller\PanelRelay;
use App\Services\Supplier\Digiflazz\Seller\SellerOptimizer;
use Illuminate\Cache\ArrayStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Tests\Support\HttpPanelRelay;
use Tests\TestCase;

/**
 * ADR-146 2026-12-10 addendum: the Chrome relay. The extension's poll, the
 * server's wait for an answer, which Chrome serves a run, and the alerts.
 */
class SellerRelayTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        $this->supplier = Supplier::query()->create(['name' => 'Digiflazz', 'slug' => 'digiflazz', 'driver' => 'digiflazz', 'currency' => 'MYR', 'api_config' => [SellerOptimizer::MODE_KEY => SellerOptimizer::MODE_LIVE]]);
    }

    private function poll(string $token, array $body = []): TestResponse
    {
        return $this->withToken($token)->postJson('/api/seller-relay/poll', ['state' => 'ready', 'version' => '1.0.0', ...$body]);
    }

    public function test_an_unknown_token_is_refused(): void
    {
        $this->poll('sr_nope')->assertUnauthorized();
    }

    public function test_between_runs_a_poll_records_the_chrome_and_answers_at_once(): void
    {
        [$device, $token] = DigiflazzRelayDevice::register('Home PC');

        $this->poll($token, ['state' => 'login'])->assertOk()->assertJson(['request' => null, 'poll_seconds' => 30]);

        $device->refresh();
        $this->assertSame(['login', '1.0.0', true], [$device->state, $device->extension_version, $device->isOnline()]);
        Sleep::assertNeverSlept();
    }

    public function test_the_chrome_serving_the_run_takes_the_call_and_returns_the_answer(): void
    {
        [$device, $token] = DigiflazzRelayDevice::register('Home PC');
        [, $other] = DigiflazzRelayDevice::register('Laptop');
        DigiflazzSellerRun::query()->create(['mode' => 'live', 'trigger' => 'schedule', 'status' => 'running', 'started_at' => now(), 'relay_device_id' => $device->id]);
        $call = ['id' => '9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d', 'method' => 'GET', 'path' => '/buyer-area/product', 'data' => [], 'headers' => []];
        Cache::put(PanelRelay::REQUEST_KEY, $call, 60);

        $this->poll($other)->assertOk()->assertJsonPath('request', null);
        $this->poll($token)->assertOk()->assertJsonPath('request.id', $call['id'])->assertJsonPath('poll_seconds', 0);

        $this->poll($token, ['answer' => ['id' => $call['id'], 'status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => '<meta name="csrf-token" content="t">']])
            ->assertOk()->assertJsonPath('request', null);
        $this->assertSame(200, Cache::get(PanelRelay::answerKey($call['id']))['status']);
        $this->assertNull(Cache::get(PanelRelay::REQUEST_KEY), 'an answered call is withdrawn');
    }

    /** 2026-12-11 addendum: a call stays until its answer arrives, so a Chrome that lost it mid-call gets it again. */
    public function test_a_call_chrome_lost_before_answering_is_handed_out_again(): void
    {
        [$device, $token] = DigiflazzRelayDevice::register('Home PC');
        DigiflazzSellerRun::query()->create(['mode' => 'live', 'trigger' => 'schedule', 'status' => 'running', 'started_at' => now(), 'relay_device_id' => $device->id]);
        $call = ['id' => '9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d', 'method' => 'GET', 'path' => '/buyer-area/product', 'data' => [], 'headers' => []];
        Cache::put(PanelRelay::REQUEST_KEY, $call, 60);

        $this->poll($token)->assertJsonPath('request.id', $call['id']);
        $this->poll($token)->assertJsonPath('request.id', $call['id']);
    }

    /** An answer sent twice (Chrome re-sends its last one after a failed post) leaves the next call alone. */
    public function test_a_repeated_old_answer_does_not_withdraw_the_next_call(): void
    {
        [$device, $token] = DigiflazzRelayDevice::register('Home PC');
        DigiflazzSellerRun::query()->create(['mode' => 'live', 'trigger' => 'schedule', 'status' => 'running', 'started_at' => now(), 'relay_device_id' => $device->id]);
        $next = ['id' => '1b9d6bcd-bbfd-4b2d-9b5d-ab8dfbbd4bed', 'method' => 'GET', 'path' => '/buyer-area/product', 'data' => [], 'headers' => []];
        Cache::put(PanelRelay::REQUEST_KEY, $next, 60);

        $this->poll($token, ['answer' => ['id' => '9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d', 'status' => 200, 'body' => '']])
            ->assertJsonPath('request.id', $next['id']);
    }

    public function test_the_server_returns_chromes_answer_as_a_response(): void
    {
        Sleep::whenFakingSleep(function () {
            $call = Cache::get(PanelRelay::REQUEST_KEY);
            Cache::put(PanelRelay::answerKey($call['id']), ['id' => $call['id'], 'status' => 403, 'headers' => ['cf-mitigated' => 'challenge'], 'body' => 'x'], 60);
        });

        $response = (new PanelRelay)->send('get', '/buyer-area/product');

        $this->assertSame([403, 'challenge', 'x'], [$response->status(), $response->header('cf-mitigated'), $response->body()]);
    }

    /**
     * 2026-12-12 addendum: an answer stored between the relay's read and its
     * delete (the poll's write landing in that gap) must still be read. A
     * delete after a miss once wiped it and stopped Dry runs 65-73.
     */
    public function test_an_answer_that_lands_between_read_and_delete_is_not_lost(): void
    {
        $store = new class extends ArrayStore
        {
            public bool $landed = false;

            public function get($key): mixed
            {
                $value = parent::get($key);

                if ($value === null && ! $this->landed && str_contains($key, 'seller-relay:answer:')) {
                    $this->landed = true;
                    $id = substr($key, strrpos($key, ':') + 1);
                    $this->put($key, ['id' => $id, 'status' => 200, 'headers' => [], 'body' => 'ok'], 60);
                }

                return $value;
            }
        };
        Cache::extend('racy', fn () => Cache::repository($store));
        config(['cache.stores.racy' => ['driver' => 'racy'], 'cache.default' => 'racy']);
        Cache::forgetDriver('racy');

        $response = (new PanelRelay)->send('get', '/buyer-area/product');

        $this->assertSame([200, 'ok'], [$response->status(), $response->body()]);
        $this->assertTrue($store->landed);
        $this->assertSame([], array_filter(array_keys((fn () => $this->storage)->call($store)), fn ($k) => str_contains($k, 'answer:')), 'a read answer is removed');
    }

    /** Q11: no answer within 2 minutes stops the run with a reason the alert recognises. */
    public function test_chrome_gone_mid_run_stops_it_and_alerts_once(): void
    {
        $this->mock(BackupFailureAlerter::class)->shouldReceive('alert')->once()->withArgs(fn ($subject) => str_contains($subject, 'Chrome disconnected'));
        $this->app->instance(PanelRelay::class, new class extends PanelRelay
        {
            public function send(string $method, string $path, array $data = [], array $headers = []): Response
            {
                throw PanelException::relayLost();
            }
        });

        $run = HttpPanelRelay::runOnce($this->supplier);

        $this->assertSame('stopped', $run->status);
        $this->assertStringStartsWith(PanelException::RELAY_LOST, $run->stop_reason);
        $this->assertSame(HttpPanelRelay::readyChrome()->id, $run->relay_device_id);
    }

    /** A call Chrome could not finish (no answer in 60 s, or refused) stops with Chrome's reason, not a crash on status 0. */
    public function test_a_call_chrome_could_not_finish_stops_with_its_reason(): void
    {
        Sleep::whenFakingSleep(function () {
            $call = Cache::get(PanelRelay::REQUEST_KEY);
            Cache::put(PanelRelay::answerKey($call['id']), ['id' => $call['id'], 'status' => 0, 'headers' => [], 'body' => 'The panel did not answer in Chrome: no answer within 60 seconds'], 60);
        });

        $this->expectException(PanelException::class);
        $this->expectExceptionMessage('no answer within 60 seconds');

        (new PanelRelay)->send('get', '/buyer-area/product');
    }

    public function test_the_relay_gives_up_after_two_minutes_without_an_answer(): void
    {
        $this->expectExceptionMessage(PanelException::RELAY_LOST);

        try {
            (new PanelRelay)->send('get', '/buyer-area/product');
        } finally {
            $this->assertNull(Cache::get(PanelRelay::REQUEST_KEY), 'the unanswered call is withdrawn');
            Sleep::assertSleptTimes(PanelRelay::ANSWER_TIMEOUT_SECONDS * 10);
        }
    }

    /** Q6, Q15: a queued run waits for a ready Chrome; one at a login page is told about, once a day. */
    public function test_a_queued_run_waits_for_a_ready_chrome(): void
    {
        $this->mock(BackupFailureAlerter::class)->shouldReceive('alert')->once()->withArgs(fn ($subject) => str_contains($subject, 'Chrome needs you'));
        $run = SellerOptimizer::queueScheduled($this->supplier);
        $optimizer = app(SellerOptimizer::class);

        $this->assertNull($optimizer->runRequested($this->supplier), 'no Chrome at all');
        DigiflazzRelayDevice::query()->create(['name' => 'Home PC', 'token_hash' => str_repeat('b', 64), 'state' => 'login', 'last_seen_at' => now()]);
        $this->assertNull($optimizer->runRequested($this->supplier));
        $this->assertNull($optimizer->runRequested($this->supplier));

        $this->assertSame('queued', $run->fresh()->status);
    }

    public function test_a_run_no_chrome_picked_up_in_three_hours_is_skipped_with_an_alert(): void
    {
        $this->mock(BackupFailureAlerter::class)->shouldReceive('alert')->once()->withArgs(fn ($subject) => str_contains($subject, 'no Chrome online'));
        $run = SellerOptimizer::queueScheduled($this->supplier);
        $run->update(['started_at' => now()->subHours(3)->subMinute()]);

        $this->assertNull(app(SellerOptimizer::class)->runRequested($this->supplier));

        $this->assertSame('stopped', $run->fresh()->status);
    }

    public function test_the_extension_version_matches_the_server(): void
    {
        $manifest = json_decode((string) file_get_contents(base_path('../seller-relay-extension/manifest.json')), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(SellerOptimizerController::EXTENSION_VERSION, $manifest['version']);
    }

    public function test_the_allowlist_refuses_anything_but_the_optimizers_calls(): void
    {
        $this->assertTrue(HttpPanelRelay::allowed('POST', '/api/v1/buyer/product/update/multiple'));
        $this->assertTrue(HttpPanelRelay::allowed('GET', '/api/v1/buyer/product/seller/abc-1'));
        $this->assertFalse(HttpPanelRelay::allowed('POST', '/api/v1/buyer/product/delete'));
        $this->assertFalse(HttpPanelRelay::allowed('GET', '/api/v1/buyer/product/../../deposit'));
        $this->assertFalse(HttpPanelRelay::allowed('GET', '/api/v1/buyer/deposit'));
    }
}
