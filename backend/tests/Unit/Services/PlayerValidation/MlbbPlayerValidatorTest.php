<?php

namespace Tests\Unit\Services\PlayerValidation;

use App\Services\PlayerValidation\MlbbPlayerValidator;
use App\Services\PlayerValidation\PlayerValidationResult;
use App\Services\PlayerValidation\PlayerValidator;
use App\Services\PlayerValidation\ProviderUnavailableException;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class MlbbPlayerValidatorTest extends TestCase
{
    private function fakeProvider(?PlayerValidationResult $result, ?\Throwable $throws = null): PlayerValidator
    {
        return new class($result, $throws) implements PlayerValidator
        {
            public function __construct(private readonly ?PlayerValidationResult $result, private readonly ?\Throwable $throws) {}

            public function validate(string $playerId, ?string $serverId): PlayerValidationResult
            {
                if ($this->throws !== null) {
                    throw $this->throws;
                }

                return $this->result;
            }
        };
    }

    public function test_returns_the_first_providers_result_when_it_succeeds(): void
    {
        $first = $this->fakeProvider(PlayerValidationResult::valid('isan', 'Prime.', 'MY'));
        $second = $this->fakeProvider(PlayerValidationResult::valid('uniplay', 'Prime.', 'MY'));

        $chain = new MlbbPlayerValidator([$first, $second]);
        $result = $chain->validate('51049607', '2005');

        $this->assertSame('isan', $result->provider);
    }

    public function test_falls_back_to_the_next_provider_when_the_first_is_unavailable(): void
    {
        $first = $this->fakeProvider(null, new ProviderUnavailableException('down'));
        $second = $this->fakeProvider(PlayerValidationResult::valid('uniplay', 'Prime.', 'MY'));

        $chain = new MlbbPlayerValidator([$first, $second]);
        $result = $chain->validate('51049607', '2005');

        $this->assertSame('uniplay', $result->provider);
    }

    /**
     * ADR-005 2026-11-25 addendum: on 2026-11-24 isan answered "Not found"
     * for every ID, and the chain took it as final, so every MLBB checkout
     * was blocked while UniPlay still worked. An invalid answer from any
     * provider but the last is confirmed by the next one.
     */
    public function test_an_invalid_answer_is_confirmed_by_the_next_provider(): void
    {
        $first = $this->fakeProvider(PlayerValidationResult::invalid('isan'));
        $second = $this->fakeProvider(PlayerValidationResult::valid('uniplay', 'Prime.', 'MY'));

        $result = (new MlbbPlayerValidator([$first, $second]))->validate('51049607', '2005');

        $this->assertTrue($result->valid);
        $this->assertSame('uniplay', $result->provider);
    }

    public function test_an_invalid_answer_confirmed_by_the_next_provider_is_its_answer(): void
    {
        $first = $this->fakeProvider(PlayerValidationResult::invalid('isan'));
        $second = $this->fakeProvider(PlayerValidationResult::invalid('uniplay'));

        $result = (new MlbbPlayerValidator([$first, $second]))->validate('99999999', '9999');

        $this->assertFalse($result->valid);
        $this->assertSame('uniplay', $result->provider);
    }

    /**
     * ADR-005 2026-12-01 addendum: once a second provider confirms the
     * invalid answer, the chain stops, so a customer's typo never reaches
     * the last-resort provider (a competitor's store, Synostore).
     */
    public function test_a_confirmed_invalid_answer_stops_the_chain(): void
    {
        $first = $this->fakeProvider(PlayerValidationResult::invalid('isan'));
        $second = $this->fakeProvider(PlayerValidationResult::invalid('uniplay'));
        $third = $this->fakeProvider(null, new \LogicException('must not be called'));

        $result = (new MlbbPlayerValidator([$first, $second, $third]))->validate('99999999', '9999');

        $this->assertFalse($result->valid);
        $this->assertSame('uniplay', $result->provider);
    }

    public function test_an_unconfirmed_invalid_answer_goes_on_to_the_next_answering_provider(): void
    {
        $first = $this->fakeProvider(PlayerValidationResult::invalid('isan'));
        $second = $this->fakeProvider(null, new ProviderUnavailableException('down'));
        $third = $this->fakeProvider(PlayerValidationResult::valid('synostore', 'Prime.', 'MY'));

        $result = (new MlbbPlayerValidator([$first, $second, $third]))->validate('51049607', '2005');

        $this->assertTrue($result->valid);
        $this->assertSame('synostore', $result->provider);
    }

    public function test_an_invalid_answer_stands_when_no_later_provider_can_answer(): void
    {
        $first = $this->fakeProvider(PlayerValidationResult::invalid('isan'));
        $second = $this->fakeProvider(null, new ProviderUnavailableException('down'));

        $result = (new MlbbPlayerValidator([$first, $second]))->validate('99999999', '9999');

        $this->assertFalse($result->valid);
        $this->assertSame('isan', $result->provider);
    }

    public function test_an_invalid_answer_stands_once_the_deadline_has_passed(): void
    {
        $slowInvalid = new class implements PlayerValidator
        {
            public function validate(string $playerId, ?string $serverId): PlayerValidationResult
            {
                Carbon::setTestNow(now()->addSeconds(9));

                return PlayerValidationResult::invalid('isan');
            }
        };
        $second = $this->fakeProvider(null, new \LogicException('must not be called'));

        $result = (new MlbbPlayerValidator([$slowInvalid, $second], deadlineSeconds: 8))->validate('99999999', '9999');

        $this->assertFalse($result->valid);
        $this->assertSame('isan', $result->provider);
    }

    /**
     * 2026-09-29 audit K-2: the chain ran every provider to its own
     * timeout (~32s worst case), holding a php-fpm worker the whole time.
     * Once the deadline has passed, no further provider is started.
     */
    public function test_stops_falling_back_once_the_deadline_has_passed(): void
    {
        $slowDown = new class implements PlayerValidator
        {
            public function validate(string $playerId, ?string $serverId): PlayerValidationResult
            {
                Carbon::setTestNow(now()->addSeconds(9));

                throw new ProviderUnavailableException('timed out');
            }
        };
        $second = $this->fakeProvider(PlayerValidationResult::valid('uniplay', 'Prime.', 'MY'));

        $chain = new MlbbPlayerValidator([$slowDown, $second], deadlineSeconds: 8);

        $this->expectException(ProviderUnavailableException::class);

        $chain->validate('51049607', '2005');
    }

    public function test_throws_when_every_provider_is_unavailable(): void
    {
        $first = $this->fakeProvider(null, new ProviderUnavailableException('down'));
        $second = $this->fakeProvider(null, new ProviderUnavailableException('down'));
        $third = $this->fakeProvider(null, new ProviderUnavailableException('down'));

        $chain = new MlbbPlayerValidator([$first, $second, $third]);

        $this->expectException(ProviderUnavailableException::class);

        $chain->validate('51049607', '2005');
    }
}
