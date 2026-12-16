<?php

namespace Tests\Feature\Services\Currency;

use App\Jobs\PurgeNextCatalogCache;
use App\Models\FxQuote;
use App\Models\RegionSetting;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Currency\FxQuotePublisher;
use App\Support\MalaysiaTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * ADR-154 2026-12-13 quote addendum, decisions 2, 4–6: the daily selling
 * quote is HitPay's own rate, read by a create-and-delete probe, checked
 * against open.er-api, valid for HitPay's day.
 */
class FxQuotePublisherTest extends TestCase
{
    use RefreshDatabase;

    private const HITPAY = 'https://api.hit-pay.com/v1/payment-requests';

    private const OPEN_ER = 'https://open.er-api.com/v6/latest/MYR';

    /** @var array<string, string> HitPay's fx_rate per currency, as the probe returns it. */
    private array $hitpay = ['SGD' => '0.3107596386', 'PHP' => '15.3486689053'];

    /** @var array<string, float>|null open.er-api's rates; null = the API is down. */
    private ?array $openEr = ['SGD' => 0.310852, 'PHP' => 15.363269];

    private bool $hitpayDown = false;

    private MockInterface $alerter;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.hitpay.api_key' => 'key-123']);
        $this->alerter = Mockery::spy(BackupFailureAlerter::class);
        $this->app->instance(BackupFailureAlerter::class, $this->alerter);

