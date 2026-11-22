<?php

namespace Tests\Unit\Services;

use App\Services\Supplier\SupplierCutoff;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * ADR-147 decision 1, on the values prod actually stores (unpadded, as
 * Digiflazz sends them). The old string compare read "23:45–0:15" as
 * 23:45–09:59 WIB.
 */
class SupplierCutoffTest extends TestCase
{
    private static function wib(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse("2026-11-22 {$time}", 'Asia/Jakarta');
    }

    /** @return array<string, array{?string, ?string}> */
    public static function noCutoff(): array
    {
        return [
            'zero to zero' => ['0:0', '0:0'],
            'same hour' => ['23:0', '23:0'],
            'missing start' => [null, '0:15'],
            'missing end' => ['23:45', null],
            'garbage' => ['late', '0:15'],
            'out of range' => ['24:0', '0:15'],
        ];
    }

    #[DataProvider('noCutoff')]
    public function test_equal_missing_or_unparseable_means_no_cutoff(?string $start, ?string $end): void
    {
        $this->assertNull(SupplierCutoff::fromRaw($start, $end));
    }

    /** @return array<string, array{string, string, string, bool}> */
    public static function windows(): array
    {
        return [
            'wrap: just inside' => ['23:45', '0:15', '23:50', true],
            'wrap: after midnight' => ['23:45', '0:15', '00:05', true],
            'wrap: end is exclusive' => ['23:45', '0:15', '00:15', false],
            'wrap: 00:20 is outside (old bug said inside)' => ['23:45', '0:15', '00:20', false],
            'wrap: 03:00 is outside (old bug said inside)' => ['23:45', '0:15', '03:00', false],
            'wrap: 09:30 is outside (old bug said inside)' => ['23:45', '0:15', '09:30', false],
            'unpadded hours' => ['23:0', '5:0', '04:59', true],
            'unpadded hours, after' => ['23:0', '5:0', '05:00', false],
            'same-day window' => ['0:0', '5:0', '01:28', true],
            'same-day window, before' => ['12:0', '5:0', '11:59', false],
            'start is inclusive' => ['23:45', '0:15', '23:45', true],
        ];
    }

    #[DataProvider('windows')]
    public function test_contains_on_prod_formats(string $start, string $end, string $at, bool $inside): void
    {
        $this->assertSame($inside, SupplierCutoff::fromRaw($start, $end)->contains(self::wib($at)));
    }

    public function test_the_buffer_opens_the_window_early_even_across_midnight(): void
    {
        $cutoff = SupplierCutoff::fromRaw('0:0', '1:0');

        $this->assertFalse($cutoff->contains(self::wib('23:54'), 5));
        $this->assertTrue($cutoff->contains(self::wib('23:55'), 5));
        $this->assertTrue(SupplierCutoff::fromRaw('23:45', '0:15')->contains(self::wib('23:41'), 5));
    }

    public function test_the_window_is_read_in_wib_whatever_zone_the_instant_carries(): void
    {
        $cutoff = SupplierCutoff::fromRaw('23:45', '0:15');

        // 00:50 MYT is 23:50 WIB.
        $this->assertTrue($cutoff->contains(CarbonImmutable::parse('2026-11-23 00:50', 'Asia/Kuala_Lumpur')));
        $this->assertFalse($cutoff->contains(CarbonImmutable::parse('2026-11-23 00:40', 'Asia/Kuala_Lumpur')));
    }

    public function test_ends_after_is_the_next_end_as_a_utc_instant(): void
    {
        $cutoff = SupplierCutoff::fromRaw('23:45', '0:15');

        $this->assertSame('2026-11-22T17:15:00+00:00', $cutoff->endsAfter(self::wib('23:50'))->toIso8601String());
        $this->assertSame('2026-11-22T17:15:00+00:00', $cutoff->endsAfter(self::wib('00:05')->addDay())->toIso8601String());
    }
}
