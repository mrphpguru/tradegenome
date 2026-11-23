<?php

namespace Tests\Unit;

use App\Domain\MarketData\Services\MarketSession;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** MCX trades to 23:55 IST while New York is off daylight saving, to 23:30 while it is on (23 Nov 2026: capture stopped at 23:30). */
class MarketSessionMcxCloseTest extends TestCase
{
    public function test_in_november_mcx_is_open_until_23_55(): void
    {
        $s = new MarketSession;
        $this->assertTrue($s->isOpen('mcx', CarbonImmutable::parse('2026-11-23 23:50', 'Asia/Kolkata')));
        $this->assertFalse($s->isOpen('mcx', CarbonImmutable::parse('2026-11-23 23:56', 'Asia/Kolkata')));
        $this->assertSame('23:55', $s->closeAt('mcx', CarbonImmutable::parse('2026-11-23 12:00', 'Asia/Kolkata'))->format('H:i'));
        $this->assertSame(895, $s->sessionMinutes('mcx', CarbonImmutable::parse('2026-11-23 12:00', 'Asia/Kolkata')));
    }

    public function test_in_july_mcx_closes_at_23_30(): void
    {
        $s = new MarketSession;
        $this->assertFalse($s->isOpen('mcx', CarbonImmutable::parse('2026-07-15 23:40', 'Asia/Kolkata')));
        $this->assertSame('23:30', $s->closeAt('mcx', CarbonImmutable::parse('2026-07-15 12:00', 'Asia/Kolkata'))->format('H:i'));
    }

    public function test_nse_is_unchanged(): void
    {
        $this->assertSame('15:30', (new MarketSession)->closeAt('nse', CarbonImmutable::parse('2026-11-23 12:00', 'Asia/Kolkata'))->format('H:i'));
    }
}