        Http::fake(function (HttpRequest $request) {
            if (str_starts_with($request->url(), self::OPEN_ER)) {
                return $this->openEr === null
                    ? Http::response('down', 503)
                    : Http::response(['result' => 'success', 'rates' => $this->openEr]);
            }
            if ($this->hitpayDown) {
                return Http::response(['message' => 'Server error'], 500);
            }
            if ($request->method() === 'DELETE') {
                return Http::response(['message' => 'deleted']);
            }
            $currency = ['paynow_online' => 'SGD', 'qrph_netbank' => 'PHP'][$request['payment_methods'][0]];

            return Http::response([
                'id' => 'probe-'.$currency, 'status' => 'pending', 'amount' => '10.00', 'currency' => 'myr',
                'qr_code_data' => ['qr_code' => '000201...', 'qr_amount' => '3.10', 'qr_currency' => strtolower($currency), 'fx_rate' => $this->hitpay[$currency]],
            ], 201);
        });
    }

    private function at(string $myt): CarbonImmutable
    {
        return CarbonImmutable::parse($myt, MalaysiaTime::TIMEZONE);
    }

    private function source(string $region, string $source): void
    {
        RegionSetting::query()->whereKey($region)->update(['quote_source' => $source]);
    }

    public function test_nothing_is_probed_while_every_source_is_off(): void
    {
        $this->assertTrue(app(FxQuotePublisher::class)->run($this->at('2026-12-14 06:00')));

        Http::assertNothingSent();
        $this->assertSame(0, FxQuote::query()->count());
    }

    public function test_the_morning_probe_publishes_hitpays_rate_for_hitpays_day_and_deletes_the_request(): void
    {
        $this->source('SG', 'hitpay_probe');

        $this->assertTrue(app(FxQuotePublisher::class)->run($this->at('2026-12-14 06:00')));

        $quote = FxQuote::query()->sole();
        $this->assertSame('SGD', $quote->currency);
        $this->assertSame('0.3107596386', $quote->local_per_myr);
        $this->assertSame('hitpay_probe', $quote->source);
        $this->assertSame(50, $quote->buffer_bps);
        $this->assertSame('0.3108520000', $quote->cross_check_rate);
        $this->assertTrue($quote->valid_from->equalTo($this->at('2026-12-14 06:00')));
        // One run past HitPay's next day, so the handover never leaves a gap (PR 7-prep A3).
        $this->assertTrue($quote->valid_until->equalTo($this->at('2026-12-15 06:15')));

        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r['currency'] === 'MYR' && $r['amount'] === '10.00'
            && $r['generate_qr'] === 'true' && $r['expires_after'] === '5 mins' && str_starts_with($r['reference_number'], 'FXPROBE-SGD-'));
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && $r->url() === self::HITPAY.'/probe-SGD');
        $this->assertSame($quote->id, FxQuote::current('SGD', $this->at('2026-12-14 23:59'))?->id);
        $this->assertNull(FxQuote::current('SGD', $this->at('2026-12-15 06:15')));
    }

    /** PR 7-prep A3: from 06:00 until the morning run publishes, yesterday's quote still prices; the new one takes over at once. */
    public function test_the_handover_at_six_leaves_no_moment_without_a_quote(): void
    {
        $this->source('SG', 'hitpay_probe');
        $publisher = app(FxQuotePublisher::class);
        $publisher->run($this->at('2026-12-14 06:00'));
        $yesterday = FxQuote::query()->sole();

        $this->assertSame($yesterday->id, FxQuote::current('SGD', $this->at('2026-12-15 06:00:05'))?->id);

        $this->hitpay['SGD'] = '0.3109000000';
        $publisher->run($this->at('2026-12-15 06:00:10'));

        $this->assertSame('0.3109000000', FxQuote::current('SGD', $this->at('2026-12-15 06:00:11'))->local_per_myr);
    }

    /** PR 7-prep: a buffer changed in Middleware is published on the next run, not the next morning. */
    public function test_a_changed_buffer_is_published_on_the_next_run(): void
    {
        $this->source('SG', 'hitpay_probe');
        $publisher = app(FxQuotePublisher::class);
        $publisher->run($this->at('2026-12-14 07:45'));

        RegionSetting::query()->whereKey('SG')->update(['buffer_bps' => 80]);
        $publisher->run($this->at('2026-12-14 10:00'));

        $this->assertSame(80, FxQuote::current('SGD', $this->at('2026-12-14 10:01'))->buffer_bps);
    }

    public function test_an_unchanged_rate_writes_no_second_row_and_a_changed_one_supersedes(): void
    {
        $this->source('SG', 'hitpay_probe');
        $publisher = app(FxQuotePublisher::class);

        $publisher->run($this->at('2026-12-14 06:00'));
        $publisher->run($this->at('2026-12-14 06:15'));
        $this->assertSame(1, FxQuote::query()->count());

        $this->hitpay['SGD'] = '0.3109000000'; // HitPay's refresh landed after 06:00
        $publisher->run($this->at('2026-12-14 06:30'));

        $this->assertSame(2, FxQuote::query()->count());
        $this->assertSame('0.3109000000', FxQuote::current('SGD', $this->at('2026-12-14 07:00'))->local_per_myr);
    }

    /** ADR-154 2026-12-14 4c addendum, decision 1: a new quote purges the storefront's cached prices; an unchanged one does not. */
    public function test_a_new_quote_purges_the_storefront_catalog_once(): void
    {
        config(['services.next.revalidate_url' => 'https://pekangame.space/api/revalidate', 'services.next.revalidate_secret' => 's']);
        Queue::fake([PurgeNextCatalogCache::class]);
        $this->source('SG', 'hitpay_probe');
        $publisher = app(FxQuotePublisher::class);

        $publisher->run($this->at('2026-12-14 06:00'));
        $publisher->run($this->at('2026-12-14 06:15'));

        Queue::assertPushed(PurgeNextCatalogCache::class, 1);
    }

    public function test_outside_the_windows_a_day_with_a_quote_is_not_probed(): void
    {
        $this->source('SG', 'hitpay_probe');
        $publisher = app(FxQuotePublisher::class);
        $publisher->run($this->at('2026-12-14 07:45'));
        Http::assertSentCount(3); // create, cross-check, delete

        $publisher->run($this->at('2026-12-14 10:00'));

        Http::assertSentCount(3);
    }

    public function test_a_day_without_a_quote_is_probed_on_every_run_until_one_is_published(): void
    {
        $this->source('PH', 'hitpay_probe');

        app(FxQuotePublisher::class)->run($this->at('2026-12-14 10:00'));

        $this->assertSame('15.3486689053', FxQuote::current('PHP', $this->at('2026-12-14 10:00'))->local_per_myr);
    }

    public function test_the_1400_check_publishes_a_midday_change_and_alerts(): void
    {
        $this->source('SG', 'hitpay_probe');
        $publisher = app(FxQuotePublisher::class);
        $publisher->run($this->at('2026-12-14 06:00'));

        $this->hitpay['SGD'] = '0.3120000000';
        $publisher->run($this->at('2026-12-14 14:00'));

        $this->assertSame('0.3120000000', FxQuote::current('SGD', $this->at('2026-12-14 14:01'))->local_per_myr);
        $this->alerter->shouldHaveReceived('alert')->once()->withArgs(fn ($context) => str_contains($context, 'changed during the day'));
    }

    public function test_a_cross_check_gap_over_two_percent_publishes_nothing_and_fails(): void
    {
        $this->source('SG', 'hitpay_probe');
        $this->openEr['SGD'] = 0.3200; // HitPay 2.9% below

        $this->assertFalse(app(FxQuotePublisher::class)->run($this->at('2026-12-14 06:00')));

        $this->assertNull(FxQuote::current('SGD', $this->at('2026-12-14 06:00')));
        $this->alerter->shouldHaveReceived('alert')->once();
    }

    public function test_open_er_down_still_publishes_hitpays_rate_with_the_cross_check_skipped(): void
    {
        $this->source('SG', 'hitpay_probe');
        $this->openEr = null;

        $this->assertTrue(app(FxQuotePublisher::class)->run($this->at('2026-12-14 06:00')));

        $this->assertNull(FxQuote::query()->sole()->cross_check_rate);
    }

    public function test_with_open_er_down_a_move_over_three_percent_from_the_previous_quote_is_not_published(): void
    {
        $this->source('SG', 'hitpay_probe');
        $publisher = app(FxQuotePublisher::class);
        $publisher->run($this->at('2026-12-13 06:00'));

        $this->openEr = null;
        $this->hitpay['SGD'] = '0.3250000000'; // +4.6%

        $this->assertFalse($publisher->run($this->at('2026-12-14 06:00')));
        // Yesterday's quote covers only the handover run; then checkout closes.
        $this->assertNull(FxQuote::current('SGD', $this->at('2026-12-14 06:15')));
    }

    public function test_a_failed_probe_fails_the_run_and_alerts_once_a_day(): void
    {
        $this->source('SG', 'hitpay_probe');
        $this->hitpayDown = true;
        $publisher = app(FxQuotePublisher::class);

        $this->assertFalse($publisher->run($this->at('2026-12-14 06:00')));
        $this->assertFalse($publisher->run($this->at('2026-12-14 06:15')));

        $this->assertSame(0, FxQuote::query()->count());
        $this->alerter->shouldHaveReceived('alert')->once();
    }

    public function test_a_weekday_rate_still_equal_to_yesterdays_at_the_end_of_the_morning_alerts(): void
    {
        $this->source('SG', 'hitpay_probe');
        $publisher = app(FxQuotePublisher::class);
        $publisher->run($this->at('2026-12-14 06:00')); // Monday

        $publisher->run($this->at('2026-12-15 07:45')); // Tuesday, same rate

        $this->assertSame(2, FxQuote::query()->count()); // published anyway: it is what HitPay settles at
        $this->alerter->shouldHaveReceived('alert')->once()->withArgs(fn ($context) => str_contains($context, 'not refreshed'));
    }

    public function test_the_open_er_source_publishes_the_live_rate_without_a_probe(): void
    {
        $this->source('PH', 'open_er_api');

        $this->assertTrue(app(FxQuotePublisher::class)->run($this->at('2026-12-14 06:00')));

        $quote = FxQuote::query()->sole();
        $this->assertSame('15.3632690000', $quote->local_per_myr);
        $this->assertSame('open_er_api', $quote->source);
        Http::assertNotSent(fn (HttpRequest $r) => str_starts_with($r->url(), self::HITPAY));
    }
}
