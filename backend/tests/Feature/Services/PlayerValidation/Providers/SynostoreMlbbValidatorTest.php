<?php

namespace Tests\Feature\Services\PlayerValidation\Providers;

use App\Services\PlayerValidation\PlayerValidatorRegistry;
use App\Services\PlayerValidation\Providers\SynostoreMlbbValidator;
use App\Services\PlayerValidation\ProviderUnavailableException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SynostoreMlbbValidatorTest extends TestCase
{
    private function validator(): SynostoreMlbbValidator
    {
        return new SynostoreMlbbValidator(baseUrl: 'https://synostore.com');
    }

    public function test_normalizes_a_found_player(): void
    {
        // Shape seen live from the prod box, 2026-12-01 (isan's README sample ID).
        Http::fake(['synostore.com/api/mlbb-region' => Http::response([
            'ok' => true, 'unavailable' => false, 'nickname' => 'Outrageous Dominance',
            'country' => 'Indonesia', 'countryCode' => 'ID',
            'matches' => [['label' => 'Indonesia', 'slug' => 'mobile-legends-indonesia']],
        ])]);

        $result = $this->validator()->validate('1114917746', '13486');

        $this->assertTrue($result->valid);
        $this->assertSame('Outrageous Dominance', $result->nickname);
        $this->assertSame('ID', $result->countryCode);
        $this->assertSame('synostore', $result->provider);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://synostore.com/api/mlbb-region'
            && $r['player_id'] === '1114917746' && $r['server_id'] === '13486');
    }

    public function test_not_found_is_an_invalid_id(): void
    {
        Http::fake(['synostore.com/api/mlbb-region' => Http::response(['ok' => false, 'message' => 'ID tidak dijumpai. Semak semula ID dan server anda.'])]);

        $result = $this->validator()->validate('1234567', '1234');

        $this->assertFalse($result->valid);
        $this->assertSame('synostore', $result->provider);
    }

    public function test_a_missing_zone_is_an_invalid_id_without_a_call(): void
    {
        Http::fake();

        $this->assertFalse($this->validator()->validate('1114917746', null)->valid);
        Http::assertNothingSent();
    }

    /** Only the explicit "tidak dijumpai" is invalid: their own outage, a WAF page or an odd body must never block a real customer. */
    public function test_anything_else_is_unavailable_not_invalid(): void
    {
        Http::fake(['synostore.com/api/mlbb-region' => Http::sequence()
            ->push(['ok' => false, 'unavailable' => true, 'message' => 'ID tidak dijumpai'])
            ->push(['ok' => false, 'message' => 'Semakan tidak tersedia buat masa ini.'])
            ->push(['ok' => true, 'nickname' => ''])
            ->push('<html>blocked</html>', 403)
            ->push('boom', 500)
            ->push(['ok' => false, 'message' => 'ID tidak dijumpai'], 429)]);

        foreach (range(1, 6) as $_) {
            try {
                $this->validator()->validate('1114917746', '13486');
                $this->fail('Expected ProviderUnavailableException');
            } catch (ProviderUnavailableException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_connection_failure_is_unavailable(): void
    {
        Http::fake(['synostore.com/*' => Http::failedConnection()]);

        $this->expectException(ProviderUnavailableException::class);

        $this->validator()->validate('1114917746', '13486');
    }

    /** ADR-005 2026-12-01: Synostore is asked only when isan and UniPlay both cannot answer. */
    public function test_the_bound_mlbb_chains_ask_synostore_last(): void
    {
        Http::fake([
            'mlbb-api.isan.eu.org/*' => Http::failedConnection(),
            'uniplay.id/*' => Http::failedConnection(),
            'synostore.com/api/mlbb-region' => Http::response(['ok' => true, 'nickname' => 'Prime.', 'countryCode' => 'MY']),
        ]);
        $registry = app(PlayerValidatorRegistry::class);

        $this->assertSame('synostore', $registry->resolve('mlbb')->validate('51049607', '2005')->provider);
        $this->assertSame('synostore', $registry->resolvePublic('mlbb')->validate('51049607', '2005')->provider);
    }
}
