<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Services\OptionChainHistory;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OptionChainHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function capture(string $date, float $future, float $atm, array $strikes): void
    {
        $c = OptionChainCapture::create([
            'underlying' => 'TIDX', 'exchange' => 'nse_fo', 'expiry_date' => '2026-06-25',
            'captured_at' => CarbonImmutable::parse($date.' 15:30', 'Asia/Kolkata')->setTimezone('UTC'),
            'future_ref' => $future, 'atm_strike' => $atm, 'leg_count' => count($strikes) * 2,
            'status' => 'ok', 'source' => 'bhavcopy',
        ]);
        $c->strikes()->createMany($strikes);
    }

    public function test_builds_daily_pcr_and_maxpain_series_in_order(): void
    {
        $this->capture('2026-06-08', 100, 100, [
            ['strike' => 90, 'ce_oi' => 100, 'pe_oi' => 50],
            ['strike' => 100, 'ce_oi' => 200, 'pe_oi' => 200],
            ['strike' => 110, 'ce_oi' => 50, 'pe_oi' => 100],
        ]);
        $this->capture('2026-06-09', 105, 100, [
            ['strike' => 90, 'ce_oi' => 120, 'pe_oi' => 60],
            ['strike' => 100, 'ce_oi' => 210, 'pe_oi' => 260],
            ['strike' => 110, 'ce_oi' => 60, 'pe_oi' => 120],
        ]);
        // A kotak (intraday) capture the same window — must be excluded from the EOD series.
        OptionChainCapture::create([
            'underlying' => 'TIDX', 'exchange' => 'nse_fo', 'expiry_date' => '2026-06-25',
            'captured_at' => CarbonImmutable::parse('2026-06-09 12:00', 'UTC'),
            'future_ref' => 999, 'atm_strike' => 100, 'leg_count' => 0, 'status' => 'ok', 'source' => 'kotak',
        ]);

        $series = (new OptionChainHistory)->series(
            'TIDX', CarbonImmutable::parse('2026-06-01'), CarbonImmutable::parse('2026-06-30'), 5
        );

        $this->assertCount(2, $series); // bhavcopy only
        $this->assertSame('2026-06-08', $series[0]->date);
        $this->assertSame(5.0, $series[0]->nextReturn);   // (105 − 100) / 100
        $this->assertNull($series[1]->nextReturn);        // last day has no "next"

        $day2 = $series[1];
        $this->assertSame(105.0, $day2->futureRef);
        $this->assertSame(1.13, $day2->pcrFull);   // (60+260+120)/(120+210+60)
        $this->assertSame(100.0, $day2->maxPain);
        $this->assertSame(-4.76, $day2->maxPainGapPct()); // (100-105)/105
    }

    public function test_available_underlyings_lists_only_those_with_history(): void
    {
        $this->capture('2026-06-08', 100, 100, [['strike' => 100, 'ce_oi' => 1, 'pe_oi' => 1]]);

        $this->assertSame(['TIDX'], (new OptionChainHistory)->availableUnderlyings()->all());
    }
}
