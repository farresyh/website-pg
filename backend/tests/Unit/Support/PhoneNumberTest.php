<?php

namespace Tests\Unit\Support;

use App\Support\PhoneNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** ADR-116 decision 8 and its 2026-12-13 addendum (ADR-154 decision 24). */
class PhoneNumberTest extends TestCase
{
    /** @return array<string, array{?string, ?string, ?string}> */
    public static function typed(): array
    {
        return [
            // Every way Malaysians type today reads as it always has.
            'MY local with trunk 0' => ['0123456789', 'MY', '60123456789'],
            'MY separators' => ['012-345 6789', 'MY', '60123456789'],
            'MY plus country code' => ['+60123456789', 'MY', '60123456789'],
            'MY bare country code' => ['60123456789', 'MY', '60123456789'],
            'MY international 00 prefix' => ['0060123456789', 'MY', '60123456789'],
            'MY mobile without the trunk 0, 10 digits' => ['1123456267', 'MY', '601123456267'],
            'MY mobile without the trunk 0, 9 digits' => ['123456789', 'MY', '60123456789'],
            'MY mobile without the trunk 0, separators' => ['11-2345 6267', 'MY', '601123456267'],
            'no country means Malaysia' => ['0123456789', null, '60123456789'],
            // The country chosen is how a number without + is read.
            'SG 8 digits is Singapore, never India or Mongolia' => ['9123 4567', 'SG', '6591234567'],
            'SG 8 digits starting 8' => ['82751992', 'SG', '6582751992'],
            'PH with trunk 0' => ['0917 123 4567', 'PH', '639171234567'],
            'PH without trunk 0' => ['9171234567', 'PH', '639171234567'],
            'ID with trunk 0' => ['0812-3456-7890', 'ID', '6281234567890'],
            'ID without trunk 0 is Indonesia, never Japan' => ['81234567890', 'ID', '6281234567890'],
            'lowercase country' => ['91234567', 'sg', '6591234567'],
            // A typed + always wins over the country chosen.
            'plus overrides the country' => ['+65 8275 1992', 'MY', '6582751992'],
            'plus north american' => ['+1 415 555 2671', 'SG', '14155552671'],
            // Without +, the chosen country wins; nothing is guessed.
            'foreign digits under MY read as Malaysia' => ['6591234567', 'MY', '606591234567'],
            // Impossible lengths for the country are refused.
            'SG 9 digits' => ['912345678', 'SG', null],
            'too short' => ['12', 'MY', null],
            'too long' => ['1234567890123456', 'MY', null],
            'letters' => ['call me', 'MY', null],
            'empty' => ['', 'MY', null],
            'null' => [null, 'MY', null],
            'unknown country' => ['91234567', 'ZZ', null],
        ];
    }

    #[DataProvider('typed')]
    public function test_canonical(?string $input, ?string $country, ?string $expected): void
    {
        $this->assertSame($expected, PhoneNumber::canonical($input, $country));
    }

    public function test_every_way_of_typing_one_malaysian_mobile_is_the_same_number(): void
    {
        foreach (['01123456267', '1123456267', '601123456267', '+60 11-2345 6267', '0060 11 2345 6267'] as $typed) {
            $this->assertSame('601123456267', PhoneNumber::canonical($typed, 'MY'), $typed);
        }
    }

    /** @return array<string, array{?string, ?string}> */
    public static function international(): array
    {
        return [
            'whatsapp id digits' => ['60123456789', '60123456789'],
            'singapore digits' => ['6591234567', '6591234567'],
            'with plus' => ['+6591234567', '6591234567'],
            'impossible' => ['6012', null],
            'null' => [null, null],
        ];
    }

    #[DataProvider('international')]
    public function test_international(?string $input, ?string $expected): void
    {
        $this->assertSame($expected, PhoneNumber::international($input));
    }

    public function test_countries_are_iso_codes_and_include_the_regions(): void
    {
        $countries = PhoneNumber::countries();

        foreach (['MY', 'SG', 'PH', 'ID', 'BN', 'US'] as $code) {
            $this->assertContains($code, $countries);
        }
        $this->assertNotContains('ZZ', $countries);
    }
}
