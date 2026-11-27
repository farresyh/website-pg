<?php

namespace Tests\Unit\NightMarket;

use App\Services\NightMarket\NightMarketWeek;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/** ADR-141 decision 4: Friday 20:00 to Sunday 23:59 Malaysia time (UTC+8), keyed by the Friday. */
class NightMarketWeekTest extends TestCase
{
    private function at(string $malaysia): CarbonImmutable
    {
        return CarbonImmutable::parse($malaysia, 'Asia/Kuala_Lumpur')->utc();
    }

    public function test_the_window_opens_friday_at_eight_pm_and_closes_after_sunday(): void
    {
        $this->assertNull(NightMarketWeek::openKey($this->at('2026-11-27 19:59:59')));
        $this->assertSame('2026-11-27', NightMarketWeek::openKey($this->at('2026-11-27 20:00:00')));
        $this->assertSame('2026-11-27', NightMarketWeek::openKey($this->at('2026-11-28 13:00:00')));
        $this->assertSame('2026-11-27', NightMarketWeek::openKey($this->at('2026-11-29 23:59:59')));
        $this->assertNull(NightMarketWeek::openKey($this->at('2026-11-30 00:00:00')));
        $this->assertNull(NightMarketWeek::openKey($this->at('2026-12-02 21:00:00')));
    }

    public function test_it_reads_malaysia_time_not_utc(): void
    {
        // Friday 12:30 UTC is Friday 20:30 in Malaysia: open.
        $this->assertSame('2026-11-27', NightMarketWeek::openKey(CarbonImmutable::parse('2026-11-27 12:30:00', 'UTC')));
        // Sunday 16:30 UTC is Monday 00:30 in Malaysia: closed.
        $this->assertNull(NightMarketWeek::openKey(CarbonImmutable::parse('2026-11-29 16:30:00', 'UTC')));
    }

    public function test_closes_at_is_monday_midnight_malaysia(): void
    {
        $this->assertSame('2026-11-29 16:00:00', NightMarketWeek::closesAt('2026-11-27')->utc()->format('Y-m-d H:i:s'));
    }

    public function test_opens_at_is_the_next_friday_8pm_malaysia(): void
    {
        $opens = fn (string $at) => NightMarketWeek::opensAt(CarbonImmutable::parse($at, 'Asia/Kuala_Lumpur'))->utc()->format('Y-m-d H:i:s');

        // Monday: that week's Friday.
        $this->assertSame('2026-12-04 12:00:00', $opens('2026-11-30 10:00:00'));
        // Friday before 20:00: today.
        $this->assertSame('2026-12-04 12:00:00', $opens('2026-12-04 19:59:00'));
        // Monday 00:00 just after a window: the coming Friday.
        $this->assertSame('2026-12-04 12:00:00', $opens('2026-11-30 00:00:00'));
    }
}
