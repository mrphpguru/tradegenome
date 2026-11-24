<?php

namespace Tests\Unit;

use App\Domain\MarketData\Services\MarketSession;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** 24 Nov 2026 (Guru Nanak Jayanti): NSE closed, MCX evening only — capture stored frozen boards from 09:00. */
class MarketSessionHolidayTest extends TestCase
{
    private function at(string $t): CarbonImmutable
    {
        return CarbonImmutable::parse($t, 'Asia/Kolkata');
    }

    public function test_nse_is_closed_all_day_on_a_holiday(): void
    {
        $s = new MarketSession;
        foreach (['nse', 'nifty', 'sensex', 'nse_sa'] as $run) {
            $this->assertFalse($s->isOpen($run, $this->at('2026-11-24 11:00')));
            $this->assertNull($s->expectedElapsedMinutes($run, $this->at('2026-11-24 11:00')));
        }
        $h = $s->hours('nse', $this->at('2026-11-24 08:00'));
        $this->assertTrue($h['closed']);
        $this->assertSame('Guru Nanak Jayanti (Prakash Gurpurb)', $h['holiday']);
        $this->assertTrue($s->isOpen('nse', $this->at('2026-11-25 11:00')));   // the next day trades
    }

    public function test_mcx_trades_only_the_evening_session_on_an_evening_holiday(): void
    {
        $s = new MarketSession;
        $this->assertFalse($s->isOpen('mcx', $this->at('2026-11-24 09:30')));
        $this->assertTrue($s->isOpen('mcx', $this->at('2026-11-24 17:00')));
        $this->assertTrue($s->isOpen('mcx', $this->at('2026-11-24 23:50')));
        $this->assertSame(0, $s->expectedElapsedMinutes('mcx', $this->at('2026-11-24 12:00')));
        $h = $s->hours('mcx', $this->at('2026-11-24 08:00'));
        $this->assertSame(['17:00', '23:55', false], [$h['open'], $h['close'], $h['closed']]);
        $this->assertSame('MCX_FO', 'MCX_FO');
        $this->assertFalse($s->isOpen('mcx', $this->at('2026-12-25 18:00')));  // Christmas: closed all day
    }
}
